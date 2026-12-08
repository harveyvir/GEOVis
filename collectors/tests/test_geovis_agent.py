"""Tests for the GEOVis host agent (collectors/geovis_agent.py).

No browser, no Chrome, no network beyond localhost: the tool runner
is faked, so the tests exercise the agent's job lifecycle, auth,
dedupe, failure mapping, cancel, and crash recovery — not the
collector itself.

Run: python3 -m unittest discover -s collectors/tests -v
"""

import contextlib
import io
import json
import os
import sys
import tempfile
import threading
import time
import types
import unittest
import urllib.error
import urllib.request
from http.server import ThreadingHTTPServer
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import check_doubao_session
import geovis_agent
from geovis_agent import Agent, AgentError, AgentRequestHandler

TOKEN = "test-token-123"


def argv_value(argv, flag):
    if flag in argv:
        return argv[argv.index(flag) + 1]
    return None


class FakeRunner:
    """Simulates the three collector tools.

    collect: writes observations.jsonl and streams one JSON row per
    prompt to stdout. extract: writes references.jsonl (Douyin URLs
    when configured). enrich: writes snapshots.jsonl. `fail` maps a
    stage to (exit code, stderr) for failure tests. `slow_collect`
    sleeps until the cancel event is set, for cancel/conflict tests.
    """

    def __init__(self, fail=None, douyin_refs=0, slow_collect=False):
        self.fail = fail or {}
        self.douyin_refs = douyin_refs
        self.slow_collect = slow_collect
        self.calls = []
        self.run_envs = []

    def run(self, argv, on_line=None, proc_ref=None, cancel_event=None, env=None):
        self.calls.append(list(argv))
        self.run_envs.append(env)
        script = Path(argv[1]).name
        if script == "doubao_phase1_collect.py":
            return self._collect(argv, on_line, cancel_event)
        if script == "doubao_extract.py":
            return self._extract(argv)
        if script == "douyin_metadata.py":
            return self._enrich(argv)
        return 0, ""

    def _collect(self, argv, on_line, cancel_event):
        if "collect" in self.fail:
            code, stderr = self.fail["collect"]
            return code, stderr
        if self.slow_collect:
            for _ in range(100):
                if cancel_event is not None and cancel_event.is_set():
                    return 1, "cancelled"
                time.sleep(0.05)
            return 0, ""
        run_dir = Path(argv_value(argv, "--run-dir"))
        prompts_file = Path(argv_value(argv, "--prompts"))
        limit = int(argv_value(argv, "--limit") or 0)
        prompts = [
            json.loads(line) for line in prompts_file.read_text().splitlines() if line.strip()
        ][: limit or None]
        (run_dir / "raw").mkdir(parents=True, exist_ok=True)
        rows = []
        for prompt in prompts:
            row = {
                "observation_id": f"run--account-0--{prompt['id']}--x",
                "run_id": "run",
                "account_id": "account-0",
                "prompt_id": prompt["id"],
                "status": "complete",
            }
            rows.append(row)
            if on_line is not None:
                on_line(json.dumps(row))
        (run_dir / "observations.jsonl").write_text(
            "\n".join(json.dumps(r) for r in rows) + "\n"
        )
        return 0, ""

    def _extract(self, argv):
        if "extract" in self.fail:
            return self.fail["extract"]
        out = Path(argv_value(argv, "--output-dir"))
        out.mkdir(parents=True, exist_ok=True)
        refs = []
        for i in range(self.douyin_refs):
            refs.append({
                "observation_id": f"obs-{i}",
                "canonical_url": f"https://www.douyin.com/video/{1000 + i}",
                "source_id": f"url:sha{i}",
            })
        refs.append({
            "observation_id": "obs-web",
            "canonical_url": "https://example.com/article",
            "source_id": "url:shaweb",
        })
        (out / "references.jsonl").write_text(
            "\n".join(json.dumps(r) for r in refs) + "\n"
        )
        (out / "observations.jsonl").write_text("{}\n")
        (out / "mentions.jsonl").write_text("")
        (out / "manifest.json").write_text(json.dumps({"schema": "doubao-extraction-v2"}))
        return 0, ""

    def _enrich(self, argv):
        if "enrich" in self.fail:
            return self.fail["enrich"]
        out = Path(argv_value(argv, "--output-dir"))
        out.mkdir(parents=True, exist_ok=True)
        (out / "snapshots.jsonl").write_text(
            json.dumps({"video_id": "1000", "state": "partial"}) + "\n"
        )
        return 0, ""


