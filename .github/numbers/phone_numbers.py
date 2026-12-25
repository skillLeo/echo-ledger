#!/usr/bin/env python3
"""MA-15f: what a checked call costs a phone in battery, data and warmth.

    phone_numbers.py -s SERIAL -p PACKAGE ready                 may a run start now? changes nothing
    phone_numbers.py -s SERIAL -p PACKAGE begin NAME            the counters before; then the call starts, the cable goes out
    phone_numbers.py -s SERIAL -p PACKAGE end NAME              after the cable is back: the counters after, and the run
    phone_numbers.py page WITH WITHOUT                          expected, measured, what follows (Markdown)
    phone_numbers.py -s SERIAL -p PACKAGE clean                 takes the test app away and shows that it is gone

A run has no cable (it charges) and no Wi-Fi (the call must use the mobile network), so nothing talks to the phone while it
runs. Android writes its battery history by itself, and its counters go on: both are read afterwards.

Kept in runs/NAME.json: only numbers of the phone's battery and of the test app. What Android prints about other apps, networks
and subscribers is read in memory and never written. Nothing is reset on the phone, and the real app is never touched.
"""
import argparse
import datetime
import json
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
RUNS = os.environ.get('PHONE_NUMBERS_RUNS', os.path.join(HERE, 'runs'))
ADB = os.environ.get('ADB', os.path.expanduser('~/Library/Android/sdk/platform-tools/adb'))
REAL_APP = 'com.echoledger.mobile'
MINUTES = 20
EXPECTED = {'up_mb': 50.0, 'down_mb': 1.0, 'points': 1.5}  # an hour, lead2/MA-15-PLAN.md section 5
SLOT = (datetime.time(20, 0), datetime.time(21, 30))


class Stop(Exception):
    """Nothing was done, and why."""


# ---- what Android prints -------------------------------------------------------------------------------------------------

def battery(text):
    """`dumpsys battery`."""
    def number(name):
        found = re.search(rf'^\s*{name}:\s*(-?\d+)\s*$', text, re.M | re.I)
        return int(found[1]) if found else None
    level, scale = number('level'), number('scale') or 100
    if level is None:
        raise Stop('dumpsys battery says no level')
    return {
        'level': level * 100 / scale,
        'charge_mah': None if not number('charge counter') else number('charge counter') / 1000,
        'warm_c': None if number('temperature') is None else number('temperature') / 10,
        'plugged': bool(re.search(r'^\s*(AC|USB|Wireless|Dock) powered:\s*true', text, re.M)),
    }


def uid(text):
    """`dumpsys package NAME`."""
    found = re.search(r'\b(?:userId|appId|uid)=(\d{5,})', text)
    if not found:
        raise Stop('the test app is not on this phone')
    return int(found[1])


def data(text, of):
    """`dumpsys netstats --poll --full --uid`: bytes of one app since Android began to count, by kind of network. The same
    bytes stand a second time under each tag, so only the lines without a tag count."""
    out = {'mobile': {'up': 0, 'down': 0}, 'other': {'up': 0, 'down': 0}}
    part, uids = None, False
    for line in text.splitlines():
        if re.match(r'^\S.*stats:?\s*$', line, re.I):  # "Dev stats:", "Xt stats:", "UID stats:", "UID tag stats:"
            uids, part = line.lower().startswith('uid stats'), None
        elif 'ident=' in line:
            who = re.search(r'\buid=(-?\d+)', line)
            tag = re.search(r'\btag=0x([0-9a-f]+)', line)
            ours = uids and who and int(who[1]) == of and (not tag or int(tag[1], 16) == 0)
            part = ('mobile' if re.search(r'\btype=(?:0|MOBILE)\b', line) else 'other') if ours else None
        elif part:
            found = re.search(r'\brb=(\d+)\b.*\btb=(\d+)\b', line)
            if found:
                out[part]['down'] += int(found[1])
                out[part]['up'] += int(found[2])
    return out


