# Release day: the live-session cost switches

Two server switches close the last ways a live session can cost us more than the apps report. They wait for the app
release that can live with them, and they go on **together**, in one save:

| Admin › Settings › Storage › Monthly limit | Setting key | Today | After the release |
|---|---|---|---|
| **End each live session after 15 minutes** | `streaming.short_grants` | off | on |
| **Only apps that report every live session** | `streaming.require_reports_all` | off | on |
| **Live sessions started per hour, paid plans** | `streaming.grants_per_hour_paid` | 60 | 60 (20 while the fallback below is in use) |

- With short grants on, a speech token lasts at most 15 minutes (or what the month leaves), so a token that leaks or is
  never reported costs at most 15 minutes. Apps built before the hand-over release reconnect at 15 minutes, and their
  captions pause for a few seconds, every 15 minutes.
- With reports required, live captions, dictation, a practice's speech and Live Translate start only in apps that report
  every session (`reports_all`, API 2.0.0-bx). Older apps are refused: the desktop shows "Update EchoLedger to keep using
  live captions", and the phone says live captions are not available. Recording and uploading go on as before. Without
  this switch, an older app's unreported sessions are never counted.
- Each switch alone leaves a gap, so they go on together: short grants alone still never counts old apps' sessions, and
  reports required alone leaves 3-hour tokens.

Placeholders: `<desktop version>` and `<phone version>` are the first versions that send `reports_all` and hand over
without a pause (the release that carries cost/stt-report-every-grant-* and cost/stt-handover-*).
The tinker lines are run by the deployer, on the server, in the deployed web folder (web/DEPLOY.md). They read, and
change nothing, unless the step says it changes a value.

## 1. Before: the release is out on all three platforms

The **Owner** releases the apps to users. Do not start until all of these are true:

| Check | Done when |
|---|---|
| The Mac and Windows update manifest offers `<desktop version>` (desktop/RELEASE.md) | The post-deploy check's manifest line names it |
| The phone's `<phone version>` is out (mobile/RELEASE.md) | The website's downloads page shows it, and the Play Store once the app is there |
| Most active devices already run the new versions (query below) | The old versions' share is small enough for the owner to accept |

Active devices by version in the last 7 days:

```
php artisan tinker --execute='dump(App\Models\Device::query()->withoutGlobalScopes()->where("last_seen_at", ">=", now()->subDays(7))->selectRaw("platform, app_version, count(*) as devices")->groupBy("platform", "app_version")->orderBy("platform")->get()->toArray());'
```

Grants asked for in the last 24 hours without `reports_all` (the apps the second switch will refuse):

```
php artisan tinker --execute='dump(App\Models\SttGrant::query()->where("stt_grants.minted_at", ">=", now()->subDay())->where("stt_grants.reports_all", false)->leftJoin("devices", "devices.id", "=", "stt_grants.device_id")->selectRaw("devices.platform, devices.app_version, count(*) as grants")->groupBy("devices.platform", "devices.app_version")->get()->toArray());'
```

The values as they are now (expect `false`, `false`, `60` or `20`):

```
php artisan tinker --execute='$s = app(App\Services\SettingsRepository::class); dump($s->get("streaming.short_grants"), $s->get("streaming.require_reports_all"), $s->get("streaming.grants_per_hour_paid"));'
```

## 2. Switch both on

1. Admin › Settings › Storage › **Monthly limit**: tick **End each live session after 15 minutes** and **Only apps that
   report every live session**, then **Save**. Saving asks Confirm it's you. One save switches both at the same moment.
2. If the fallback was in use (section 4), set **Live sessions started per hour, paid plans** back to 60 only when the
   owner says so: it is a limit, which is the owner's decision.
3. Note the time on the board.

Check the stored values (expect `true`, `true`):

```
php artisan tinker --execute='$s = app(App\Services\SettingsRepository::class); dump($s->get("streaming.short_grants"), $s->get("streaming.require_reports_all"));'
```

## 3. After: check it works (15 minutes, then the next day)

New grants are 15 minutes or shorter, and every one comes from an app that reports. Replace `<switched at>` with the time
from step 2, in UTC (for example `2027-01-15 09:30:00`):

```
php artisan tinker --execute='$q = App\Models\SttGrant::query()->where("minted_at", ">=", "<switched at>"); dump(["grants" => (clone $q)->count(), "longest_seconds" => (clone $q)->whereIn("kind", ["captions", "dictation", "practice"])->max("length_seconds"), "without_reports_all" => (clone $q)->where("reports_all", false)->count()]);'
```

Expect `longest_seconds` at most 900 and `without_reports_all` 0. If no grant was made yet, wait for the first live
captions session, or start one in the new desktop app yourself.

### Watch the refusals: every 10 minutes for the first hour