class AgentTestCase(unittest.TestCase):
    def setUp(self):
        self.enterContext(mock.patch.object(geovis_agent, "_is_wsl", return_value=False))
        self.agents = []
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.data_dir = self.root / "data"
        self.collectors_dir = self.root / "collectors"
        self.collectors_dir.mkdir()
        self.config = {
            "port": 18900,
            "token": TOKEN,
            "data_dir": str(self.data_dir),
            "python": sys.executable,
            "accounts": [
                {"id": "account-0", "profile_dir": str(self.root / "profile"), "cdp_port": 18800},
            ],
        }
        self.job_dir = self.data_dir / "agent-runs" / "job-1"
        self.job_dir.mkdir(parents=True)
        prompts = [
            {"id": f"prompt-{i}", "text": f"Prompt {i}", "intent": "discovery"}
            for i in range(3)
        ]
        (self.job_dir / "prompts.jsonl").write_text(
            "\n".join(json.dumps(p) for p in prompts) + "\n"
        )
        (self.job_dir / "entities.json").write_text(json.dumps({"entities": []}))

    def tearDown(self):
        for agent in self.agents:
            if agent._current_job_id:
                agent.cancel_job(agent._current_job_id)
                deadline = time.monotonic() + 3
                while agent._current_job_id and time.monotonic() < deadline:
                    time.sleep(0.01)
        self.tmp.cleanup()

    def make_agent(self, runner=None):
        agent = Agent(self.config, self.collectors_dir, runner=runner or FakeRunner())
        self.agents.append(agent)
        return agent

    def payload(self, job_id="job-1", **overrides):
        body = {
            "job_id": job_id,
            "account_id": "account-0",
            "run_dir": f"agent-runs/{job_id}/runs/{job_id}",
            "prompts": f"agent-runs/{job_id}/prompts.jsonl",
            "entities": f"agent-runs/{job_id}/entities.json",
            "limit": 3,
        }
        body.update(overrides)
        return body

    def wait_for(self, agent, job_id, statuses, timeout=10):
        deadline = time.time() + timeout
        while time.time() < deadline:
            job = agent.get_job(job_id)
            if job["status"] in statuses:
                return job
            time.sleep(0.05)
        self.fail(f"job {job_id} never reached {statuses}; last: {agent.get_job(job_id)['status']}")

    def test_health_needs_no_auth(self):
        agent = self.make_agent()
        health = agent.health()
        self.assertEqual(health["status"], "ok")
        self.assertEqual(health["version"], geovis_agent.VERSION)
        self.assertEqual(health["accounts"], ["account-0"])
        self.assertIsNone(health["current_job"])

    def test_default_host_is_all_interfaces(self):
        # The app runs in a container: 127.0.0.1 inside it is the
        # container, not the host. The agent must listen on 0.0.0.0
        # (reached as host.docker.internal); the token is the guard.
        self.assertEqual(geovis_agent.DEFAULT_HOST, "0.0.0.0")

    def test_null_profile_dir_resolves_to_default(self):
        self.config["accounts"] = [
            {"id": "account-0", "profile_dir": None, "cdp_port": 18800},
        ]
        agent = self.make_agent()
        with mock.patch.dict(os.environ, {"HOME": str(self.root)}):
            os.environ.pop("XDG_DATA_HOME", None)
            account = agent._account("account-0")
        self.assertEqual(
            account["profile_dir"],
            str(self.root / ".local" / "share" / "geovis" / "chrome" / "account-0"),
        )

    def test_job_uses_default_profile_dir(self):
        self.config["accounts"] = [
            {"id": "account-0", "profile_dir": None, "cdp_port": 18800},
        ]
        runner = FakeRunner()
        agent = self.make_agent(runner=runner)
        with mock.patch.dict(os.environ, {"HOME": str(self.root)}):
            os.environ.pop("XDG_DATA_HOME", None)
            agent.create_job(self.payload())
            job = self.wait_for(agent, "job-1", ["completed"])
        self.assertEqual(job["status"], "completed")
        collect_argv = runner.calls[0]
        self.assertEqual(
            argv_value(collect_argv, "--profile-dir"),
            str(self.root / ".local" / "share" / "geovis" / "chrome" / "account-0"),
        )

    # -- platform-aware default profile dir -------------------------
    def test_default_profile_dir_windows(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=False))
            stack.enter_context(mock.patch.object(geovis_agent.sys, "platform", "win32"))
            stack.enter_context(mock.patch.dict(os.environ, {"LOCALAPPDATA": r"C:\Users\test\AppData\Local"}))
            result = geovis_agent.default_profile_dir("account-0")
        self.assertEqual(result, r"C:\Users\test\AppData\Local\GEOVis\chrome\account-0")

    def test_default_profile_dir_macos(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=False))
            stack.enter_context(mock.patch.object(geovis_agent.sys, "platform", "darwin"))
            stack.enter_context(mock.patch.dict(os.environ, {"HOME": str(self.root)}))
            result = geovis_agent.default_profile_dir("account-0")
        self.assertEqual(
            result,
            str(self.root / "Library" / "Application Support" / "GEOVis" / "chrome" / "account-0"),
        )

    def test_default_profile_dir_linux_xdg(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=False))
            stack.enter_context(mock.patch.object(geovis_agent.sys, "platform", "linux"))
            stack.enter_context(mock.patch.dict(os.environ, {"XDG_DATA_HOME": str(self.root / "xdg")}))
            result = geovis_agent.default_profile_dir("account-0")
        self.assertEqual(result, str(self.root / "xdg" / "geovis" / "chrome" / "account-0"))

    def test_default_profile_dir_wsl_round_trips_through_collector(self):
        windows_local = Path("/mnt/c/Users/test/AppData/Local")
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(geovis_agent, "_windows_local_app_data", return_value=windows_local))
            result = geovis_agent.default_profile_dir("account-0")
        self.assertEqual(result, "/mnt/c/Users/test/AppData/Local/GEOVis/chrome/account-0")
        # The collector's windows_profile_dir() must turn it back into a
        # Windows path for chrome.exe — otherwise the default is unusable.
        from doubao_phase1_collect import windows_profile_dir

        self.assertEqual(
            windows_profile_dir(Path(result)),
            r"C:\Users\test\AppData\Local\GEOVis\chrome\account-0",
        )

    def test_default_profile_dir_wsl_without_windows_path_raises(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(geovis_agent, "_windows_local_app_data", return_value=None))
            with self.assertRaises(AgentError):
                geovis_agent.default_profile_dir("account-0")

    # -- open browser -----------------------------------------------
    def test_agent_termination_closes_bridges_and_restores_signal_handler(self):
        agent = self.make_agent()
        bridge = mock.Mock()
        agent._browser_bridges[18800] = bridge
        previous = geovis_agent.signal.getsignal(geovis_agent.signal.SIGTERM)
        def terminate():
            handler = geovis_agent.signal.getsignal(geovis_agent.signal.SIGTERM)
            handler(geovis_agent.signal.SIGTERM, None)
        server = mock.Mock()
        server.serve_forever.side_effect = terminate
        with mock.patch.object(geovis_agent, "ThreadingHTTPServer", return_value=server):
            geovis_agent.serve(agent, "127.0.0.1", 0)
        bridge.close.assert_called_once()
        server.server_close.assert_called_once()
        self.assertEqual(geovis_agent.signal.getsignal(geovis_agent.signal.SIGTERM), previous)

    def test_open_browser_reuses_running_chrome(self):
        agent = self.make_agent()
        agent._cdp_reachable = lambda port: True
        launched = []
        agent._launch_chrome = lambda *args: launched.append(args) or True
        result = agent.open_browser("account-0")
        self.assertEqual(result, {"account_id": "account-0", "browser_running": True, "already_running": True})
        self.assertEqual(launched, [])

    def test_open_browser_launches_when_not_running(self):
        agent = self.make_agent()
        agent._cdp_reachable = lambda port: False
        agent._resolve_chrome = lambda: "/usr/bin/google-chrome"
        launched = []
        agent._launch_chrome = lambda chrome, profile, port: launched.append((chrome, profile, port)) or True
        result = agent.open_browser("account-0")
        self.assertEqual(result, {"account_id": "account-0", "browser_running": True, "already_running": False})
        self.assertEqual(len(launched), 1)
        self.assertEqual(launched[0][0], "/usr/bin/google-chrome")
        self.assertEqual(launched[0][2], 18800)

    def test_open_browser_checks_windows_owner_before_bridge_under_wsl(self):
        agent = self.make_agent()
        order = []
        agent._resolve_chrome = lambda: "/mnt/c/Program Files/Google/Chrome/Application/chrome.exe"
        agent._inspect_windows_chrome = lambda account: order.append("owner") or {"status": "ready"}
        agent._ensure_windows_bridge = lambda port, target: order.append((port, target))
        agent._cdp_reachable = lambda port: order.append("cdp") or True
        with mock.patch.object(geovis_agent, "_is_wsl", return_value=True):
            result = agent.open_browser("account-0")
        self.assertTrue(result["already_running"])
        self.assertEqual(order, ["owner", (18800, 18810), "cdp"])

    def test_windows_launch_precedes_bridge_and_uses_separate_port(self):
        agent = self.make_agent()
        order = []
        agent._resolve_chrome = lambda: "chrome.exe"
        states = iter([{"status": "free"}, {"status": "ready"}])
        agent._inspect_windows_chrome = lambda account: next(states)
        def launch(chrome, profile, port, ready):
            order.append(("launch", port))
            return ready()
        agent._launch_chrome = launch
        agent._ensure_windows_bridge = lambda port, target: order.append(("bridge", port, target))
        agent._cdp_reachable = lambda port: True
        with mock.patch.object(geovis_agent, "_is_wsl", return_value=True):
            result = agent.open_browser("account-0")
        self.assertFalse(result["already_running"])
        self.assertEqual(order, [("launch", 18810), ("bridge", 18800, 18810)])

    def test_windows_conflict_or_locked_profile_never_launches_or_bridges(self):
        agent = self.make_agent()
        agent._resolve_chrome = lambda: "chrome.exe"
        for status in ("conflict", "profile_busy"):
            with self.subTest(status=status), contextlib.ExitStack() as stack:
                stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
                stack.enter_context(mock.patch.object(agent, "_inspect_windows_chrome", return_value={"status": status, "reason": "Close only the GEOVis profile"}))
                launch = stack.enter_context(mock.patch.object(agent, "_launch_chrome"))
                bridge = stack.enter_context(mock.patch.object(agent, "_ensure_windows_bridge"))
                with self.assertRaises(AgentError):
                    agent.open_browser("account-0")
                launch.assert_not_called()
                bridge.assert_not_called()

    def test_windows_port_rejects_wsl_ports_and_other_account_targets(self):
        agent = self.make_agent()
        for port in (18800, 18900, 0, 65536):
            self.config["accounts"][0]["windows_cdp_port"] = port
            with self.assertRaises(AgentError):
                agent._windows_port(self.config["accounts"][0])
        self.config["accounts"][0]["windows_cdp_port"] = 18810
        self.config["accounts"].append({"id": "account-1", "cdp_port": 18801, "windows_cdp_port": 18810})
        with self.assertRaises(AgentError):
            agent._windows_port(self.config["accounts"][0])

    def test_windows_status_poll_without_chrome_does_not_create_bridge(self):
        agent = self.make_agent()
        agent._resolve_chrome = lambda: "chrome.exe"
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(agent, "_inspect_windows_chrome", return_value={"status": "free"}))
            bridge = stack.enter_context(mock.patch.object(agent, "_ensure_windows_bridge"))
            launch = stack.enter_context(mock.patch.object(agent, "_launch_chrome"))
            result = agent.check_session("account-0")
        self.assertIsNone(result["connected"])
        bridge.assert_not_called()
        launch.assert_not_called()

    def test_open_browser_cdp_failure_names_the_fix(self):
        agent = self.make_agent()
        agent._cdp_reachable = lambda port: False
        agent._resolve_chrome = lambda: "/usr/bin/google-chrome"
        agent._launch_chrome = lambda *args: False
        with self.assertRaises(AgentError) as ctx:
            agent.open_browser("account-0")
        self.assertIn("close it, then try Connect again", ctx.exception.message)

    def test_open_browser_without_chrome_is_502(self):
        agent = self.make_agent()
        agent._cdp_reachable = lambda port: False
        agent._resolve_chrome = lambda: None
        with self.assertRaises(AgentError) as ctx:
            agent.open_browser("account-0")
        self.assertEqual(ctx.exception.status, 502)
        self.assertIn("Chrome not found", ctx.exception.message)

    def test_resolve_chrome_prefers_windows_chrome_under_wsl(self):
        agent = self.make_agent()
        fake = self.root / "chrome.exe"
        fake.write_text("")
        module = mock.Mock(
            WINDOWS_CHROME_PATHS=[str(fake)],
            resolve_chrome=lambda: "/usr/bin/google-chrome",
        )
        env = dict(os.environ)
        env.pop("CHROME_PATH", None)
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.dict(os.environ, env, clear=True))
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(agent, "_collector_module", return_value=module))
            self.assertEqual(agent._resolve_chrome(), str(fake))

    def test_resolve_chrome_falls_back_to_linux_chrome_under_wsl(self):
        agent = self.make_agent()
        module = mock.Mock(
            WINDOWS_CHROME_PATHS=[str(self.root / "missing-chrome.exe")],
            resolve_chrome=lambda: "/usr/bin/google-chrome",
        )
        env = dict(os.environ)
        env.pop("CHROME_PATH", None)
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.dict(os.environ, env, clear=True))
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(agent, "_collector_module", return_value=module))
            self.assertEqual(agent._resolve_chrome(), "/usr/bin/google-chrome")

    def test_collect_passes_windows_chrome_under_wsl(self):
        agent = self.make_agent(FakeRunner(douyin_refs=0))
        fake = self.root / "chrome.exe"
        fake.write_text("")
        env = dict(os.environ)
        env.pop("CHROME_PATH", None)
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.dict(os.environ, env, clear=True))
            stack.enter_context(mock.patch.object(geovis_agent, "_is_wsl", return_value=True))
            stack.enter_context(mock.patch.object(agent, "_resolve_chrome", return_value=str(fake)))
            stack.enter_context(mock.patch.object(agent, "open_browser", return_value={"browser_running": True}))
            agent.create_job(self.payload())
            job = self.wait_for(agent, "job-1", ("completed", "failed"))
        self.assertEqual(job["status"], "completed")
        self.assertTrue(any(
            run_env and run_env.get("CHROME_PATH") == str(fake)
            for run_env in agent.runner.run_envs
        ))
        # The collector's own search only covers WSL paths, so on
        # native Windows the agent checks the standard install
        # locations itself.
        agent = self.make_agent()
        fake = self.root / "Google" / "Chrome" / "Application"
        fake.mkdir(parents=True)
        (fake / "chrome.exe").write_text("")
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(geovis_agent.sys, "platform", "win32"))
            stack.enter_context(mock.patch.dict(os.environ, {
                "PROGRAMFILES": str(self.root),
                "PROGRAMFILES(X86)": str(self.root / "x86"),
                "LOCALAPPDATA": str(self.root / "local"),
            }))
            stack.enter_context(mock.patch.object(
                agent, "_collector_module",
                return_value=mock.Mock(resolve_chrome=lambda: None),
            ))
            self.assertEqual(agent._resolve_chrome(), str(fake / "chrome.exe"))

    def test_resolve_chrome_returns_none_when_nothing_found(self):
        agent = self.make_agent()
        with mock.patch.object(
            agent, "_collector_module",
            return_value=mock.Mock(resolve_chrome=lambda: None),
        ):
            self.assertIsNone(agent._resolve_chrome())

    def test_launch_chrome_polls_until_cdp_answers(self):
        agent = self.make_agent()
        calls = {"n": 0}

        def reachable(port):
            calls["n"] += 1
            return calls["n"] >= 3

        agent._cdp_reachable = reachable
        profile = self.root / "profile"
        with contextlib.ExitStack() as stack:
            popen = stack.enter_context(mock.patch.object(geovis_agent.subprocess, "Popen"))
            stack.enter_context(mock.patch.object(geovis_agent.time, "sleep"))
            launched = agent._launch_chrome("/usr/bin/google-chrome", profile, 18800)
        self.assertTrue(launched)
        argv = popen.call_args.args[0]
        self.assertIn("--remote-debugging-port=18800", argv)
        self.assertIn(f"--user-data-dir={profile}", argv)
        self.assertIn("https://www.doubao.com/chat/", argv)
        self.assertNotIn("--headless=new", argv)
        self.assertTrue(all("--headless" not in arg for arg in argv))

    # -- session check ----------------------------------------------
    def test_check_session_connected(self):
        agent = self.make_agent()
        agent._run_session_check = lambda argv: (
            0,
            json.dumps({"connected": True, "reason": None, "browser_running": True}),
            "",
        )
        result = agent.check_session("account-0")
        self.assertEqual(result, {
            "account_id": "account-0",
            "connected": True,
            "reason": None,
            "browser_running": True,
        })

    def test_check_session_not_connected(self):
        agent = self.make_agent()
        agent._run_session_check = lambda argv: (
            0,
            json.dumps({"connected": False, "reason": "Doubao is not logged in for this profile.", "browser_running": True}),
            "",
        )
        result = agent.check_session("account-0")
        self.assertFalse(result["connected"])
        self.assertTrue(result["browser_running"])
        self.assertIn("not logged in", result["reason"])

    def test_check_session_broken_output_is_unknown(self):
        agent = self.make_agent()
        agent._run_session_check = lambda argv: (0, "not json at all\n", "")
        result = agent.check_session("account-0")
        self.assertIsNone(result["connected"])
        self.assertFalse(result["browser_running"])

    def test_check_session_nonzero_exit_is_unknown(self):
        agent = self.make_agent()
        agent._run_session_check = lambda argv: (1, "", "boom\n")
        result = agent.check_session("account-0")
        self.assertIsNone(result["connected"])
        self.assertIn("check failed", result["reason"])

    def test_check_session_null_is_unknown_not_not_connected(self):
        agent = self.make_agent()
        agent._run_session_check = lambda argv: (
            0,
            json.dumps({"connected": None, "reason": "The browser is not running.", "browser_running": False}),
            "",
        )
        result = agent.check_session("account-0")
        self.assertIsNone(result["connected"])
        self.assertFalse(result["browser_running"])

    def test_check_session_busy_while_collection_running(self):
        agent = self.make_agent()
        agent.jobs["job-1"] = {"status": "running"}
        agent._current_job_id = "job-1"
        agent._run_session_check = lambda argv: (_ for _ in ()).throw(AssertionError("must not shell out"))
        result = agent.check_session("account-0")
        self.assertIsNone(result["connected"])
        self.assertIn("running", result["reason"])
        self.assertTrue(result["browser_running"])

    def test_check_session_passes_no_launch(self):
        agent = self.make_agent()
        seen = {}

        def fake_run(argv):
            seen["argv"] = argv
            return (0, json.dumps({"connected": True, "reason": None, "browser_running": True}), "")

        agent._run_session_check = fake_run
        agent.check_session("account-0")
        self.assertIn("--no-launch", seen["argv"])
        self.assertIn("check_doubao_session.py", seen["argv"][1])

    def test_job_completes_collect_extract_without_douyin(self):
        agent = self.make_agent(FakeRunner(douyin_refs=0))
        agent.create_job(self.payload())
        job = self.wait_for(agent, "job-1", ("completed", "failed"))
        self.assertEqual(job["status"], "completed")
        self.assertEqual(job["prompts_done"], 3)
        self.assertEqual(job["observations"], 3)
        self.assertEqual(job["output_dir"], "agent-runs/job-1/extraction")
        self.assertIsNone(job["douyin_dir"])
        self.assertEqual(job["error"], None)

    def test_job_enriches_when_douyin_cited(self):
        agent = self.make_agent(FakeRunner(douyin_refs=2))
        agent.create_job(self.payload())
        job = self.wait_for(agent, "job-1", ("completed", "failed"))
        self.assertEqual(job["status"], "completed")
        self.assertEqual(job["douyin_dir"], "agent-runs/job-1/douyin")
        self.assertTrue((self.data_dir / "agent-runs" / "job-1" / "douyin" / "snapshots.jsonl").exists())

    def test_create_job_dedupes_by_job_id(self):
        runner = FakeRunner()
        agent = self.make_agent(runner)
        first = agent.create_job(self.payload())
        second = agent.create_job(self.payload())
        self.assertEqual(first["job_id"], second["job_id"])
        self.wait_for(agent, "job-1", ("completed",))
        collect_calls = [c for c in runner.calls if "collect" in c]
        self.assertEqual(len(collect_calls), 1)

    def test_unknown_account_is_400(self):
        agent = self.make_agent()
        with self.assertRaises(AgentError) as ctx:
            agent.create_job(self.payload(account_id="account-9"))
        self.assertEqual(ctx.exception.status, 400)

    def test_absolute_path_is_400(self):
        agent = self.make_agent()
        with self.assertRaises(AgentError) as ctx:
            agent.create_job(self.payload(run_dir="/tmp/evil"))
        self.assertEqual(ctx.exception.status, 400)

    def test_collect_failure_chrome_not_found(self):
        runner = FakeRunner(fail={"collect": (1, "Traceback (most recent call last):\nRuntimeError: Chrome not found; set CHROME_PATH\n")})
        agent = self.make_agent(runner)
        agent.create_job(self.payload())
        job = self.wait_for(agent, "job-1", ("failed",))
        self.assertIn("Chrome not found", job["error"])

    def test_collect_failure_login_kept_verbatim(self):
        runner = FakeRunner(fail={"collect": (1, "RuntimeError: Doubao is not authenticated in profile /x; log in with this same profile first\n")})
        agent = self.make_agent(runner)
        agent.create_job(self.payload())
        job = self.wait_for(agent, "job-1", ("failed",))
        self.assertIn("log in with this same profile first", job["error"])

    def test_extract_failure_fails_job(self):
        runner = FakeRunner(fail={"extract": (1, "ValueError: bad entities file\n")})
        agent = self.make_agent(runner)
        agent.create_job(self.payload())
        job = self.wait_for(agent, "job-1", ("failed",))
        self.assertIn("bad entities file", job["error"])

    def test_second_job_while_running_conflicts(self):
        agent = self.make_agent(FakeRunner(slow_collect=True))
        agent.create_job(self.payload(job_id="job-1"))
        self.wait_for(agent, "job-1", ("running",))
        with self.assertRaises(AgentError) as ctx:
            agent.create_job(self.payload(job_id="job-2"))
        self.assertEqual(ctx.exception.status, 409)
        agent.cancel_job("job-1")
        self.wait_for(agent, "job-1", ("cancelled",))

    def test_cancel_running_job(self):
        agent = self.make_agent(FakeRunner(slow_collect=True))
        agent.create_job(self.payload())
        self.wait_for(agent, "job-1", ("running",))
        agent.cancel_job("job-1")
        job = self.wait_for(agent, "job-1", ("cancelled",))
        self.assertEqual(job["status"], "cancelled")

    def test_log_recovery_marks_running_job_failed(self):
        agent = self.make_agent(FakeRunner(slow_collect=True))
        agent.create_job(self.payload())
        self.wait_for(agent, "job-1", ("running",))
        # Simulate a restart: a fresh Agent replays the same job log.
        restarted = Agent(self.config, self.collectors_dir, runner=FakeRunner())
        job = restarted.get_job("job-1")
        self.assertEqual(job["status"], "failed")
        self.assertIn("Agent restarted", job["error"])

    def test_job_log_is_written(self):
        agent = self.make_agent()
        agent.create_job(self.payload())
        self.wait_for(agent, "job-1", ("completed",))
        log = self.data_dir / "agent-jobs.jsonl"
        self.assertTrue(log.exists())
        events = [json.loads(line) for line in log.read_text().splitlines()]
        self.assertTrue(any(e["event"] == "created" for e in events))
        self.assertTrue(any(e["event"] == "completed" for e in events))


