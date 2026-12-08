import concurrent.futures
import socket
import sys
import threading
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
from windows_cdp_bridge import WindowsCDPBridge


class WindowsCDPBridgeTest(unittest.TestCase):
    def test_same_port_or_missing_target_is_rejected(self):
        for target in (None, 18800):
            with self.assertRaises(ValueError):
                WindowsCDPBridge(18800, target_port=target)

    def test_client_eof_reaps_a_stuck_helper(self):
        bridge = WindowsCDPBridge(
            0, command=[sys.executable, "-c", "import time; time.sleep(60)"],
            disconnect_timeout=0.1,
        )
        bridge.start()
        try:
            with socket.create_connection(("127.0.0.1", bridge.port), timeout=3) as client:
                client.shutdown(socket.SHUT_WR)
                self.assertEqual(client.recv(1), b"")
            deadline = time.monotonic() + 3
            while bridge._clients and time.monotonic() < deadline:
                time.sleep(0.01)
            self.assertEqual(bridge._clients, {})
        finally:
            bridge.close()

    def test_connection_limit_and_shutdown_reap_only_owned_helpers(self):
        bridge = WindowsCDPBridge(
            0, command=[sys.executable, "-c", "import time; time.sleep(60)"],
            max_connections=1,
        )
        bridge.start()
        first = socket.create_connection(("127.0.0.1", bridge.port), timeout=3)
        try:
            deadline = time.monotonic() + 3
            while not bridge._clients and time.monotonic() < deadline:
                time.sleep(0.01)
            self.assertEqual(len(bridge._clients), 1)
            owned = list(bridge._clients)
            with socket.create_connection(("127.0.0.1", bridge.port), timeout=3) as excess:
                self.assertEqual(excess.recv(1), b"")
            self.assertEqual(len(bridge._clients), 1)
        finally:
            bridge.close()
            first.close()
        self.assertTrue(all(proc.poll() is not None for proc in owned))

    def test_binary_duplex_streams_and_independent_connections(self):
        # Exercise the actual TCP + subprocess pipe transport, including
        # concurrent WebSocket-like streams and a request half-close.
        command = [sys.executable, "-u", "-c",
                   "import os\nwhile True:\n b=os.read(0,65536)\n if not b: break\n os.write(1,b)\n"]
        bridge = WindowsCDPBridge(0, command=command)
        bridge.start()
        try:
            def roundtrip(seed):
                payload = bytes(range(256)) * 8192 + bytes([seed])
                with socket.create_connection(("127.0.0.1", bridge.port), timeout=10) as client:
                    def send():
                        client.sendall(payload)
                        client.shutdown(socket.SHUT_WR)
                    sender = threading.Thread(target=send)
                    sender.start()
                    received = bytearray()
                    while True:
                        part = client.recv(65536)
                        if not part:
                            break
                        received.extend(part)
                    sender.join(timeout=5)
                self.assertEqual(bytes(received), payload)
            with concurrent.futures.ThreadPoolExecutor(max_workers=3) as pool:
                list(pool.map(roundtrip, range(3)))
        finally:
            bridge.close()
