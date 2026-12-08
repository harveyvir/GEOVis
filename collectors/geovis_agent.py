#!/usr/bin/env python3
"""GEOVis host agent — the hands to the Laravel app's brain.

The agent is a small long-running HTTP daemon on the host (the machine
with Chrome). It owns Chrome and the vendored collector tools; the app
owns prompts, runs, import, metrics, and the UI. The two sides never
share a database — they share files through the collector data dir
(the repo bind mount) and talk control over HTTP: the agent listens
on all interfaces (the app runs in a container and reaches it as
host.docker.internal) and the shared bearer token is what keeps
that port private.

Endpoints (all JSON):
  GET  /health            no auth — version, accounts, current job
  POST /jobs              Bearer token — start a collection job
  GET  /jobs/{id}         Bearer token — job status + progress
  POST /jobs/{id}/cancel  Bearer token — stop a running job
  POST /accounts/{id}/open-browser  Bearer token — open Chrome with the account's profile
  GET  /accounts/{id}/session      Bearer token — is the Doubao session alive?

A job is one collection run: collect (Doubao web, logged-in Chrome over
CDP) -> extract (normalize to JSONL) -> enrich (Douyin videos cited in
the references, only when there are any). The app polls the job, then
runs its own import commands on the output dir. The agent never touches
the database and never sees a password or a session: login is a
one-time human step in Chrome, and the collector's existing login check
fails the job with "log in with this same profile first" when the
profile is not logged in.

Config: `agent.json` next to this script (gitignored — see
`agent.json.example`), but it is optional: with no config file the
agent uses its defaults — port 18900, one account `account-0` on CDP
port 18800, Chrome profile in the application-data folder for your
system (see default_profile_dir).
The token is generated on first run and written back to the config;
the app reads it from that file automatically (`GEOVIS_AGENT_TOKEN`
or the `agent.token` setting override it).

Connect Doubao: POST /accounts/{id}/open-browser opens Chrome with
the account's profile (a visible window — the user logs in there),
and GET /accounts/{id}/session checks the session by running the
collector's login check against that browser. Collection later
attaches to the same browser over CDP, so login is a one-time human
step, not a per-run one.

Paths in job payloads are RELATIVE to the agent's data dir: the app
runs in a container where the same tree lives at a different absolute
path, so absolute paths would not resolve on the host.
"""

import argparse
import hashlib
import hmac
import json
import os
import re
import secrets
import signal
import subprocess
import sys
import threading
import time
import urllib.request
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse

VERSION = "agent-v1"
DEFAULT_PORT = 18900
DEFAULT_HOST = "0.0.0.0"

DOUBAO_COLLECT = "doubao_phase1_collect.py"
DOUBAO_EXTRACT = "doubao_extract.py"
DOUYIN_METADATA = "douyin_metadata.py"
CHECK_SESSION_SCRIPT = "check_doubao_session.py"
SESSION_CHECK_TIMEOUT = 60
CHROME_CDP_POLL_SECONDS = 30

# The agent runs one collection at a time: two jobs on one Chrome
# profile would fight over the browser, and the personal-use panel is
# one account at a time anyway.
MAX_CONCURRENT_JOBS = 1

DOUYIN_ENRICH_LIMIT = 10


def now():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def truncate(text, limit=500):
    text = (text or "").strip()
    return text if len(text) <= limit else text[: limit - 1] + "…"


def _is_wsl():
    """True when running under Windows Subsystem for Linux."""
    try:
        text = Path("/proc/version").read_text(encoding="utf-8")
    except OSError:
        return False
    lowered = text.lower()
    return "microsoft" in lowered or "wsl" in lowered


def _windows_local_app_data():
    """Ask Windows where %LOCALAPPDATA% is; return it as a /mnt/<drive>/... Path.

    Never guess the username: the folder is resolved by Windows itself
    (PowerShell's GetFolderPath, which also follows folder redirection).
    Returns None when Windows cannot be asked (interop off, PowerShell
    missing, or an unexpected value back).
    """
    try:
        proc = subprocess.run(
            ["powershell.exe", "-NoProfile", "-Command",
             "[Environment]::GetFolderPath('LocalApplicationData')"],
            capture_output=True, text=True, timeout=10,
        )
    except (OSError, subprocess.TimeoutExpired):
        return None
    if proc.returncode != 0:
        return None
    value = (proc.stdout or "").strip()
    match = re.match(r"^([A-Za-z]):\\(.*)$", value)
    if not match:
        return None
    drive, rest = match.groups()
    return Path("/mnt") / drive.lower() / Path(*rest.split("\\"))