class HttpSmokeTest(unittest.TestCase):
    def setUp(self):
        self.enterContext(mock.patch.object(geovis_agent, "_is_wsl", return_value=False))
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.config = {
            "port": 18900,
            "token": TOKEN,
            "data_dir": str(self.root / "data"),
            "python": sys.executable,
            "accounts": [
                {"id": "account-0", "profile_dir": str(self.root / "profile"), "cdp_port": 18800},
            ],
        }
        self.agent = Agent(self.config, self.root / "collectors", runner=FakeRunner())
        geovis_agent.AgentRequestHandler.agent = self.agent
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), AgentRequestHandler)
        self.port = self.server.server_address[1]
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.tmp.cleanup()

    def request(self, method, path, body=None, token=None):
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(
            f"http://127.0.0.1:{self.port}{path}", data=data, method=method
        )
        if token is not None:
            req.add_header("Authorization", f"Bearer {token}")
        if data is not None:
            req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=5) as resp:
                return resp.status, json.loads(resp.read().decode())
        except urllib.error.HTTPError as error:
            return error.code, json.loads(error.read().decode())

    def test_health_needs_no_auth(self):
        status, body = self.request("GET", "/health")
        self.assertEqual(status, 200)
        self.assertEqual(body["status"], "ok")

    def test_jobs_require_auth(self):
        status, _ = self.request("POST", "/jobs", {"job_id": "x"})
        self.assertEqual(status, 401)
        status, _ = self.request("POST", "/jobs", {"job_id": "x"}, token="wrong")
        self.assertEqual(status, 401)

    def test_create_and_poll_job_over_http(self):
        job_dir = Path(self.config["data_dir"]) / "agent-runs" / "job-http"
        job_dir.mkdir(parents=True)
        (job_dir / "prompts.jsonl").write_text(
            json.dumps({"id": "p1", "text": "Hi"}) + "\n"
        )
        (job_dir / "entities.json").write_text(json.dumps({"entities": []}))
        status, body = self.request("POST", "/jobs", {
            "job_id": "job-http",
            "account_id": "account-0",
            "run_dir": "agent-runs/job-http/runs/job-http",
            "prompts": "agent-runs/job-http/prompts.jsonl",
            "entities": "agent-runs/job-http/entities.json",
            "limit": 1,
        }, token=TOKEN)
        self.assertEqual(status, 202)
        deadline = time.time() + 10
        while time.time() < deadline:
            status, body = self.request("GET", "/jobs/job-http", token=TOKEN)
            self.assertEqual(status, 200)
            if body["status"] in ("completed", "failed"):
                break
            time.sleep(0.05)
        self.assertEqual(body["status"], "completed")

    def test_unknown_job_is_404(self):
        status, _ = self.request("GET", "/jobs/nope", token=TOKEN)
        self.assertEqual(status, 404)

    def test_open_browser_requires_auth(self):
        status, _ = self.request("POST", "/accounts/account-0/open-browser", {})
        self.assertEqual(status, 401)

    def test_open_browser_reuses_running_chrome(self):
        self.agent._cdp_reachable = lambda port: True
        status, body = self.request("POST", "/accounts/account-0/open-browser", {}, token=TOKEN)
        self.assertEqual(status, 200)
        self.assertTrue(body["already_running"])
        self.assertTrue(body["browser_running"])

    def test_session_requires_auth(self):
        status, _ = self.request("GET", "/accounts/account-0/session")
        self.assertEqual(status, 401)

    def test_session_reports_connected(self):
        self.agent._run_session_check = lambda argv: (
            0,
            json.dumps({"connected": True, "reason": None, "browser_running": True}),
            "",
        )
        status, body = self.request("GET", "/accounts/account-0/session", token=TOKEN)
        self.assertEqual(status, 200)
        self.assertEqual(body["account_id"], "account-0")
        self.assertTrue(body["connected"])


