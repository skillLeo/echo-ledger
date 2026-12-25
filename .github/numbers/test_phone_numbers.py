"""python3 test_phone_numbers.py: the reading of Android's pages, and a whole run on a pretend phone."""
import json
import os
import stat
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import phone_numbers as n  # noqa: E402

BATTERY = '''Current Battery Service state:
  AC powered: false
  USB powered: true
  Wireless powered: false
  Max charging current: 500000
  Charge counter: 2400000
  status: 2
  level: 60
  scale: 100
  temperature: 284
'''

NET = '''Active interfaces:
  iface=rmnet0 ident=[{type=0, ratType=COMBINED, subscriberId=310260..., metered=true}]
Xt stats:
  History since boot:
  ident=[{type=0, ratType=COMBINED, subscriberId=310260...}] uid=-1 set=ALL tag=0x0
    NetworkStatsHistory: bucketDuration=3600
      st=1703498400 rb=999999999 rp=1 tb=999999999 tp=1 op=0
UID stats:
  History since boot:
  ident=[{type=0, ratType=COMBINED, subscriberId=310260...}] uid=10321 set=DEFAULT tag=0x0
    NetworkStatsHistory: bucketDuration=7200
      st=1703498400 rb=1000 rp=1 tb=20000 tp=1 op=0
      st=1703505600 rb=500 rp=1 tb=%d tp=1 op=0
  ident=[{type=0, ratType=COMBINED, subscriberId=310260...}] uid=10321 set=FOREGROUND tag=0x0
    NetworkStatsHistory: bucketDuration=7200
      st=1703498400 rb=10 rp=1 tb=20 tp=1 op=0
  ident=[{type=1, ratType=COMBINED, wifiNetworkKey="Home"}] uid=10321 set=DEFAULT tag=0x0
    NetworkStatsHistory: bucketDuration=7200
      st=1703498400 rb=7 rp=1 tb=8 tp=1 op=0
  ident=[{type=0, ratType=COMBINED, subscriberId=310260...}] uid=103210 set=DEFAULT tag=0x0
    NetworkStatsHistory: bucketDuration=7200
      st=1703498400 rb=77777 rp=1 tb=77777 tp=1 op=0
UID tag stats:
  History since boot:
  ident=[{type=0, ratType=COMBINED, subscriberId=310260...}] uid=10321 set=DEFAULT tag=0x44
    NetworkStatsHistory: bucketDuration=7200
      st=1703498400 rb=900 rp=1 tb=15000 tp=1 op=0
'''

# Begun at 20:00:00. The cable goes out at 20:01 and comes back at 20:21. A run before it, at 19:00, was longer.
HISTORY = '''Battery History (3% used, 159KB used of 4096KB, 48 strings using 5KB):
                    0 (9) RESET:TIME: 2026-12-25-18-00-00
                    0 (2) 070 status=charging health=good plug=usb temp=250 volt=4350 charge=2800 +running +plugged +screen
          +1h00m00s000ms (2) 069 plug=none -plugged charge=2790
          +1h50m00s000ms (2) 062 plug=usb +plugged charge=2500 -screen
          +2h00m00s000ms (2) 060 charge=2400
          +2h01m00s000ms (3) 060 plug=none -plugged charge=2396 +wake_lock=u0a99:"charge=1 -plugged secret name"
          +2h01m30s000ms (2) 060 +screen
          +2h02m00s000ms (2) 060 -screen temp=290
          +2h11m00s000ms (2) 059 charge=2370 temp=312
          +2h21m00s000ms (2) 059 plug=usb +plugged charge=2344 temp=305
          +2h22m00s000ms (2) 059 charge=2350

Per-PID Stats:
  PID 1234 wake time: +1s
'''

STATS = '''Statistics since last charge:
  System starts: 0, currently on battery: true
  Estimated battery capacity: 4000 mAh
  Estimated power use (mAh):
    Capacity: 4000, Computed drain: 123, actual drain: 110-140
    Global
      screen: 11.2 apps: 11.2
    UID u0a321: %s fg: 0.2 ( cpu=1.1 (3m 4s) mobile_radio=2.0 )
    UID u0a3210: 99.9 ( cpu=99 )

  1000:
    Total cpu time: u=9h 0m 0s 0ms s=1s 0ms
  u0a321:
    Wake lock *alarm* realtime
    Total cpu time: u=%s s=3s 500ms
  u0a322:
    Total cpu time: u=8h 0m 0s 0ms s=1s 0ms
'''


def at(clock):
    import datetime
    return datetime.datetime.strptime(f'2026-12-25 {clock}', '%Y-%m-%d %H:%M:%S').timestamp() * 1000