def _ms(text):
    return sum(int(n) * {'d': 86_400_000, 'h': 3_600_000, 'm': 60_000, 's': 1_000, 'ms': 1}[u]
               for n, u in re.findall(r'(\d+)(ms|d|h|m|s)', text))


def history(text):
    """`dumpsys batterystats --history`: the battery's own numbers at each moment, nothing else of the line. The time of day
    comes from the TIME lines, so that a run is found again whatever happened before it."""
    now = {'level': None, 'charge_mah': None, 'warm_c': None, 'plugged': None, 'screen': None}
    out, begun, clock = [], False, None
    for line in text.splitlines():
        if line.startswith('Battery History'):
            begun = True
            continue
        if not begun:
            continue
        head = re.match(r'^\s*(\+?[\dhmsd]+|0)\s+\((\d+)\)\s*(.*)$', line)
        if not head:
            if out and line and not line.startswith(' '):
                break  # the next chapter
            continue
        at, rest = _ms(head[1]), head[3]
        time = re.search(r'\bTIME: (\d{4})-(\d\d)-(\d\d)-(\d\d)-(\d\d)-(\d\d)', rest)
        if time:
            clock = datetime.datetime(*map(int, time.groups())).timestamp() * 1000 - at
        level = re.match(r'^(\d{3})\b', rest)
        if level:
            now['level'] = int(level[1])
        # Words in quotation marks are names of other apps' work. They are cut out before anything is looked for.
        rest = re.sub(r'"[^"]*"?', '', rest)
        for name, key, by in (('charge', 'charge_mah', 1), ('temp', 'warm_c', 10)):
            found = re.search(rf'(?:^|\s){name}=(-?\d+)', rest)
            if found:
                now[key] = int(found[1]) / by
        for name, key in (('plugged', 'plugged'), ('screen', 'screen')):
            found = re.search(rf'(?:^|\s)([+-]){name}\b', rest)
            if found:
                now[key] = found[1] == '+'
        plug = re.search(r'(?:^|\s)plug=(\w+)', rest)
        if plug:
            now['plugged'] = plug[1] != 'none'
        out.append({'at': None if clock is None else at + clock, 'ms': at, **now})
    # Lines before the first TIME line lie on the same clock.
    if clock is not None:
        shift = next(row['at'] - row['ms'] for row in out if row['at'] is not None)
        for row in out:
            row['at'] = row['ms'] + shift if row['at'] is None else row['at']
    return out


def without_cable(rows, since):
    """The longest stretch without a cable after `since` (ms). Its first and last moment carry the battery's numbers."""
    found, out = [], False
    for row in rows:
        if row['at'] is None or row['at'] < since - 1000:
            continue
        if out:
            found[-1].append(row)  # also the moment the cable comes back: it carries the last numbers
        elif row['plugged'] is False:
            found.append([row])
        out = row['plugged'] is False
    best = max(found, key=lambda s: s[-1]['at'] - s[0]['at'], default=None)
    if not best:
        raise Stop('the history knows no time without a cable since the run began')
    return best


