#!/usr/bin/env python3
"""The phone's update trial, for android-update-trial.yml: the public version and the new one on a virtual phone, used
through their own screens as a person does, against a real EchoLedger server on the runner with an invented customer.

  1. The old app: signed in, a voice note (A) recorded and uploaded.
  2. Without internet: a voice note (B), which waits on the phone.
  3. The new app over the old one: Android must refuse it (another signature), and the old app, its sign-in and B stay.
  4. Internet again: the old app sends B. Only now is it safe to uninstall.
  5. The old app is uninstalled, the new one installed and signed in: A and B are in its Library.
  6. The new app records a voice note (C) of --minutes: on the server, the right length, and in the Library.
  7. The app is ended in the middle of a voice note (D): it is kept, and shows after the next start.
  8. The new app over itself, as the next update will be: still signed in.

--new must already be signed (the workflow signs CI's unsigned file with a key it throws away; the release key never
leaves its keeper). What the server has is read from its database. Only on a GitHub runner's emulator: it clears the app.
Pictures and the screens' texts go to --out: invented people only. Plain Python, no packages.
"""
import argparse
import json
import os
import re
import sqlite3
import subprocess
import sys
import time
import xml.etree.ElementTree as ET

PACKAGE = "com.echoledger.mobile"
args = argparse.ArgumentParser()
for name in ("old", "new", "email", "password", "server", "db", "out"):
    args.add_argument(f"--{name}", required=True)
args.add_argument("--minutes", type=float, default=2)
args = args.parse_args()
if os.environ.get("GITHUB_ACTIONS") != "true":
    sys.exit("update-trial.py runs on a GitHub runner's emulator only: it uninstalls the app and its data.")
os.makedirs(args.out, exist_ok=True)

passed, failures, notes = [], [], []
shots = 0


def say(text):
    print(f"[{time.strftime('%H:%M:%S')}] {text}", flush=True)


def check(good, yes, no):
    (passed if good else failures).append(yes if good else no)
    say(f"ok: {yes}" if good else f"FAILED: {no}")
    if not good:
        print(f"::error title=Phone update trial::{no}", flush=True)
        look("failed")
    return bool(good)


def adb(*command, timeout=120):
    done = subprocess.run(["adb", *command], capture_output=True, text=True, timeout=timeout)
    return (done.stdout + done.stderr).strip()


def shell(command, timeout=120):
    return adb("shell", command, timeout=timeout)


def until(seconds, ready, every=2):
    end = time.time() + seconds
    while time.time() < end:
        got = ready()
        if got:
            return got
        time.sleep(every)
    return None