class Reading(unittest.TestCase):
    def test_battery(self):
        self.assertEqual(n.battery(BATTERY), {'level': 60, 'charge_mah': 2400, 'warm_c': 28.4, 'plugged': True})
        self.assertIsNone(n.battery(BATTERY.replace('2400000', '0'))['charge_mah'], 'a phone that does not count says 0')
        with self.assertRaises(n.Stop):
            n.battery('error: closed')

    def test_the_app_by_its_number(self):
        self.assertEqual(n.uid('  Package [x] (1f):\n    userId=10321\n'), 10321)
        self.assertEqual(n.uid('  Package [x] (1f):\n    appId=10321\n'), 10321)
        with self.assertRaises(n.Stop):
            n.uid('Unable to find package: x')

    def test_data_of_our_app_once_and_by_network(self):
        self.assertEqual(n.data(NET % 5, 10321), {'mobile': {'up': 20025, 'down': 1510}, 'other': {'up': 8, 'down': 7}})

    def test_only_the_run_counts_and_no_name_is_read(self):
        rows = n.history(HISTORY)
        self.assertNotIn('secret', json.dumps(rows))
        run = n.stretch(n.without_cable(rows, at('20:00:00')))
        self.assertEqual((run['minutes'], run['points'], run['mah'], run['screen_minutes']), (20, 1, 52, 0.5))
        self.assertEqual((run['warm_from'], run['warm_most'], run['mah_step']), (25.0, 31.2, 26))

    def test_a_cable_that_never_went_out_is_no_run(self):
        with self.assertRaises(n.Stop):
            n.without_cable(n.history(HISTORY), at('20:21:30'))

    def test_what_android_reckons(self):
        text = STATS % ('5.5', '1m 2s 250ms')
        self.assertEqual(n.used_by(text, 10321), {'mah': 5.5, 'cpu_s': 65.8})
        self.assertEqual(n.used_by(text, 10999), {'mah': None, 'cpu_s': None})
        self.assertEqual(n.capacity(text), 4000)


class ThePage(unittest.TestCase):
    def run_(self, name, up, mah, step=1, minutes=20.0, full=4000):
        return {'name': name, 'about': {'phone': 'P', 'android': '16', 'build': '2'}, 'doubts': [],
                'before': {'at': at('20:00:00'), 'full_mah': full},
                'battery': {'minutes': minutes, 'mah': mah, 'mah_step': step, 'points': 1, 'warm_most': 30.0},
                'spent': {'mobile_up': up, 'mobile_down': 0, 'cpu_s': 1}}

    def battery_line(self, a, b):
        return [x for x in n.page(a, b).splitlines() if x.startswith('| Battery')][0]

    def test_only_the_difference_is_the_price(self):
        text = n.page(self.run_('with', 20_000_000, 40), self.run_('without', 5_000_000, 30))
        self.assertIn('| Data up, MB | 50 | 60.0 | 15.0 | 45.0 | as expected |', text)
        self.assertIn('| 3.0 | 2.2 | 0.8 ± 0.3 | as expected |', self.battery_line(self.run_('a', 1, 40, step=2), self.run_('b', 1, 30, step=2)))

    def test_twice_as_much_is_said(self):
        self.assertIn('MORE THAN TWICE', n.page(self.run_('with', 45_000_000, 40), self.run_('without', 5_000_000, 30)))
        self.assertIn('more than expected', self.battery_line(self.run_('a', 1, 70), self.run_('b', 1, 40)))

    def test_a_rough_counter_says_nothing(self):
        self.assertIn('NOT KNOWN', self.battery_line(self.run_('a', 1, 40, step=40), self.run_('b', 1, 30, step=40)))
        self.assertIn('whole points only', n.page(self.run_('a', 1, None), self.run_('b', 1, None)))


PRETEND = '''#!%s
import json, os, sys
state = os.environ['PRETEND']; s = json.load(open(state)); w = sys.argv[1:]
open(state + '.log', 'a').write(' '.join(w) + '\\n')
if w[:2] != ['-s', 'emulator-5590']: sys.exit('which phone?')
if w[2] == 'uninstall': s['there'] = False; json.dump(s, open(state, 'w')); sys.exit()
c = ' '.join(w[3:])
if c.startswith('pm list'): print('package:com.echoledger.mobile\\npackage:com.echoledger.mobile.debug' if s['there'] else 'package:com.echoledger.mobile')
elif c in s['says']: print(s['says'][c])
else: sys.exit('no answer to ' + c)
''' % sys.executable


