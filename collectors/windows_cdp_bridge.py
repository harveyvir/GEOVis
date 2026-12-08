"""Expose Windows localhost Chrome to WSL over Windows interop pipes.

Only Python in WSL and built-in Windows PowerShell are required. The
listener binds WSL loopback; Chrome's debugging port stays on Windows
loopback. Both HTTP discovery and WebSocket traffic pass unchanged.
"""

import socket
import socketserver
import subprocess
import threading
from pathlib import Path


def windows_command(port, profile=None):
    script = Path(__file__).with_name("windows_cdp_pipe.ps1")
    windows_script = subprocess.check_output(
        ["wslpath", "-w", str(script)], text=True, timeout=5
    ).strip()
    command = [
        "powershell.exe", "-NoProfile", "-NonInteractive",
        "-ExecutionPolicy", "Bypass", "-File", windows_script,
        "-Port", str(port),
    ]
    if profile is not None:
        command += ["-Inspect", "-ProfileDir", str(profile)]
    return command


def inspect_windows_chrome(port, profile):
    """Read Windows listener ownership; never change networking or processes."""
    import json
    result = subprocess.run(
        windows_command(port, profile), capture_output=True, text=True, timeout=8,
    )
    if result.returncode:
        raise OSError("Could not verify the Windows Chrome listener.")
    return json.loads(result.stdout.lstrip("\ufeff"))


class WindowsCDPBridge:
    def __init__(self, port, target_port=None, command=None, max_connections=8,
                 disconnect_timeout=3):
        self.port = port
        self.target_port = target_port
        if command is None:
            if target_port is None or target_port == port:
                raise ValueError("Windows Chrome and the WSL bridge need different ports.")
            command = windows_command(target_port)
        self.command = command
        self.server = None
        self._slots = threading.BoundedSemaphore(max_connections)
        self._lock = threading.Lock()
        self._clients = {}
        self._closing = False
        self.disconnect_timeout = disconnect_timeout

    def start(self):
        command = self.command
        bridge = self

        class Handler(socketserver.BaseRequestHandler):
            def handle(self):
                with bridge._lock:
                    if bridge._closing:
                        return
                    try:
                        proc = subprocess.Popen(
                            command, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, bufsize=0,
                        )
                    except OSError:
                        return
                    bridge._clients[proc] = self.request

                def expire():
                    if proc.poll() is None:
                        proc.terminate()

                # A client EOF must not leave a helper blocked forever. Allow
                # a short grace period for an HTTP half-close response.
                timer = threading.Timer(bridge.disconnect_timeout, expire)
                timer.daemon = True

                def upload():
                    try:
                        while True:
                            data = self.request.recv(65536)
                            if not data:
                                break
                            pending = memoryview(data)
                            while pending:
                                pending = pending[proc.stdin.write(pending):]
                    except (OSError, ValueError):
                        pass
                    finally:
                        timer.start()
                        try:
                            proc.stdin.close()
                        except (OSError, ValueError):
                            pass

                sender = threading.Thread(target=upload, daemon=True)
                sender.start()
                try:
                    while True:
                        data = proc.stdout.read(65536)
                        if not data:
                            break
                        self.request.sendall(data)
                except OSError:
                    pass
                finally:
                    try:
                        self.request.shutdown(socket.SHUT_RDWR)
                    except OSError:
                        pass
                    sender.join(timeout=2)
                    timer.cancel()
                    if proc.poll() is None:
                        proc.terminate()
                    try:
                        proc.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        proc.kill()
                        proc.wait()
                    proc.stdout.close()
                    with bridge._lock:
                        bridge._clients.pop(proc, None)

        class Server(socketserver.ThreadingTCPServer):
            allow_reuse_address = True
            daemon_threads = True

            def process_request(self, request, client_address):
                # Bound worker threads as well as Windows helper processes.
                if not bridge._slots.acquire(blocking=False):
                    self.shutdown_request(request)
                    return
                try:
                    super().process_request(request, client_address)
                except BaseException:
                    bridge._slots.release()
                    raise

            def process_request_thread(self, request, client_address):
                try:
                    super().process_request_thread(request, client_address)
                finally:
                    bridge._slots.release()

        self.server = Server(("127.0.0.1", self.port), Handler)
        self.port = self.server.server_address[1]
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def close(self):
        if self.server is not None:
            with self._lock:
                self._closing = True
            self.server.shutdown()
            self.server.server_close()
            with self._lock:
                clients = list(self._clients.items())
            for proc, client in clients:
                try:
                    client.shutdown(socket.SHUT_RDWR)
                except OSError:
                    pass
                if proc.poll() is None:
                    proc.terminate()
            for proc, _ in clients:
                try:
                    proc.wait(timeout=2)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    proc.wait(timeout=2)