# ---- The screen ----------------------------------------------------------------------------------------------------
def nodes():
    """Every node on the screen: its words, whether it is a text field, its middle."""
    for _ in range(4):
        shell("uiautomator dump /sdcard/screen.xml")
        text = shell("cat /sdcard/screen.xml")
        start = text.find("<hierarchy")
        if start >= 0:
            try:
                root = ET.fromstring(text[start:text.rindex(">") + 1])
                break
            except ET.ParseError:
                pass
        time.sleep(1)
    else:
        return []
    found = []
    for node in root.iter("node"):
        x1, y1, x2, y2 = map(int, re.findall(r"-?\d+", node.get("bounds")))
        found.append({"text": node.get("text") or "", "desc": node.get("content-desc") or "", "pkg": node.get("package") or "", "field": node.get("class", "").endswith("EditText"),
                      "x": (x1 + x2) // 2, "y": (y1 + y2) // 2, "tall": y2 - y1})
    return found


def look(name):
    """A picture and the words of the screen, kept for the report."""
    global shots
    shots += 1
    base = os.path.join(args.out, f"{shots:02d}-{name}")
    with open(f"{base}.png", "wb") as file:
        file.write(subprocess.run(["adb", "exec-out", "screencap", "-p"], capture_output=True, timeout=60).stdout)
    with open(f"{base}.txt", "w", encoding="utf-8") as file:
        file.write("\n".join(" | ".join(filter(None, (("[field]" if n["field"] else ""), n["text"], n["desc"]))) for n in nodes() if n["text"] or n["desc"] or n["field"]))


def find(screen, *words):
    """The first node with exactly one of these words, in the words' order."""
    for word in words:
        for node in screen:
            if word in (node["text"], node["desc"]):
                return node
    return None


def tap(node):
    shell(f"input tap {node['x']} {node['y']}")
    time.sleep(1.5)


def press(*words, seconds=30):
    node = until(seconds, lambda: find(nodes(), *words))
    if not node:
        look("not-found")
        raise RuntimeError(f"No {' or '.join(words)} on the screen.")
    tap(node)


def fill(screen, label, text):
    """The text field at this label (its words are in or just above the field) is emptied and gets `text`; the keyboard goes."""
    near = find(screen, *label)
    tap(min((n for n in screen if n["field"]), key=lambda n: abs(n["y"] - near["y"]) if near else n["y"]))
    shell("input keyevent KEYCODE_MOVE_END")
    shell("input keyevent " + " ".join(["KEYCODE_DEL"] * 60))
    shell(f"input text '{text}'")
    time.sleep(1)
    shell("input keyevent KEYCODE_BACK") if "mInputShown=true" in shell("dumpsys input_method") else None
    time.sleep(1)


def launch():
    shell(f"am start -W -a android.intent.action.MAIN -c android.intent.category.LAUNCHER -n {PACKAGE}/.MainActivity")
    time.sleep(6)


# The app's own buttons that go on, the wizard's first. Never its "Allow": that opens a page of Android's settings.
ONWARD = ("Got it", "Get started", "Skip the test", "Start using EchoLedger", "Continue", "Not now")


def home(screen):
    """The app's own frame: its tabs. (The first page has a "Get started" of its own, a heading.)"""
    return find(screen, "Library") and find(screen, "Projects", "Activity", "Home") and not find(screen, "Got it") and not any(n["field"] for n in screen)


def not_ours(screen):
    """A screen of Android's or another app's is left as a person does; True when there was one."""
    packages = {n["pkg"] for n in screen}
    if not screen or PACKAGE in packages:
        return False
    if any("permissioncontroller" in p for p in packages) and find(screen, "While using the app", "Allow"):
        tap(find(screen, "While using the app", "Allow"))
    elif find(screen, "Wait"):
        tap(find(screen, "Wait"))
    elif any("launcher" in p for p in packages):
        launch()
    else:
        say(f"Back from {', '.join(sorted(packages))}")
        shell("input keyevent KEYCODE_BACK")
        time.sleep(2)
    return True


def no_sheet():
    """A sheet may slide over any page: What's new after the sign-in, the question about the Record tile after the first
    recording. Each is closed as a person does it, with its own "no" first."""
    for _ in range(4):
        screen = nodes()
        button = find(screen, "Got it", "Not now") or (find(screen, "Close sheet") and find(screen, "Close"))
        if not button:
            return
        tap(button)
        time.sleep(2)


def settle(sign_in, name):
    """From the first screen to the app's own frame: the steps a person takes, each pressed once it shows."""
    consented = emailed = passworded = False
    seen = None
    for step in range(60):
        screen = nodes()
        words = {n["text"] for n in screen} | {n["desc"] for n in screen}
        if words != seen:
            seen = words
            look(f"{name}-{step}")
        if not_ours(screen):
            continue
        if home(screen):
            return True
        field = any(n["field"] for n in screen)
        if field and "Password" in words and "Sign in" in words and sign_in and not passworded:
            fill(screen, ("Password",), args.password)
            look(f"{name}-password")
            tap(find(nodes(), "Sign in"))
            passworded = True
        elif field and "Email" in words and sign_in and not emailed:
            if find(screen, "Server address"):
                notes.append(f"{name}: the app has no server of its own and asks for a server address.")
                fill(screen, ("Server address",), args.server)
                screen = nodes()
            fill(screen, ("Email",), args.email)
            look(f"{name}-email")
            tap(find(nodes(), "Continue"))
            emailed = True
        elif field:
            time.sleep(3)
            if step % 10 == 9:
                look(f"{name}-waits")
                emailed = passworded = False
        elif not consented and find(screen, "I understand and will get consent where required"):
            tap(find(screen, "I understand and will get consent where required"))
            consented = True
        else:
            onward = find(screen, *ONWARD)
            if onward:
                tap(onward)
            else:
                time.sleep(3)
    look(f"{name}-stuck")
    return False


# ---- The recordings ------------------------------------------------------------------------------------------------
def server():
    """The customer's recordings on the server: length and state, the oldest first."""
    with sqlite3.connect(f"file:{args.db}?mode=ro", uri=True, timeout=20) as db:
        return [dict(zip(("id", "ms", "status", "size"), row)) for row in db.execute(
            "select r.id, r.duration_ms, r.upload_status, r.stored_size_bytes from recordings r join capture_sessions c on c.id = r.capture_session_id "
            "join users u on u.id = c.user_id where u.email = ? order by r.created_at, r.id", (args.email,))]


def ready():
    return [r for r in server() if r["status"] == "ready"]


def kept_files():
    """The recordings on the phone with their checksums: saved ones (.elr) and the sound of one still running (.ogg)."""
    home_of = f"/data/data/{PACKAGE}"
    found = shell(f"find {home_of}/no_backup/recordings {home_of}/no_backup/recording-now {home_of}/cache -type f "
                  "\\( -name '*.elr' -o -name '*.ogg' \\) -exec sha256sum {} + 2>/dev/null")
    files = {}
    for line in found.splitlines():
        if re.match(r"^[0-9a-f]{64} ", line):
            checksum, path = line.split(None, 1)
            files[path.strip()] = checksum
    return files


def voice_note(name, seconds, stop=True):
    shell(f"am start -W -a android.intent.action.VIEW -n {PACKAGE}/.MainActivity --es open voice_note")
    time.sleep(4)
    no_sheet()
    screen = nodes()
    # The page's own round button, not the frame's Record in the bar below: the one higher on the screen.
    buttons = sorted((n for n in screen if "Record" in (n["text"], n["desc"])), key=lambda n: n["y"])
    if not buttons:
        look(f"{name}-no-record")
        raise RuntimeError(f"Voice note {name}: no Record button.")
    tap(buttons[0])
    started = until(20, lambda: find(nodes(), "Stop", "Stop recording"))
    if not started:
        look(f"{name}-not-started")
        raise RuntimeError(f"Voice note {name} did not start.")
    begun = time.time()
    time.sleep(max(1, seconds / 2))
    look(f"{name}-recording")
    # Who listens to the machine's microphone while the phone records. Without the emulator the phone hears nothing, the
    # app keeps nothing, as it should, and all that follows would look like a fault of the app.
    listeners = subprocess.run(["pactl", "list", "source-outputs"], capture_output=True, text=True, timeout=30).stdout
    with open(os.path.join(args.out, f"microphone-{name}.txt"), "w", encoding="utf-8") as file:
        file.write(listeners)
    if not any("Remapped Stream" not in one for one in listeners.split("Source Output #")[1:]):
        raise RuntimeError(f"Voice note {name}: the virtual phone does not listen to the microphone. A fault of the trial's machine, not of the app.")
    time.sleep(max(0, seconds - (time.time() - begun)))
    if stop:
        press("Stop", "Stop recording")
        took = time.time() - begun
        time.sleep(5)
        look(f"{name}-stopped")
        if find(nodes(), "No sound was captured, so the recording was not kept."):
            raise RuntimeError(f"Voice note {name}: the virtual phone heard nothing, so the app kept nothing. A fault of the trial's machine.")
        return took
    return time.time() - begun


def internet(on):
    shell(f"cmd connectivity airplane-mode {'disable' if on else 'enable'}")
    time.sleep(8)


def version():
    match = re.search(r"versionName=(\S+)", shell(f"dumpsys package {PACKAGE}"))
    return match.group(1) if match else None


def library(name):
    shell(f"am start -W -a android.intent.action.MAIN -c android.intent.category.LAUNCHER -n {PACKAGE}/.MainActivity")
    time.sleep(3)
    no_sheet()
    for _ in range(3):
        # A page over the tabs (the voice note's) is left first.
        if find(nodes(), "Library"):
            break
        shell("input keyevent KEYCODE_BACK")
        time.sleep(2)
        not_ours(nodes())
    press("Library")
    time.sleep(6)
    look(name)
    return nodes()


try:
    # 1. The old version, signed in, one recording uploaded.
    say(adb("install", "-g", args.old, timeout=300).splitlines()[-1])
    old = version()
    launch()
    if not check(settle(True, "old"), f"{old} is installed and signed in", f"{old} did not reach its first page after the sign-in."):
        raise RuntimeError("Without a sign-in there is nothing to try.")
    voice_note("A", 20)
    check(until(180, lambda: len(ready()) == 1), f"voice note A of {old} is on the server", f"Voice note A did not reach the server: {server()}")

    # 2. A recording that waits.
    internet(False)
    before = kept_files()
    voice_note("B", 20)
    time.sleep(10)
    # Only what B added: a copy of A may still be on the phone and proves nothing.
    waiting = {path: checksum for path, checksum in kept_files().items() if path not in before}
    check(len(ready()) == 1 and waiting, f"without internet voice note B waits on the phone ({len(waiting)} file(s))", f"Voice note B does not wait: {server()}, files {len(waiting)}")

    # 3. The new version over the old one is refused, and nothing is lost by the try.
    said = adb("install", "-r", "-g", args.new, timeout=300)
    refused = "INSTALL_FAILED_UPDATE_INCOMPATIBLE" in said
    check(refused, "Android refuses the new app over the old one (another signature)", f"The new app over the old one: {said[-300:]}")
    check(version() == old and waiting and waiting.items() <= kept_files().items(), f"after the try {old} and its waiting recording are untouched", "The try to install changed the old app or its files.")

    # 4. Internet again: the old app sends what waited.
    launch()
    internet(True)
    check(until(300, lambda: len(ready()) == 2), f"with internet {old} sends voice note B: now nothing is only on the phone", f"Voice note B did not reach the server: {server()}")
    library("old-library")

    # 5. Uninstalled, the new one installed, signed in.
    say(adb("uninstall", PACKAGE))
    say(adb("install", "-g", args.new, timeout=300).splitlines()[-1])
    new = version()
    launch()
    check(settle(True, "new"), f"{new} is installed after the old app was removed, and signed in", f"{new} did not reach its first page after the sign-in.")
    # The Library's own count: the words "voice notes" stand on an empty one too.
    library("new-library")
    check(until(60, lambda: find(nodes(), "All · 2")), f"the Library of {new} shows both recordings made with {old}", f"The Library of {new} does not show 2 recordings.")

    # 6. The new version records.
    took = voice_note("C", args.minutes * 60)
    got = until(300, lambda: len(ready()) == 3 and ready()[-1])
    check(got and abs((got["ms"] or 0) / 1000 - took) < 6, f"{new} recorded {took:.0f} s and the server has it ({(got or {}).get('ms', 0) or 0} ms)", f"Voice note C ({took:.0f} s): {got or server()}")
    library("new-library-with-C")

    # 7. Ended in the middle of a recording.
    before = kept_files()
    voice_note("D", 25, stop=False)
    shell(f"kill -9 $(pidof {PACKAGE})")
    time.sleep(5)
    kept = set(kept_files()) - set(before)
    launch()
    time.sleep(10)
    look("after-a-crash")
    fourth = until(180, lambda: len(server()) >= 4)
    saved = [path for path in kept_files() if path.endswith(".elr") and path not in before]
    check(kept and (fourth or saved), f"a recording is kept when the app is ended in the middle of it ({'sent to the server' if fourth else 'on the phone'})", "The recording was lost when the app was ended in the middle of it.")

    # 8. The next update, over this one.
    said = adb("install", "-r", "-g", args.new, timeout=300)
    launch()
    check("Success" in said and settle(False, "again"), "a later version signed with the same key installs over this one and stays signed in", f"The new app over itself: {said[-200:]}")
except Exception as error:  # noqa: BLE001 (whatever stopped the trial is the finding)
    check(False, "", f"{type(error).__name__}: {error}")
finally:
    log = adb("logcat", "-d", "-b", "crash", timeout=60)
    for line in [l for l in log.splitlines() if "FATAL EXCEPTION" in l or f"Process: {PACKAGE}" in l][:6]:
        notes.append(f"Crash log: {line[-160:]}")
    with open(os.path.join(args.out, "crash.txt"), "w", encoding="utf-8") as file:
        file.write(log)

good = not failures
summary = "\n".join([f"## Update trial, phone: {'passed' if good else 'FAILED'}", "", *[f"- ok: {p}" for p in passed], *[f"- FAILED: {f}" for f in failures], *[f"- Note: {n}" for n in notes], ""])
with open(os.path.join(args.out, "summary.md"), "w", encoding="utf-8") as file:
    file.write(summary)
with open(os.path.join(args.out, "summary.json"), "w", encoding="utf-8") as file:
    json.dump({"passed": passed, "failures": failures, "notes": notes}, file, indent=2)
if os.environ.get("GITHUB_STEP_SUMMARY"):
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as file:
        file.write(summary)
print(summary)
sys.exit(0 if good else 1)