def stretch(rows):
    """What the battery did in one stretch."""
    minutes = (rows[-1]['at'] - rows[0]['at']) / 60_000
    charge = [r['charge_mah'] for r in rows if r['charge_mah'] is not None]
    steps = sorted({abs(a - b) for a, b in zip(charge, charge[1:]) if a != b})
    lit = sum(b['at'] - a['at'] for a, b in zip(rows, rows[1:]) if a['screen']) / 60_000
    warm = [r['warm_c'] for r in rows if r['warm_c'] is not None]
    return {
        'minutes': round(minutes, 2),
        'points': rows[0]['level'] - rows[-1]['level'],
        'mah': None if len(charge) < 2 else round(charge[0] - charge[-1], 1),
        # The counter jumps by this much, so a run is known no better than this.
        'mah_step': steps[len(steps) // 2] if steps else None,
        'screen_minutes': round(lit, 1),
        'warm_from': warm[0] if warm else None,
        'warm_most': max(warm) if warm else None,
    }


def capacity(text):
    """`dumpsys batterystats --charged`: what a full battery holds, in mAh."""
    found = re.search(r'Capacity:\s*([\d.]+)', text) or re.search(r'Estimated battery capacity:\s*([\d.]+)', text)
    return float(found[1]) if found else None


def used_by(text, of):
    """The same page: what Android itself reckons for the app, in mAh, and its processor time in seconds."""
    name = f'u0a{of - 10_000}' if of >= 10_000 else str(of)
    power = re.search(rf'^\s*UID {name}:\s*([\d.]+)', text, re.M | re.I)
    chapter = re.search(rf'^  {name}:\n(.*?)(?=^  \S|\Z)', text, re.M | re.S)
    cpu = re.search(r'Total cpu time: u=(.*?) s=(.*?)\s*$', chapter[1], re.M) if chapter else None
    return {'mah': float(power[1]) if power else None,
            'cpu_s': round((_ms(cpu[1].replace(' ', '')) + _ms(cpu[2].replace(' ', ''))) / 1000, 1) if cpu else None}


# ---- the phone -----------------------------------------------------------------------------------------------------------

class Phone:
    def __init__(self, serial, package, owner_said=False):
        if not serial:
            raise Stop('name the phone with -s: there may be more than one')
        if not package or package == REAL_APP or not package.startswith(REAL_APP + '.'):
            raise Stop(f'only a test app ({REAL_APP}.debug and the like), never the real one')
        now = datetime.datetime.now().time()
        if not serial.startswith('emulator-') and not owner_said and not SLOT[0] <= now <= SLOT[1]:
            raise Stop("a real phone only from 20:00 to 21:30, or with --owner-said-now when its owner said so")
        self.serial, self.package = serial, package

    def adb(self, *words):
        done = subprocess.run([ADB, '-s', self.serial, *words], capture_output=True, text=True, errors='replace')
        if done.returncode:
            raise Stop(f'adb {words[0]}: {(done.stderr or done.stdout).strip()[:200]}')
        return done.stdout

    def shell(self, words):
        return self.adb('shell', words)

    def on(self):
        """True when the test app is on the phone."""
        return f'package:{self.package}' in self.shell(f'pm list packages {self.package}').split()

    def counters(self):
        of = uid(self.shell(f'dumpsys package {self.package}'))
        stats = self.shell('dumpsys batterystats --charged')
        return {
            'at': int(self.shell('date +%s%3N')),
            'battery': battery(self.shell('dumpsys battery')),
            'data': data(self.shell('dumpsys netstats --poll --full --uid'), of),
            'app': used_by(stats, of),
            'full_mah': capacity(stats),
        }

    def about(self):
        def prop(name):
            return self.shell(f'getprop {name}').strip()
        build = re.search(r'versionName=(\S+)', self.shell(f'dumpsys package {self.package}'))
        return {'phone': f"{prop('ro.product.manufacturer')} {prop('ro.product.model')}",
                'android': prop('ro.build.version.release'), 'build': build[1] if build else None}


def not_ready(phone):
    """Everything that would spoil a run."""
    out = []
    if not phone.on():
        return ['the test app is not on this phone']
    now = battery(phone.shell('dumpsys battery'))
    if not 40 <= now['level'] <= 80:
        out.append(f"the battery is at {now['level']:.0f}%: a run needs 40 to 80%")
    if phone.shell('settings get global wifi_on').strip() not in ('0', 'null'):
        out.append('Wi-Fi is on: the call must use the mobile network')
    if phone.shell('settings get global mobile_data').strip() == '0':
        out.append('mobile data is off')
    if phone.shell('settings get global low_power').strip() == '1':
        out.append('the battery saver is on')
    return out


def _file(name):
    if not re.fullmatch(r'[a-z0-9][a-z0-9-]{0,40}', name):
        raise Stop('a name is small letters, digits and hyphens')
    return os.path.join(RUNS, name + '.json')


def _write(path, what):
    os.makedirs(RUNS, exist_ok=True)
    with open(path, 'w') as f:
        json.dump(what, f, indent=1)


def begin(phone, name, anyway=False):
    path = _file(name)
    if os.path.exists(path):
        raise Stop(f'{path} is there already: another name, no run is written over')
    wrong = not_ready(phone)
    if wrong and not anyway:
        raise Stop('\n'.join(wrong))
    _write(path, {'name': name, 'about': phone.about(), 'spoiled_before': wrong, 'before': phone.counters()})
    return f'Counted. Now: start the call, screen off, take the cable out. Cable in again after {MINUTES} minutes, then: end {name}'


def end(phone, name):
    path = _file(name)
    if not os.path.exists(path):
        raise Stop(f'no run {name} was begun')
    with open(path) as f:
        run = json.load(f)
    if 'after' in run:
        raise Stop(f'{name} has ended already')
    after = phone.counters()
    rows = history(phone.shell('dumpsys batterystats --history'))
    run['after'] = after
    run['battery'] = stretch(without_cable(rows, run['before']['at']))
    run['spent'] = spent(run)
    run['doubts'] = doubts(run)
    _write(path, run)
    return '\n'.join([f"{name}: {json.dumps(run['spent'])}", f"battery: {json.dumps(run['battery'])}"]
                     + [f'DOUBT: {d}' for d in run['doubts']])


def spent(run):
    before, after = run['before'], run['after']

    def less(a, b):
        return None if a is None or b is None else round(b - a, 1)
    if after['at'] <= before['at'] or any(after['data'][n][w] < before['data'][n][w] for n in ('mobile', 'other') for w in ('up', 'down')):
        raise Stop('a counter went back: the phone was started again or the app was installed again. The run is worth nothing')
    app = less(before['app']['mah'], after['app']['mah'])
    return {
        'mobile_up': after['data']['mobile']['up'] - before['data']['mobile']['up'],
        'mobile_down': after['data']['mobile']['down'] - before['data']['mobile']['down'],
        'other': sum(after['data']['other'][w] - before['data']['other'][w] for w in ('up', 'down')),
        # Android begins its own reckoning anew after a full charge.
        'app_mah': app if app is None or app >= 0 else None,
        'cpu_s': less(before['app']['cpu_s'], after['app']['cpu_s']),
    }


def doubts(run):
    out, b = list(run.get('spoiled_before', [])), run['battery']
    if abs(b['minutes'] - MINUTES) > 2:
        out.append(f"{b['minutes']:.1f} minutes without a cable, not {MINUTES}")
    if b['screen_minutes'] > 1:
        out.append(f"the screen was on for {b['screen_minutes']} minutes")
    if run['spent']['other'] > 100_000:
        out.append(f"{run['spent']['other'] / 1e6:.1f} MB went over another network")
    if not run['spent']['mobile_up']:
        out.append('the app sent nothing over the mobile network')
    if b['mah'] is None:
        out.append('this phone does not count its charge: only whole points are known')
    return out


# ---- the page ------------------------------------------------------------------------------------------------------------

def an_hour(run):
    """The run reckoned for an hour. Points come from the charge when the phone counts it: whole points are too rough."""
    by = 60 / run['battery']['minutes']
    full, mah, step = run['before']['full_mah'], run['battery']['mah'], run['battery']['mah_step']
    fine = bool(full and mah is not None and step)
    return {
        'up_mb': run['spent']['mobile_up'] / 1e6 * by,
        'down_mb': run['spent']['mobile_down'] / 1e6 * by,
        'points': (mah / full * 100 if fine else run['battery']['points']) * by,
        # Each end of a run is known to one step.
        'unsure': (step / full * 100 if fine else 1) * by,
        'fine': fine,
    }


def page(with_, without):
    a, b = an_hour(with_), an_hour(without)
    more = {k: a[k] - b[k] for k in ('up_mb', 'down_mb', 'points')}
    unsure = a['unsure'] + b['unsure']

    def verdict(k, slack=0.0):
        if more[k] - slack > 2 * EXPECTED[k]:
            return 'MORE THAN TWICE: say what costs it'
        if more[k] - slack > EXPECTED[k]:
            return 'more than expected'
        return 'as expected' if more[k] + slack <= EXPECTED[k] else 'NOT KNOWN: the two runs lie too close for this phone\'s counter'
    w = with_['about']
    lines = [
        '# What a checked call costs the phone (MA-15f)', '',
        f"{w['phone']}, Android {w['android']}, mobile network, build {w['build']}, "
        f"{datetime.datetime.fromtimestamp(with_['before']['at'] / 1000):%Y-%m-%d}. Two runs of the same recorded call, screen off, "
        f"{with_['battery']['minutes']:.0f} minutes with checks and {without['battery']['minutes']:.0f} without; all numbers are for an hour.", '',
        '| For an hour | Expected of the checks | With | Without | The checks cost | So |', '|---|---|---|---|---|---|',
        f"| Data up, MB | {EXPECTED['up_mb']:.0f} | {a['up_mb']:.1f} | {b['up_mb']:.1f} | {more['up_mb']:.1f} | {verdict('up_mb')} |",
        f"| Data down, MB | under {EXPECTED['down_mb']:.0f} | {a['down_mb']:.1f} | {b['down_mb']:.1f} | {more['down_mb']:.1f} | {verdict('down_mb')} |",
        f"| Battery, points | at most {EXPECTED['points']} | {a['points']:.1f} | {b['points']:.1f} | {more['points']:.1f} ± {unsure:.1f} | {verdict('points', unsure)} |",
        '', f"Warmest: {with_['battery']['warm_most']} °C with checks, {without['battery']['warm_most']} °C without. "
        f"The app's processor time: {with_['spent']['cpu_s']} s and {without['spent']['cpu_s']} s in the runs."]
    if not (a['fine'] and b['fine']):
        lines += ['', 'The battery is known in whole points only: ask for one evening with an hour each before anything is said about it.']
    for run in (with_, without):
        lines += [f"- DOUBT, {run['name']}: {d}" for d in run['doubts']]
    if with_['about'] != without['about']:
        lines.append('- DOUBT: the two runs are not from the same phone and build')
    return '\n'.join(lines)


def clean(phone):
    if phone.on():
        phone.adb('uninstall', phone.package)
    if phone.on():
        raise Stop('the test app is still there')
    return f'{phone.package} is gone. The real app was not touched.'


def main(argv):
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument('-s', dest='serial')
    p.add_argument('-p', dest='package')
    p.add_argument('--owner-said-now', action='store_true')
    p.add_argument('--anyway', action='store_true', help='a try on a virtual phone: begin although something would spoil a run')
    p.add_argument('what', choices=('ready', 'begin', 'end', 'page', 'clean'))
    p.add_argument('names', nargs='*')
    a = p.parse_args(argv)
    try:
        if a.what == 'page':
            runs = []
            for name in a.names:
                with open(_file(name)) as f:
                    runs.append(json.load(f))
            if len(runs) != 2 or any('spent' not in r for r in runs):
                raise Stop('page needs two ended runs: with checks, without checks')
            print(page(*runs))
            return 0
        phone = Phone(a.serial, a.package, a.owner_said_now)
        if a.anyway and not phone.serial.startswith('emulator-'):
            raise Stop('--anyway is for a virtual phone only')
        if a.what in ('begin', 'end') and len(a.names) != 1:
            raise Stop(f'{a.what} needs the name of one run')
        if a.what == 'ready':
            wrong = not_ready(phone)
            print('\n'.join(wrong) or 'ready')
            return 1 if wrong else 0
        print({'begin': lambda: begin(phone, a.names[0], a.anyway), 'end': lambda: end(phone, a.names[0]),
               'clean': lambda: clean(phone)}[a.what]())
        return 0
    except Stop as why:
        print(f'STOPPED: {why}', file=sys.stderr)
        return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
