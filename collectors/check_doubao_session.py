#!/usr/bin/env python3
"""Check whether the Doubao web session is alive for one Chrome profile.

GEOVis-owned (not vendored): it reuses the collector's login check
(`login_visible`) and Chrome discovery (`resolve_chrome`) but never
sends a prompt — it opens doubao.com in the account's Chrome and
inspects only.

Usage:
    python check_doubao_session.py --profile-dir <dir> --cdp-port 18800 [--no-launch]

Prints exactly one JSON line:
    {"connected": bool|null, "reason": str|null, "browser_running": bool}
`connected` is true/false only when the check actually evaluated the
page. It is null when there was nothing to evaluate (the browser is
not running) or the check itself broke — those are "unknown", never
"not connected". Exit 0 means the script ran to a conclusion
(including "not connected" and "unknown"); a non-zero exit means the
script broke before it could report, and the agent treats that as
unknown too.

The check never navigates a tab that is already on doubao.com: a
poll must not reset an in-progress login or interrupt a capture.
It only navigates when there is no Doubao tab at all (fresh tab).

By default the check starts Chrome when it is not running (same
pattern as the collector). `--no-launch` skips that: it reports
browser_running false instead. The agent always passes --no-launch —
a status poll must never pop a browser window on the user's screen;
opening the browser is the Connect action's job.
"""

import argparse
import json
import os
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from doubao_phase1_collect import login_visible, resolve_chrome, windows_profile_dir


def _is_wsl():
    """True when running under Windows Subsystem for Linux."""
    try:
        text = Path("/proc/version").read_text(encoding="utf-8")
    except OSError:
        return False
    lowered = text.lower()
    return "microsoft" in lowered or "wsl" in lowered


def resolve_chrome_wsl_first():
    """Chrome discovery with the WSL preference: Windows Chrome first.

    Under WSL the user logs in in the visible Windows browser; Linux
    Chrome (found first by the collector's plain search) is the
    fallback, not the default. An explicit CHROME_PATH always wins.
    """
    if _is_wsl() and not os.environ.get("CHROME_PATH"):
        from doubao_phase1_collect import WINDOWS_CHROME_PATHS

        for candidate in WINDOWS_CHROME_PATHS:
            if os.path.exists(candidate):
                return candidate
    return resolve_chrome()


def cdp_reachable(port):
    try:
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        with opener.open(f"http://127.0.0.1:{port}/json/version", timeout=5) as response:
            json.load(response)
        return True
    except Exception:
        return False


def ensure_chrome(profile, port, launch=True):
    """Reuse a running Chrome, else start a visible one; (running, error)."""
    if cdp_reachable(port):
        return True, None
    if not launch:
        return False, None
    chrome = resolve_chrome_wsl_first()
    if not chrome:
        return False, "Chrome was not found on this machine."
    profile.mkdir(parents=True, exist_ok=True)
    launch_profile = str(profile)
    if chrome.lower().endswith(".exe") and launch_profile.startswith("/mnt/"):
        launch_profile = windows_profile_dir(profile)
    command = [
        chrome, "--no-sandbox", "--disable-dev-shm-usage",
        f"--remote-debugging-port={port}",
        f"--user-data-dir={launch_profile}",
        "--disable-extensions",
    ]
    subprocess.Popen(command, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(30):
        if cdp_reachable(port):
            return True, None
        time.sleep(1)
    return False, "Chrome did not start."


def check(profile, port, launch=True):
    """The collector's exact pre-collect login check, read-only."""
    running, error = ensure_chrome(profile, port, launch=launch)
    if not running:
        # No browser, no information — unknown, not "not connected".
        return {
            "connected": None,
            "reason": error or "The browser is not running.",
            "browser_running": False,
        }
    from playwright.sync_api import sync_playwright

    with sync_playwright() as pw:
        browser = pw.chromium.connect_over_cdp(f"http://127.0.0.1:{port}", timeout=15000)
        context = browser.contexts[0]
        page = next((p for p in context.pages if "doubao.com" in p.url), None)
        if page is None:
            # No Doubao tab open: a fresh tab is safe to navigate.
            page = context.new_page()
            page.goto("https://www.doubao.com/chat/", wait_until="domcontentloaded", timeout=45000)
        # A tab already on doubao.com is never navigated: the user may
        # be mid-login, or a collection may be capturing in it.
        page.wait_for_timeout(2000)
        input_locator = page.locator("textarea:visible, [contenteditable='true']:visible").first
        if login_visible(page) or not input_locator.is_visible():
            return {
                "connected": False,
                "reason": "Doubao is not logged in for this profile. Log in in the browser window, then try again.",
                "browser_running": True,
            }
        return {"connected": True, "reason": None, "browser_running": True}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--profile-dir", type=Path, required=True)
    parser.add_argument("--cdp-port", type=int, default=18800)
    parser.add_argument("--no-launch", action="store_true",
                        help="Do not start Chrome when it is not running; report browser_running false instead.")
    args = parser.parse_args(argv)
    try:
        result = check(args.profile_dir.resolve(), args.cdp_port, launch=not args.no_launch)
    except Exception as error:  # the check itself broke; still report JSON
        result = {
            "connected": None,
            "reason": f"The session check failed: {error}",
            "browser_running": False,
        }
        print(json.dumps(result, ensure_ascii=False))
        return 2
    print(json.dumps(result, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