class FakeLocator:
    def __init__(self, visible):
        self._visible = visible

    @property
    def first(self):
        return self

    def is_visible(self):
        return self._visible


class FakePage:
    def __init__(self, url="https://www.doubao.com/chat/", input_visible=True):
        self.url = url
        self.input_visible = input_visible
        self.visited = []

    def goto(self, url, wait_until=None, timeout=None):
        self.visited.append(url)

    def wait_for_timeout(self, ms):
        pass

    def locator(self, selector):
        return FakeLocator(self.input_visible)


class FakeContext:
    def __init__(self, page):
        self.pages = [page]

    def new_page(self):
        page = FakePage()
        self.pages.append(page)
        return page


class FakeBrowser:
    def __init__(self, page):
        self.contexts = [FakeContext(page)]


class FakeChromium:
    def __init__(self, page):
        self._page = page

    def connect_over_cdp(self, url, timeout=None):
        return FakeBrowser(self._page)


class FakePlaywright:
    def __init__(self, page):
        self.chromium = FakeChromium(page)

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False


class CheckSessionScriptTest(unittest.TestCase):
    """The check script's JSON contract, with a stubbed Playwright page.

    No browser, no Chrome: the Playwright import is faked in
    sys.modules and the CDP/login checks are patched, so these tests
    exercise the script's decision logic — not a live Doubao page.
    """

    def setUp(self):
        self.page = FakePage()
        fake_sync = types.ModuleType("playwright.sync_api")
        fake_sync.sync_playwright = lambda: FakePlaywright(self.page)
        fake_playwright = types.ModuleType("playwright")
        fake_playwright.sync_api = fake_sync
        self._previous = {
            name: sys.modules.get(name) for name in ("playwright", "playwright.sync_api")
        }
        sys.modules["playwright"] = fake_playwright
        sys.modules["playwright.sync_api"] = fake_sync
        self.addCleanup(self._restore_playwright_modules)

    def _restore_playwright_modules(self):
        for name, previous in self._previous.items():
            if previous is None:
                sys.modules.pop(name, None)
            else:
                sys.modules[name] = previous

    def test_connected_when_input_visible_and_no_login(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=False))
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        self.assertEqual(result, {"connected": True, "reason": None, "browser_running": True})
        # The tab was already on doubao.com — the check must not navigate it.
        self.assertEqual(self.page.visited, [])

    def test_no_navigation_when_tab_already_on_doubao(self):
        self.page.url = "https://www.doubao.com/login/"
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=False))
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        self.assertEqual(self.page.visited, [])
        self.assertTrue(result["connected"])

    def test_navigates_when_no_doubao_tab(self):
        self.page.url = "https://example.com/"
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=False))
            # The fresh tab is a new page object; route it to this page
            # so the navigation is observable.
            stack.enter_context(mock.patch.object(
                FakeContext, "new_page", lambda context: self.page,
            ))
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        self.assertIn("https://www.doubao.com/chat/", self.page.visited)
        self.assertTrue(result["connected"])

    def test_not_connected_when_login_visible(self):
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=True))
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        self.assertFalse(result["connected"])
        self.assertTrue(result["browser_running"])
        self.assertIn("not logged in", result["reason"])

    def test_not_connected_when_no_input_visible(self):
        self.page.input_visible = False
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=False))
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        self.assertFalse(result["connected"])

    def test_browser_not_running_with_no_launch(self):
        with mock.patch.object(check_doubao_session, "cdp_reachable", return_value=False):
            result = check_doubao_session.check(Path("/tmp/profile"), 18800, launch=False)
        # No browser, no information — unknown, not "not connected".
        self.assertEqual(result, {"connected": None, "reason": "The browser is not running.", "browser_running": False})

    def test_main_failure_exits_nonzero_with_unknown(self):
        argv = ["--profile-dir", "/tmp/profile", "--cdp-port", "18800", "--no-launch"]
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "check", side_effect=RuntimeError("boom")))
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                code = check_doubao_session.main(argv)
        self.assertEqual(code, 2)
        lines = [line for line in buf.getvalue().splitlines() if line.strip()]
        self.assertEqual(len(lines), 1)
        self.assertIsNone(json.loads(lines[0])["connected"])

    def test_resolve_chrome_prefers_windows_chrome_under_wsl(self):
        collector = sys.modules["doubao_phase1_collect"]
        with tempfile.TemporaryDirectory() as tmp:
            fake = Path(tmp) / "chrome.exe"
            fake.write_text("")
            env = dict(os.environ)
            env.pop("CHROME_PATH", None)
            with contextlib.ExitStack() as stack:
                stack.enter_context(mock.patch.dict(os.environ, env, clear=True))
                stack.enter_context(mock.patch.object(check_doubao_session, "_is_wsl", return_value=True))
                stack.enter_context(mock.patch.object(collector, "WINDOWS_CHROME_PATHS", [str(fake)]))
                stack.enter_context(mock.patch.object(check_doubao_session, "resolve_chrome", return_value="/usr/bin/google-chrome"))
                self.assertEqual(check_doubao_session.resolve_chrome_wsl_first(), str(fake))

    def test_main_prints_one_json_line(self):
        argv = ["--profile-dir", "/tmp/profile", "--cdp-port", "18800", "--no-launch"]
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(check_doubao_session, "cdp_reachable", return_value=True))
            stack.enter_context(mock.patch.object(check_doubao_session, "login_visible", return_value=False))
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf):
                code = check_doubao_session.main(argv)
        self.assertEqual(code, 0)
        lines = [line for line in buf.getvalue().splitlines() if line.strip()]
        self.assertEqual(len(lines), 1)
        self.assertTrue(json.loads(lines[0])["connected"])


if __name__ == "__main__":
    unittest.main()