Admin › Settings › Storage › Monthly limit › **Live sessions given and refused** shows the last hour and the last 24
hours: keys given, keys refused by reason, the accounts and the paying accounts refused, and the last 24 hours by app
and version. **Update needed** is the reports switch; the others are **Hourly limit**, **Too many open**, **Monthly
limit**, **Not in the plan** (Free asking for live captions or dictation), **Busy (app retries)** and **Other**. It shows
counts only, no names, and it refreshes when the page is opened.
The same numbers from tinker:

```
php artisan tinker --execute='echo json_encode(app(App\Services\Usage\LiveTokenAnswers::class)->summary(), JSON_PRETTY_PRINT), PHP_EOL;'
```

- `hour` and `day` each hold:
  - `answers` by outcome: `granted`, `reports_all`, `hourly`, `open`, `monthly`, `plan`, `busy`, `other`;
  - `refused`, `accounts` and `paid_accounts`: refused accounts, counted once each.
- `alert.paid_accounts` is the number of paying accounts asked to update in the last 30 minutes.
- `apps` is the last 24 hours by `platform` and `version`.

Answers are kept 7 days, so the same panel the day before the switch is the baseline.

What to expect:
- `reports_all` refusals come only from versions older than `<desktop version>` and `<phone version>`, and they fall as
  people update.
- **Hourly limit** and **Too many open** stay close to the day before.

### Rule of thumb: when to switch back off

Turn **Only apps that report every live session** off at once (section 5) if either is true:

- **Any** `reports_all` refusal from `<desktop version>`, `<phone version>` or newer. The new apps are not sending
  `reports_all`: that is a bug. Report it to the desktop or phone lane.
- **More than 5 distinct paying accounts** are asked to update within 30 minutes (`alert.paid_accounts` above 5). The
  panel then shows a red banner. It means paying people lose their captions faster than they can update, for example
  because a store has not rolled the update out to everyone yet. Turn it back on once the update reaches them.

Turn **End each live session after 15 minutes** off if **Hourly limit** refusals from the new versions are clearly above
the day before. With short grants an app asks for a new key every 15 minutes, so long sessions use the hourly share
faster. Raising the hourly limits instead is the owner's decision, because it changes a limit.

The next day, Admin › Server usage shows the live-session spend as normal, and the alerts mailbox has no "Live sessions"
or speech-provider alerts that were not there before. Watch support for "captions stopped" from people on old apps:
the answer is to update.

## 4. Fallback: the release slips, or short grants must stay off

If the new apps are not out by launch, or short grants have to stay off after the release (captions pausing for too many
people), leave both switches off and lower the hourly start limit for paid plans instead:

1. Admin › Settings › Storage › Monthly limit › **Live sessions started per hour, paid plans**: 20, **Save**.
2. Check (expect `20`):

   ```
   php artisan tinker --execute='dump(app(App\Services\SettingsRepository::class)->get("streaming.grants_per_hour_paid"));'
   ```

This keeps 3-hour tokens but limits how many one paid person can start in an hour (free plans are already at 20).
Go back to section 1 once the release is out.

## 5. Turning them off again

Each switch turns off on its own, at once, with no deploy. Section 3's rule of thumb says when:

| Problem | Turn off | What happens |
|---|---|---|
| Many people are still on old apps and lost their captions | **Only apps that report every live session** | Old apps get their keys again. Their sessions are again never counted if they don't report: turn it back on as soon as most people have updated |
| Captions pause or break every 15 minutes, in the new apps too | **End each live session after 15 minutes** | Tokens last up to 3 hours again. Report the apps' hand-over to the desktop and phone lanes, and use the fallback (section 4) meanwhile |

In Admin, untick it and **Save**. If Admin can't be reached, the deployer can set it from tinker (this changes the
value, and Admin's audit log does not record it, so note it on the board):

```
php artisan tinker --execute='app(App\Services\SettingsRepository::class)->set("streaming.require_reports_all", false); dump(app(App\Services\SettingsRepository::class)->get("streaming.require_reports_all"));'
php artisan tinker --execute='app(App\Services\SettingsRepository::class)->set("streaming.short_grants", false); dump(app(App\Services\SettingsRepository::class)->get("streaming.short_grants"));'
```

The next token request reads the new value: settings are read once per request, and nothing is cached across requests.
Tokens already given keep the length they were given (at most 15 minutes with short grants, 3 hours without).

## Background

- API: docs/API.md, revisions 2.0.0-bx (`reports_all`), 2.0.0-by (15-minute grants), 2.0.0-bz (the short-grants switch)
  and 2.0.0-ca (the reports switch).
- Admin: docs/ADMIN_GUIDE.md, "Monthly limit".
- Code: `App\Services\Usage\SttGrants` (`shortGrants()`, `reportsRequired()`, `requireReports()`), and its tests in
  web/tests/Feature/Usage/SttGrantsTest.php.
- Monitoring: `App\Services\Usage\LiveTokenAnswers` (the log of each key's answer, `summary()`, and the rule of thumb's
  `ALERT_PAID_ACCOUNTS` and `ALERT_MINUTES`), and its tests in web/tests/Feature/Usage/LiveTokenAnswersTest.php.