def default_profile_dir(account_id):
    """Where a fresh Chrome profile lives for one account, per platform.

    Windows (native or WSL): %LOCALAPPDATA%\\GEOVis\\chrome\\<id> — Local,
    not Roaming: browser profiles are machine-local and big, and Chrome
    itself lives in LocalAppData. Under WSL the path is the /mnt/<drive>
    form, so the collector's windows_profile_dir() round-trips it back
    to a Windows path for chrome.exe.
    macOS: ~/Library/Application Support/GEOVis/chrome/<id>.
    Linux: $XDG_DATA_HOME/geovis/chrome/<id>, else
    ~/.local/share/geovis/chrome/<id>.
    """
    if _is_wsl():
        local = _windows_local_app_data()
        if local is None:
            raise AgentError(
                500,
                "GEOVis could not find your Windows application-data folder. "
                "Make sure Windows interop is turned on and try again.",
            )
        return str(local / "GEOVis" / "chrome" / account_id)
    if sys.platform == "win32":
        base = os.environ.get("LOCALAPPDATA") or str(Path.home() / "AppData" / "Local")
        return base.rstrip("\\") + "\\GEOVis\\chrome\\" + account_id
    if sys.platform == "darwin":
        return str(Path.home() / "Library" / "Application Support" / "GEOVis" / "chrome" / account_id)
    xdg = os.environ.get("XDG_DATA_HOME")
    base = Path(xdg) if xdg else Path.home() / ".local" / "share"
    return str(base / "geovis" / "chrome" / account_id)


class AgentError(Exception):
    """An error that maps to an HTTP status with a user-facing message."""

    def __init__(self, status, message):
        super().__init__(message)
        self.status = status
        self.message = message


class ToolRunner:
    """Runs a collector tool as a subprocess, streaming stdout lines.

    The caller gets each stdout line as it arrives (the collector prints
    one JSON observation row per prompt) and the process exit code plus
    the stderr tail at the end. `proc_ref` exposes the live Popen so a
    cancel request from another thread can terminate it.
    """

    def run(self, argv, on_line=None, proc_ref=None, cancel_event=None, env=None):
        proc = subprocess.Popen(
            argv, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=env
        )
        if proc_ref is not None:
            proc_ref["proc"] = proc
        try:
            for line in proc.stdout:
                if on_line is not None:
                    on_line(line)
                if cancel_event is not None and cancel_event.is_set():
                    proc.terminate()
                    break
        finally:
            if proc_ref is not None:
                proc_ref.pop("proc", None)
        _, stderr = proc.communicate()
        return proc.returncode, stderr or ""


