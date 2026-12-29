#!/usr/bin/env python3
"""The phone's update trial, for android-update-trial.yml: the public version and the new one on a virtual phone, used
through their own screens as a person does, against a real EchoLedger server on the runner with an invented customer.

  1. The old app: signed in, a voice note (A) recorded and uploaded.
  2. Without internet: a voice note (B), which waits on the phone.
  3. The new app over the old one in the middle of a voice note (E): B's file stays as it is, and E's sound is kept.
  4. The first start of the new app, still without internet: signed in as before, E saved, B untouched.
  5. Internet again: the new app sends B and E, with their right lengths, and its Library shows all three.
  6. The new app records a voice note (C) of --minutes: on the server, the right length, and in the Library.
  7. The app is ended in the middle of a voice note (D): it is kept, and shows after the next start.
  8. The new app over itself, as the next update will be: still signed in.
  9. As on the phone of another customer: the old app installed anew and signed in shows all five recordings. The new
     version is put on the server's downloads page, the app offers it (Settings, About, Check for updates), and Update
     and Android's own question install it. Still signed in, and all five recordings are there.

--old and --new must already be signed with one key (the workflow signs both with a key it throws away; the release key
never leaves its keeper). What the server has is read from its database. Only on a GitHub runner's emulator: it clears the app.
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
for name in ("old", "new", "email", "password", "server", "db", "offer", "out"):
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
    return find(screen, "Library") and find(screen, "Projects", "People", "Activity", "Home") and not find(screen, "Got it") and not any(n["field"] for n in screen)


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


def seconds(recording):
    return (recording["ms"] or 0) / 1000


def settled(files):
    """The saved recordings among these files: path and checksum."""
    return {path: checksum for path, checksum in files.items() if path.endswith(".elr")}


def shows(count):
    """The Library's own count: the words "voice notes" stand on an empty one too."""
    return until(90, lambda: find(nodes(), f"All · {count}"))


def updated_by_offer(new):
    """Settings, About, as a person does it: Check for updates, Update, and Android's own question. What the app said."""
    said = []

    shell(f"appops set {PACKAGE} REQUEST_INSTALL_PACKAGES allow")
    shell(f"am start -W -a android.intent.action.VIEW -n {PACKAGE}/.MainActivity --es open settings:about")
    time.sleep(4)
    # The app also looks by itself now and then: its offer may stand there already, or take the button's place at any moment.
    offered, pressed, end = None, False, time.time() + 90
    while not offered and time.time() < end:
        screen = nodes()
        offered = next((n["text"] for n in screen if "is ready to install" in n["text"]), None)
        button = None if offered or pressed else find(screen, "Check for updates")
        if button:
            tap(button)
            pressed = True
        elif not offered:
            time.sleep(1)
    look("offer")
    if not offered:
        raise RuntimeError(f"The app does not offer {new}: {[n['text'] for n in nodes() if n['text']][:12]}")
    said.append(offered)
    press("Update")
    end = time.time() + 300
    asked = False
    while time.time() < end and version() != new:
        screen = nodes()
        words = [n["text"] for n in screen if n["text"]]
        android = [n for n in screen if "packageinstaller" in n["pkg"]]
        button = find(android, "Update", "Install")
        if button:
            look("android-asks")
            tap(button)
            asked = True
        else:
            line = next((w for w in words if w.startswith(("Downloading the update", "Installing the update", "Android ", "The update", "The download", "Allow EchoLedger to install"))), None)
            if line and line.split("…")[0] not in {s.split("…")[0] for s in said}:
                said.append(line)
        time.sleep(1)
    said.append("Android asked the person" if asked else "Android did not ask")
    look("after-the-offer")
    return said