class AWholeRun(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.state, self.adb = os.path.join(self.dir, 'state'), os.path.join(self.dir, 'adb')
        with open(self.adb, 'w') as f:
            f.write(PRETEND)
        os.chmod(self.adb, stat.S_IRWXU)
        self.says = {'dumpsys battery': BATTERY, 'settings get global wifi_on': '0', 'settings get global mobile_data': '1',
                     'settings get global low_power': 'null', 'getprop ro.product.manufacturer': 'Pretend',
                     'getprop ro.product.model': 'One', 'getprop ro.build.version.release': '16',
                     'dumpsys package com.echoledger.mobile.debug': '    userId=10321\n    versionName=2.3.0-debug\n',
                     'dumpsys batterystats --history': HISTORY}
        self.moment('20:00:00', 5, '5.5', '1m 2s 250ms')

    def moment(self, clock, up, mah, cpu, there=True):
        self.says.update({'date +%s%3N': str(int(at(clock))), 'dumpsys netstats --poll --full --uid': NET % up,
                          'dumpsys batterystats --charged': STATS % (mah, cpu)})
        with open(self.state, 'w') as f:
            json.dump({'there': there, 'says': self.says}, f)

    def go(self, *words, serial='emulator-5590', package='com.echoledger.mobile.debug'):
        env = {**os.environ, 'ADB': self.adb, 'PRETEND': self.state, 'PHONE_NUMBERS_RUNS': os.path.join(self.dir, 'runs')}
        done = subprocess.run([sys.executable, os.path.join(HERE, 'phone_numbers.py'), '-s', serial, '-p', package, *words],
                              capture_output=True, text=True, env=env)
        return done.returncode, done.stdout + done.stderr

    def test_from_ready_to_clean(self):
        self.assertEqual(self.go('ready'), (0, 'ready\n'))
        self.assertEqual(self.go('begin', 'with')[0], 0)
        self.assertIn('is there already', self.go('begin', 'with')[1])
        self.moment('20:22:00', 17_000_005, '12.0', '1m 9s 250ms')
        code, text = self.go('end', 'with')
        self.assertEqual(code, 0, text)
        self.assertNotIn('DOUBT', text)
        self.assertIn('ended already', self.go('end', 'with')[1])
        with open(os.path.join(self.dir, 'runs', 'with.json')) as f:
            kept = f.read()
        self.assertEqual(json.loads(kept)['spent'], {'mobile_up': 17_000_000, 'mobile_down': 0, 'other': 0, 'app_mah': 6.5, 'cpu_s': 7.0})
        for other in ('secret', '310260', 'Home', 'u0a', '999999999'):
            self.assertNotIn(other, kept)
        self.moment('20:00:00', 5, '5.5', '1m 2s 250ms')
        self.go('begin', 'without')
        self.moment('20:22:00', 1_000_005, '6.0', '1m 3s 250ms')
        self.go('end', 'without')
        self.assertIn('| 51.0 | 3.0 | 48.0 | as expected |', self.go('page', 'with', 'without')[1])
        self.assertIn('is gone', self.go('clean')[1])
        with open(self.state + '.log') as f:
            changed = [x for x in f.read().splitlines() if 'uninstall' in x or 'reset' in x or 'clear' in x]
        self.assertEqual(changed, ['-s emulator-5590 uninstall com.echoledger.mobile.debug'])

    def test_a_phone_that_started_again_spoils_the_run(self):
        self.go('begin', 'with')
        self.moment('20:22:00', 1, '12.0', '1m 9s 250ms')
        self.assertIn('worth nothing', self.go('end', 'with')[1])

    def test_what_spoils_a_run_is_said_before_it(self):
        self.says['settings get global wifi_on'] = '1'
        self.says['dumpsys battery'] = BATTERY.replace('level: 60', 'level: 95')
        self.moment('20:00:00', 5, '5.5', '1m 2s 250ms')
        code, text = self.go('begin', 'with')
        self.assertEqual(code, 2)
        self.assertIn('95%', text)
        self.assertIn('Wi-Fi is on', text)

    def test_never_the_real_app_and_never_a_real_phone_out_of_its_time(self):
        for package in ('com.echoledger.mobile', 'com.whatsapp', ''):
            self.assertIn('only a test app', self.go('clean', package=package)[1])
        self.assertFalse(os.path.exists(self.state + '.log'), 'nothing was asked of the phone')
        now, n.datetime.datetime = n.datetime.datetime, type('D', (n.datetime.datetime,), {'now': classmethod(lambda c: c(2026, 12, 25, 18, 30))})
        try:
            with self.assertRaises(n.Stop):
                n.Phone('R5CX', 'com.echoledger.mobile.debug')
            n.Phone('R5CX', 'com.echoledger.mobile.debug', owner_said=True)
            n.Phone('emulator-5590', 'com.echoledger.mobile.debug')
        finally:
            n.datetime.datetime = now
        self.assertIn('virtual phone only', self.go('--owner-said-now', '--anyway', 'begin', 'x', serial='R5CX')[1])


if __name__ == '__main__':
    unittest.main()