class Agent:
    def __init__(self, config, collectors_dir, runner=None):
        self.config = config
        self.collectors_dir = Path(collectors_dir)
        self.data_dir = Path(config["data_dir"])
        self.data_dir.mkdir(parents=True, exist_ok=True)
        self.runner = runner or ToolRunner()
        self.token = config["token"]
        self.jobs = {}
        self._lock = threading.Lock()
        self._current_job_id = None
        self._browser_bridges = {}
        self._browser_lock = threading.Lock()
        self._browser_connect_lock = threading.Lock()
        self._job_log = self.data_dir / "agent-jobs.jsonl"
        self._replay_log()

    # -- config ----------------------------------------------------
    @staticmethod
    def default_config(data_dir):
        return {
            "port": DEFAULT_PORT,
            "token": secrets.token_hex(32),
            "data_dir": str(data_dir),
            "python": None,
            "accounts": [
                {"id": "account-0", "profile_dir": None, "cdp_port": 18800},
                {"id": "account-1", "profile_dir": None, "cdp_port": 18801},
                {"id": "account-2", "profile_dir": None, "cdp_port": 18802},
            ],
        }

    @staticmethod
    def load_config(path):
        path = Path(path)
        if path.exists():
            config = json.loads(path.read_text(encoding="utf-8"))
            if not config.get("data_dir"):
                config["data_dir"] = str(path.parent.parent / "storage" / "app" / "collector-data")
            changed = False
            if not config.get("token"):
                config["token"] = secrets.token_hex(32)
                changed = True
            if changed:
                Agent.save_config(path, config)
            return config, False
        data_dir = path.parent.parent / "storage" / "app" / "collector-data"
        config = Agent.default_config(data_dir)
        Agent.save_config(path, config)
        return config, True

    @staticmethod
    def save_config(path, config):
        path = Path(path)
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(json.dumps(config, indent=2) + "\n", encoding="utf-8")
        try:
            os.chmod(path, 0o600)
        except OSError:
            pass

    # -- job log / recovery ----------------------------------------
    def _replay_log(self):
        if not self._job_log.exists():
            return
        for line in self._job_log.read_text(encoding="utf-8").splitlines():
            try:
                event = json.loads(line)
            except json.JSONDecodeError:
                continue
            job_id = event.get("job_id")
            if not job_id:
                continue
            job = self.jobs.setdefault(job_id, self._blank_job(job_id))
            job.update({k: v for k, v in event.items() if k in job and v is not None})
            job["status"] = event.get("status", job["status"])
        for job in self.jobs.values():
            if job["status"] in ("queued", "running"):
                job["status"] = "failed"
                job["error"] = "Agent restarted before the job finished."
                job["completed_at"] = now()
                job["updated_at"] = now()
                self._log_event(job, "failed")

    @staticmethod
    def _blank_job(job_id):
        return {
            "job_id": job_id,
            "account_id": None,
            "status": "queued",
            "stage": None,
            "prompts_total": 0,
            "prompts_done": 0,
            "observations": 0,
            "error": None,
            "warnings": [],
            "output_dir": None,
            "douyin_dir": None,
            "created_at": now(),
            "updated_at": now(),
            "completed_at": None,
        }

    def _log_event(self, job, event):
        # Only public fields go to the log: the job also carries the
        # cancel event and the live subprocess handle (underscore keys),
        # which are not JSON-serializable.
        record = {"ts": now(), "event": event}
        record.update({k: v for k, v in job.items() if not k.startswith("_")})
        with self._job_log.open("a", encoding="utf-8") as handle:
            handle.write(json.dumps(record, ensure_ascii=False) + "\n")

    def _update_job(self, job, event=None, **fields):
        job.update(fields)
        job["updated_at"] = now()
        self._log_event(job, event or "update")

    # -- health ----------------------------------------------------
    def health(self):
        current = None
        if self._current_job_id is not None:
            job = self.jobs.get(self._current_job_id)
            if job is not None and job["status"] in ("queued", "running"):
                current = {
                    "job_id": job["job_id"],
                    "account_id": job["account_id"],
                    "stage": job["stage"],
                    "prompts_done": job["prompts_done"],
                    "prompts_total": job["prompts_total"],
                    "started_at": job["created_at"],
                }
        return {
            "status": "ok",
            "version": VERSION,
            "accounts": [a["id"] for a in self.config.get("accounts", [])],
            "current_job": current,
        }

    # -- jobs ------------------------------------------------------
    def create_job(self, payload):
        if not isinstance(payload, dict):
            raise AgentError(400, "Job payload must be a JSON object.")
        job_id = payload.get("job_id")
        if not isinstance(job_id, str) or not job_id.strip():
            raise AgentError(400, "job_id is required.")
        job_id = job_id.strip()
        with self._lock:
            if job_id in self.jobs:
                return self.jobs[job_id]
            if self._current_job_id is not None:
                current = self.jobs.get(self._current_job_id)
                if current is not None and current["status"] in ("queued", "running"):
                    raise AgentError(
                        409,
                        f"Another collection is already running (job {self._current_job_id}).",
                    )
            account = self._account(payload.get("account_id"))
            run_dir = self._relative_path(payload.get("run_dir"), "run_dir")
            prompts = self._relative_path(payload.get("prompts"), "prompts")
            entities = self._relative_path(payload.get("entities"), "entities")
            try:
                limit = int(payload.get("limit") or 0)
            except (TypeError, ValueError):
                raise AgentError(400, "limit must be a number.")
            if limit < 1:
                raise AgentError(400, "limit must be at least 1.")
            job = self._blank_job(job_id)
            job.update(
                {
                    "account_id": account["id"],
                    "prompts_total": limit,
                    "stage": "collect",
                }
            )
            self.jobs[job_id] = job
            self._current_job_id = job_id
            self._log_event(job, "created")
        thread = threading.Thread(
            target=self._run_job,
            args=(job, account, run_dir, prompts, entities, limit),
            daemon=True,
        )
        thread.start()
        return job

    def get_job(self, job_id):
        job = self.jobs.get(job_id)
        if job is None:
            raise AgentError(404, f"Unknown job: {job_id}")
        return job

    def cancel_job(self, job_id):
        job = self.get_job(job_id)
        with self._lock:
            if job["status"] not in ("queued", "running"):
                raise AgentError(409, f"Job {job_id} already {job['status']}.")
            job["cancel_requested"] = True
            event = job.get("_cancel_event")
            if event is not None:
                event.set()
            proc_ref = job.get("_proc_ref") or {}
            proc = proc_ref.get("proc")
            if proc is not None:
                proc.terminate()
        return job

    # -- browser ---------------------------------------------------
    def open_browser(self, account_id):
        """Open Chrome with the account's profile (Connect Doubao).

        Reuses a running Chrome when the account's CDP port already
        answers — a second instance would hit the profile lock.
        Otherwise starts Chrome the way the collector does
        (resolve_chrome + Popen) and waits for CDP. The window stays
        open and visible: the user logs in there, and collection later
        attaches to the same browser over CDP.
        """
        account = self._account(account_id)
        port = int(account["cdp_port"])
        chrome = self._resolve_chrome()
        if _is_wsl() and chrome and chrome.lower().endswith(".exe"):
            with self._browser_connect_lock:
                return self._open_windows_browser(account, chrome)
        if self._cdp_reachable(port):
            return {"account_id": account["id"], "browser_running": True, "already_running": True}
        if not chrome:
            raise AgentError(502, "Chrome not found; set CHROME_PATH")
        if not self._launch_chrome(chrome, Path(account["profile_dir"]), port):
            raise AgentError(
                502,
                f"Chrome CDP did not start on port {port}. A Chrome window for "
                "this account may already be open without the debugging "
                "connection — close it, then try Connect again.",
            )
        return {"account_id": account["id"], "browser_running": True, "already_running": False}

    def _windows_port(self, account):
        port = int(account.get("windows_cdp_port", int(account["cdp_port"]) + 10))
        local_ports = {int(a["cdp_port"]) for a in self.config.get("accounts", [])}
        local_ports.add(int(self.config.get("port", DEFAULT_PORT)))
        other_targets = {
            int(a.get("windows_cdp_port", int(a["cdp_port"]) + 10))
            for a in self.config.get("accounts", []) if a["id"] != account["id"]
        }
        if not 1 <= port <= 65535 or port in local_ports or port in other_targets:
            raise AgentError(502, "Windows Chrome port must be unique and different from all WSL agent/bridge ports.")
        return port

    def _inspect_windows_chrome(self, account):
        from windows_cdp_bridge import inspect_windows_chrome

        profile = Path(account["profile_dir"])
        windows_profile = self._collector_module().windows_profile_dir(profile)
        try:
            result = inspect_windows_chrome(self._windows_port(account), windows_profile)
            if result.get("status") not in ("free", "ready", "profile_busy", "conflict"):
                raise ValueError("Invalid Chrome inspection response")
            return result
        except (OSError, ValueError, subprocess.SubprocessError) as error:
            raise AgentError(502, f"Could not verify Windows Chrome: {error}")

    def _open_windows_browser(self, account, chrome):
        port = int(account["cdp_port"])
        target = self._windows_port(account)
        state = self._inspect_windows_chrome(account)
        if state["status"] in ("conflict", "profile_busy"):
            raise AgentError(502, state["reason"])
        already_running = state["status"] == "ready"
        if not already_running:
            # Start Windows Chrome BEFORE binding the WSL port. Windows
            # localhost forwarding must never reserve Chrome's target port.
            def ready():
                current = self._inspect_windows_chrome(account)
                if current["status"] == "conflict":
                    raise AgentError(502, current["reason"])
                return current["status"] == "ready"

            if not self._launch_chrome(chrome, Path(account["profile_dir"]), target, ready=ready):
                raise AgentError(502, f"Windows Chrome did not start on port {target}. Close only this GEOVis profile's windows, then try Connect again.")
        self._ensure_windows_bridge(port, target)
        if not self._cdp_reachable(port):
            raise AgentError(502, "Windows Chrome was verified, but the WSL bridge did not respond. Try Connect again.")
        return {"account_id": account["id"], "browser_running": True, "already_running": already_running}

    def _ensure_windows_bridge(self, port, target_port):
        from windows_cdp_bridge import WindowsCDPBridge

        with self._browser_lock:
            if port not in self._browser_bridges:
                bridge = WindowsCDPBridge(port, target_port=target_port)
                try:
                    bridge.start()
                except OSError as error:
                    raise AgentError(502, f"Could not open the Chrome connection: {error}")
                self._browser_bridges[port] = bridge

    def _running_job(self):
        """The collection job currently running, if any."""
        if self._current_job_id is None:
            return None
        job = self.jobs.get(self._current_job_id)
        if job is not None and job["status"] in ("queued", "running"):
            return job
        return None

    def check_session(self, account_id):
        """Is the Doubao session alive for this account?

        Shells out to check_doubao_session.py (same Python as the
        other tools): it opens doubao.com in the account's Chrome and
        runs the collector's login check. Read-only — it never sends
        a prompt. The check never launches a browser itself (see the
        --no-launch flag): a status poll must not pop a window on the
        user's screen — opening the browser is the Connect action's job.

        Two cases never touch the browser at all: while a collection
        is running (a check would navigate the tab being captured),
        the answer is "busy"; and when the check itself fails, the
        answer is "unknown" — never "not connected", which means the
        check ran and the session is genuinely logged out.
        """
        account = self._account(account_id)
        if self._running_job() is not None:
            return {
                "account_id": account["id"],
                "connected": None,
                "reason": "A collection is running right now — the session will be checked when it finishes.",
                "browser_running": True,
            }
        # Reattach to an already-open Windows Chrome after an agent
        # restart, without launching a browser during status polling.
        if _is_wsl():
            chrome = self._resolve_chrome()
            if chrome and chrome.lower().endswith(".exe"):
                try:
                    with self._browser_connect_lock:
                        state = self._inspect_windows_chrome(account)
                        if state["status"] != "ready":
                            return self._unknown_session(account, state.get("reason", "Windows Chrome is not running. Use Connect Doubao."))
                        self._ensure_windows_bridge(int(account["cdp_port"]), self._windows_port(account))
                except AgentError as error:
                    return self._unknown_session(account, error.message)
        argv = [
            self._python(),
            str(self.collectors_dir / CHECK_SESSION_SCRIPT),
            "--profile-dir", str(account["profile_dir"]),
            "--cdp-port", str(account["cdp_port"]),
            "--no-launch",
        ]
        try:
            code, stdout, stderr = self._run_session_check(argv)
        except AgentError as error:
            return self._unknown_session(account, error.message)
        result = None
        for line in (stdout or "").splitlines():
            line = line.strip()
            if not line:
                continue
            try:
                parsed = json.loads(line)
            except json.JSONDecodeError:
                continue
            if isinstance(parsed, dict) and "connected" in parsed:
                result = parsed
        if result is None or code != 0:
            reason = (result or {}).get("reason") or self._tool_error(stderr, "The session check failed.")
            return self._unknown_session(
                account, reason,
                browser_running=bool((result or {}).get("browser_running")),
            )
        connected = result.get("connected")
        return {
            "account_id": account["id"],
            "connected": None if connected is None else bool(connected),
            "reason": result.get("reason"),
            "browser_running": bool(result.get("browser_running")),
        }

    @staticmethod
    def _unknown_session(account, reason, browser_running=False):
        return {
            "account_id": account["id"],
            "connected": None,
            "reason": reason,
            "browser_running": browser_running,
        }

    def _run_session_check(self, argv):
        try:
            proc = subprocess.run(
                argv, capture_output=True, text=True, timeout=SESSION_CHECK_TIMEOUT
            )
        except subprocess.TimeoutExpired:
            raise AgentError(502, "The session check timed out.")
        return proc.returncode, proc.stdout or "", proc.stderr or ""

    @staticmethod
    def _cdp_reachable(port):
        try:
            opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
            with opener.open(f"http://127.0.0.1:{port}/json/version", timeout=5) as response:
                json.load(response)
            return True
        except Exception:
            return False

    def _collector_module(self):
        """Import the vendored collector lazily.

        Its top level imports Playwright only inside its functions,
        so this never pulls Playwright into the agent process — the
        agent only borrows resolve_chrome / windows_profile_dir.
        """
        if str(self.collectors_dir) not in sys.path:
            sys.path.insert(0, str(self.collectors_dir))
        try:
            import doubao_phase1_collect
        except ImportError as error:
            raise AgentError(500, f"The collector tools are missing: {error}")
        return doubao_phase1_collect

    def _resolve_chrome(self):
        module = self._collector_module()
        if _is_wsl() and not os.environ.get("CHROME_PATH"):
            # Under WSL the user logs in in the visible Windows browser;
            # Linux Chrome is the fallback, not the default.
            for candidate in getattr(module, "WINDOWS_CHROME_PATHS", []):
                if os.path.exists(candidate):
                    return candidate
        chrome = module.resolve_chrome()
        if chrome:
            return chrome
        if sys.platform == "win32":
            # Native Windows: Chrome is not on PATH and the collector's
            # search only covers WSL paths (/mnt/c/...) — check the
            # standard install locations (Program Files, x86, per-user).
            for base in (
                os.environ.get("PROGRAMFILES"),
                os.environ.get("PROGRAMFILES(X86)"),
                os.environ.get("LOCALAPPDATA"),
            ):
                if not base:
                    continue
                candidate = (
                    Path(base) / "Google" / "Chrome" / "Application" / "chrome.exe"
                )
                if candidate.exists():
                    return str(candidate)
        return None

    def _launch_chrome(self, chrome, profile, port, ready=None):
        """Start Chrome with this profile + CDP port, visible window,
        the way the collector does; True once CDP answers.

        The /mnt/ translation applies only to WSL-style profile dirs:
        on native Windows the profile is already a Windows path and
        translating it would fail.
        """
        profile.mkdir(parents=True, exist_ok=True)
        launch_profile = str(profile)
        if chrome.lower().endswith(".exe") and launch_profile.startswith("/mnt/"):
            launch_profile = self._collector_module().windows_profile_dir(profile)
        command = [
            chrome, "--no-sandbox", "--disable-dev-shm-usage",
            f"--remote-debugging-port={port}",
            f"--user-data-dir={launch_profile}",
            "--disable-extensions",
            # Land on Doubao itself: Connect means "log in here",
            # not "here is a blank browser, find the site yourself".
            "https://www.doubao.com/chat/",
        ]
        subprocess.Popen(command, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        deadline = time.monotonic() + (20 if ready is not None else CHROME_CDP_POLL_SECONDS)
        while time.monotonic() < deadline:
            reachable = ready() if ready is not None else self._cdp_reachable(port)
            if reachable:
                return True
            time.sleep(1)
        return False

    def _account(self, account_id):
        if not isinstance(account_id, str) or not account_id.strip():
            raise AgentError(400, "account_id is required.")
        for account in self.config.get("accounts", []):
            if account.get("id") == account_id:
                if not account.get("profile_dir"):
                    # No setup needed: each account gets its own Chrome
                    # profile dir, resolved per platform (see
                    # default_profile_dir). The user logs into Doubao in
                    # that Chrome window once; the session persists there
                    # across runs.
                    account["profile_dir"] = default_profile_dir(account_id)
                return account
        raise AgentError(400, f"Unknown account on this agent: {account_id}")

    def _relative_path(self, value, field):
        if not isinstance(value, str) or not value.strip():
            raise AgentError(400, f"{field} is required.")
        path = Path(value.strip())
        if path.is_absolute() or ".." in path.parts:
            raise AgentError(400, f"{field} must be relative to the data dir.")
        return path

    # -- worker ----------------------------------------------------
    def _run_job(self, job, account, run_dir, prompts, entities, limit):
        job_dir = self.data_dir / run_dir.parent.parent
        run_abs = self.data_dir / run_dir
        prompts_abs = self.data_dir / prompts
        entities_abs = self.data_dir / entities
        extraction_dir = job_dir / "extraction"
        douyin_dir = job_dir / "douyin"
        cancel = threading.Event()
        job["_cancel_event"] = cancel
        proc_ref = {}
        job["_proc_ref"] = proc_ref
        try:
            # Under WSL, steer the collector at Windows Chrome: its own
            # search finds Linux Chrome first, which the user cannot see
            # or log into. An explicit CHROME_PATH always wins.
            collect_env = None
            if _is_wsl() and not os.environ.get("CHROME_PATH"):
                chrome = self._resolve_chrome()
                if chrome and chrome.lower().endswith(".exe"):
                    collect_env = {**os.environ, "CHROME_PATH": chrome}
            self._update_job(job, "started", status="running", stage="collect")
            code, stderr = self._collect(
                job, account, prompts_abs, run_abs, limit, proc_ref, cancel, env=collect_env
            )
            if cancel.is_set():
                return self._finish(job, "cancelled", error="Collection was cancelled.")
            if code != 0:
                return self._finish(job, "failed", error=self._tool_error(stderr, "Collection failed"))
            job["observations"] = self._count_observations(run_abs)

            self._update_job(job, "stage", stage="extract")
            code, stderr = self._extract(
                run_abs, extraction_dir, entities_abs, proc_ref, cancel
            )
            if cancel.is_set():
                return self._finish(job, "cancelled", error="Collection was cancelled.")
            if code != 0:
                return self._finish(job, "failed", error=self._tool_error(stderr, "Extraction failed"))
            job["output_dir"] = str(extraction_dir.relative_to(self.data_dir))

            self._update_job(job, "stage", stage="enrich")
            douyin_count = self._count_douyin_references(extraction_dir)
            if douyin_count > 0:
                code, stderr = self._enrich(
                    extraction_dir, douyin_dir, douyin_count, proc_ref, cancel
                )
                if cancel.is_set():
                    return self._finish(job, "cancelled", error="Collection was cancelled.")
                if code != 0:
                    job["warnings"].append(
                        "Douyin enrichment failed: " + self._tool_error(stderr, "")
                    )
                else:
                    job["douyin_dir"] = str(douyin_dir.relative_to(self.data_dir))
            return self._finish(job, "completed")
        except Exception as error:  # never leave a job stuck running
            return self._finish(job, "failed", error=truncate(f"{type(error).__name__}: {error}"))
        finally:
            job.pop("_cancel_event", None)
            job.pop("_proc_ref", None)
            with self._lock:
                if self._current_job_id == job["job_id"]:
                    self._current_job_id = None

    def _finish(self, job, status, error=None):
        fields = {"status": status, "completed_at": now()}
        if error is not None:
            fields["error"] = truncate(error)
        if status == "completed":
            fields["stage"] = "done"
        self._update_job(job, status, **fields)
        return job

    def _python(self):
        return self.config.get("python") or sys.executable

    def _collect(self, job, account, prompts_abs, run_abs, limit, proc_ref, cancel, env=None):
        if _is_wsl():
            self.open_browser(account["id"])
        argv = [
            self._python(),
            str(self.collectors_dir / DOUBAO_COLLECT),
            "collect",
            "--prompts", str(prompts_abs),
            "--run-dir", str(run_abs),
            "--account-id", account["id"],
            "--profile-dir", str(account["profile_dir"]),
            "--cdp-port", str(account["cdp_port"]),
            "--run-id", job["job_id"],
            "--limit", str(limit),
            "--headed",
        ]

        def on_line(line):
            try:
                row = json.loads(line)
            except json.JSONDecodeError:
                return
            if isinstance(row, dict) and row.get("observation_id"):
                job["prompts_done"] += 1

        return self.runner.run(argv, on_line=on_line, proc_ref=proc_ref, cancel_event=cancel, env=env)

    def _extract(self, run_abs, extraction_dir, entities_abs, proc_ref, cancel):
        argv = [
            self._python(),
            str(self.collectors_dir / DOUBAO_EXTRACT),
            "--raw-dir", str(run_abs / "raw"),
            "--output-dir", str(extraction_dir),
            "--entities", str(entities_abs),
        ]
        return self.runner.run(argv, proc_ref=proc_ref, cancel_event=cancel)

    def _enrich(self, extraction_dir, douyin_dir, count, proc_ref, cancel):
        argv = [
            self._python(),
            str(self.collectors_dir / DOUYIN_METADATA),
            "--references", str(extraction_dir / "references.jsonl"),
            "--output-dir", str(douyin_dir),
            "--headless",
            "--limit", str(min(count, DOUYIN_ENRICH_LIMIT)),
        ]
        return self.runner.run(argv, proc_ref=proc_ref, cancel_event=cancel)

    @staticmethod
    def _count_observations(run_abs):
        path = run_abs / "observations.jsonl"
        if not path.exists():
            return 0
        return sum(1 for line in path.read_text(encoding="utf-8").splitlines() if line.strip())

    @staticmethod
    def _count_douyin_references(extraction_dir):
        path = extraction_dir / "references.jsonl"
        if not path.exists():
            return 0
        count = 0
        for line in path.read_text(encoding="utf-8").splitlines():
            if not line.strip():
                continue
            try:
                row = json.loads(line)
            except json.JSONDecodeError:
                continue
            url = str(row.get("canonical_url") or row.get("observed_url") or "")
            if "douyin.com" in url:
                count += 1
        return count

    @staticmethod
    def _tool_error(stderr, prefix):
        """Pick the one line a user can act on from tool output.

        The collector's login failure already reads as an instruction
        ("log in with this same profile first"); keep it verbatim.
        Otherwise take the last non-empty stderr line.
        """
        lines = [line.strip() for line in (stderr or "").splitlines() if line.strip()]
        for line in lines:
            if "log in with this same profile first" in line:
                return line
            if "Chrome not found" in line or "Chrome CDP did not start" in line:
                return line
        message = lines[-1] if lines else "no output"
        return f"{prefix}: {message}" if prefix else message


# -- HTTP ----------------------------------------------------------

class AgentRequestHandler(BaseHTTPRequestHandler):
    agent = None  # set by serve()
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def _send_json(self, status, payload):
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _read_json(self):
        length = int(self.headers.get("Content-Length") or 0)
        if length <= 0:
            return {}
        try:
            return json.loads(self.rfile.read(length).decode("utf-8"))
        except (json.JSONDecodeError, UnicodeDecodeError):
            raise AgentError(400, "Request body must be valid JSON.")

    def _require_auth(self):
        header = self.headers.get("Authorization") or ""
        if not header.startswith("Bearer "):
            raise AgentError(401, "Missing bearer token.")
        if not hmac.compare_digest(header[7:].strip(), self.agent.token):
            raise AgentError(401, "Invalid bearer token.")

    def _public_job(self, job):
        return {k: v for k, v in job.items() if not k.startswith("_")}

    def do_GET(self):
        try:
            parsed = urlparse(self.path)
            if parsed.path == "/health":
                return self._send_json(200, self.agent.health())
            if parsed.path.startswith("/jobs/"):
                self._require_auth()
                job_id = parsed.path[len("/jobs/"):]
                return self._send_json(200, self._public_job(self.agent.get_job(job_id)))
            if parsed.path.startswith("/accounts/") and parsed.path.endswith("/session"):
                self._require_auth()
                account_id = parsed.path[len("/accounts/"): -len("/session")]
                return self._send_json(200, self.agent.check_session(account_id))
            raise AgentError(404, "Not found.")
        except AgentError as error:
            self._send_json(error.status, {"error": error.message})
        except Exception as error:  # noqa: BLE001 - never crash the handler
            self._send_json(500, {"error": truncate(f"{type(error).__name__}: {error}")})

    def do_POST(self):
        try:
            parsed = urlparse(self.path)
            if parsed.path == "/jobs":
                self._require_auth()
                job = self.agent.create_job(self._read_json())
                return self._send_json(202, self._public_job(job))
            if parsed.path.startswith("/jobs/") and parsed.path.endswith("/cancel"):
                self._require_auth()
                job_id = parsed.path[len("/jobs/"): -len("/cancel")]
                job = self.agent.cancel_job(job_id)
                return self._send_json(200, self._public_job(job))
            if parsed.path.startswith("/accounts/") and parsed.path.endswith("/open-browser"):
                self._require_auth()
                account_id = parsed.path[len("/accounts/"): -len("/open-browser")]
                return self._send_json(200, self.agent.open_browser(account_id))
            raise AgentError(404, "Not found.")
        except AgentError as error:
            self._send_json(error.status, {"error": error.message})
        except Exception as error:  # noqa: BLE001 - never crash the handler
            self._send_json(500, {"error": truncate(f"{type(error).__name__}: {error}")})


def build_agent(config_path, data_dir=None, port=None):
    config, created = Agent.load_config(config_path)
    if data_dir is not None:
        config["data_dir"] = str(data_dir)
    if port is not None:
        config["port"] = port
    collectors_dir = Path(__file__).resolve().parent
    agent = Agent(config, collectors_dir)
    return agent, created


def serve(agent, host, port):
    AgentRequestHandler.agent = agent
    server = ThreadingHTTPServer((host, port), AgentRequestHandler)
    print(f"GEOVis host agent {VERSION} listening on http://{host}:{port}", flush=True)
    previous_term = None
    if threading.current_thread() is threading.main_thread():
        def stop(signum, frame):
            raise KeyboardInterrupt
        previous_term = signal.signal(signal.SIGTERM, stop)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()
        for bridge in agent._browser_bridges.values():
            bridge.close()
        if previous_term is not None:
            signal.signal(signal.SIGTERM, previous_term)


def main(argv=None):
    # Local control traffic must not go through a system HTTP proxy.
    for name in ("NO_PROXY", "no_proxy"):
        os.environ[name] = ",".join(filter(None, [os.environ.get(name), "localhost", "127.0.0.1", "host.docker.internal"]))
    parser = argparse.ArgumentParser(description="GEOVis host agent")
    parser.add_argument("--config", type=Path,
                        default=Path(__file__).resolve().parent / "agent.json")
    parser.add_argument("--host", default=None)
    parser.add_argument("--port", type=int, default=None)
    parser.add_argument("--data-dir", type=Path, default=None)
    args = parser.parse_args(argv)

    agent, created = build_agent(args.config, args.data_dir, args.port)
    config_path = args.config
    if created:
        print(f"Created {config_path} with a fresh token.", flush=True)
        print("The app reads the token from this file automatically;", flush=True)
        print("no setup needed — each account gets its own Chrome profile", flush=True)
        print("in your application-data folder unless profile_dir is set.", flush=True)
        print("Connect Doubao from the Accounts page to log in once;", flush=True)
        print("later runs are automatic.", flush=True)
    serve(agent, args.host or DEFAULT_HOST, args.port or agent.config.get("port", DEFAULT_PORT))


if __name__ == "__main__":
    main()