try:
    # 1. The old version, signed in, one recording uploaded.
    say(adb("install", "-g", args.old, timeout=300).splitlines()[-1])
    old = version()
    launch()
    if not check(settle(True, "old"), f"{old} is installed and signed in", f"{old} did not reach its first page after the sign-in."):
        raise RuntimeError("Without a sign-in there is nothing to try.")
    a = voice_note("A", 20)
    check(until(180, lambda: len(ready()) == 1), f"voice note A of {old} is on the server", f"Voice note A did not reach the server: {server()}")
    first = [r["id"] for r in ready()]

    # 2. A recording that waits.
    internet(False)
    before = kept_files()
    b = voice_note("B", 20)
    time.sleep(10)
    # Only what B added: a copy of A may still be on the phone and proves nothing.
    waiting = {path: checksum for path, checksum in settled(kept_files()).items() if path not in before}
    check(len(ready()) == 1 and len(waiting) == 1, "without internet voice note B waits on the phone", f"Voice note B does not wait: {server()}, files {len(waiting)}")

    # 3. The new version over the old one, in the middle of a recording. Without -g: a permission the new version adds is
    # asked for as on a customer's phone.
    e = voice_note("E", 45, stop=False)
    running = {path for path in kept_files() if path.endswith(".ogg") and "recording-now" in path}
    begun = time.time()
    said = adb("install", "-r", args.new, timeout=300)
    pause = time.time() - begun
    new = version()
    after = kept_files()
    check("Success" in said and new != old, f"{new} installs over {old} in the middle of a recording ({pause:.0f} s)", f"The new app over the old one: {said[-300:]}")
    kept = {path for path in after if path in running or (path.endswith(".elr") and path not in before and path not in waiting)}
    check(running and kept, "the running voice note E is still on the phone after the install", f"Voice note E: running before {sorted(running)}, after {sorted(after)}")
    check(waiting.items() <= after.items(), "the waiting voice note B has the same checksum after the install", "The install changed the file of voice note B.")

    # 4. The first start, still without internet.
    launch()
    check(settle(False, "updated"), f"{new} starts signed in as before", f"{new} did not reach its first page after the update without a new sign-in.")

    def rescued():
        return {path for path in settled(kept_files()) if path not in before and path not in waiting}

    check(until(90, rescued), f"{new} saves voice note E, which ran during the update", f"Voice note E was not saved: {sorted(kept_files())}")
    check(waiting.items() <= kept_files().items(), "voice note B is untouched by the first start", "The first start changed or lost the file of voice note B.")
    look("updated-without-internet")

    # 5. Internet again: both go to the server, each with its whole length.
    internet(True)
    check(until(300, lambda: len(ready()) == 3), f"with internet {new} sends both", f"B and E did not reach the server: {server()}")
    rest = sorted((r for r in ready() if r["id"] not in first), key=seconds)
    lengths = [round(seconds(r), 1) for r in rest]
    check(len(rest) == 2 and abs(seconds(rest[0]) - b) < 6, f"voice note B has its whole length on the server ({b:.0f} s, {lengths[:1]})", f"Voice note B of {b:.0f} s: {lengths}")
    check(len(rest) == 2 and e - 6 < seconds(rest[1]) < e + pause + 6, f"voice note E has its length up to the update ({e:.0f} s, {lengths[1:]})", f"Voice note E of {e:.0f} s: {lengths}")
    library("updated-library")
    check(shows(3), f"the Library of {new} shows all three recordings", f"The Library of {new} does not show 3 recordings.")

    # 6. The new version records.
    have = {r["id"] for r in ready()}
    took = voice_note("C", args.minutes * 60)
    until(300, lambda: len(ready()) == 4)
    got = next((r for r in ready() if r["id"] not in have), None)
    check(got and abs(seconds(got) - took) < 6, f"{new} recorded {took:.0f} s and the server has it ({(got or {}).get('ms', 0) or 0} ms)", f"Voice note C ({took:.0f} s): {got or server()}")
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
    fifth = until(180, lambda: len(ready()) >= 5)
    saved = [path for path in kept_files() if path.endswith(".elr") and path not in before]
    check(kept and (fifth or saved), f"a recording is kept when the app is ended in the middle of it ({'sent to the server' if fifth else 'on the phone'})", "The recording was lost when the app was ended in the middle of it.")

    # 8. The next update, over this one.
    said = adb("install", "-r", args.new, timeout=300)
    launch()
    check("Success" in said and settle(False, "again"), "a later version signed with the same key installs over this one and stays signed in", f"The new app over itself: {said[-200:]}")

    # 9. Another customer's phone: the old version, and the update by the app's own offer. Only when nothing is left on
    # this phone: what is not uploaded goes with the app.
    if not check(until(120, lambda: len(ready()) == 5), "all five recordings are on the server before the app is removed", f"Not all five are on the server: {server()}"):
        raise RuntimeError("The app is not removed while a recording is only on the phone.")
    say(adb("uninstall", PACKAGE))
    say(adb("install", "-g", args.old, timeout=300).splitlines()[-1])
    launch()
    check(settle(True, "old-again"), f"{old} is installed again and signed in", f"{old} did not reach its first page after the second sign-in.")
    library("old-library")
    check(shows(5), f"the Library of {old} shows all five recordings, also those of {new}", f"The Library of {old} does not show 5 recordings.")
    offer = subprocess.run(["bash", args.offer], capture_output=True, text=True, timeout=120)
    if offer.returncode != 0:
        raise RuntimeError(f"The runner's server did not take the new version. A fault of the trial's machine: {(offer.stdout + offer.stderr)[-300:]}")
    said = updated_by_offer(new)
    check(version() == new, f"{old} updates itself to {new} by its own offer: {'; '.join(said)}", f"The app's own offer did not install {new}, the phone has {version()}: {'; '.join(said)}")
    launch()
    check(settle(False, "by-offer"), f"{new} from the app's own offer starts signed in as before", f"{new} did not reach its first page after the app's own update.")
    library("by-offer-library")
    check(shows(5), f"the Library of {new} shows all five recordings after the app's own update", f"The Library of {new} does not show 5 recordings after the app's own update.")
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
