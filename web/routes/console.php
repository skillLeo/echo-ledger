<?php

declare(strict_types=1);

use App\Models\AiFeedback;
use App\Models\Device;
use App\Models\DeviceReport;
use App\Services\Deletions\DeletionCopies;
use App\Services\Health\MailWatch;
use App\Services\Madad\CallNumbers;
use App\Services\Madad\CheckSwitches;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\Reading\ReadForFacts;
use Illuminate\Support\Facades\Schedule;

/*
| Shared-hosting scheduler. One cron entry drives everything (web/DEPLOY.md):
|   * * * * * cd /path/to/web && php artisan schedule:run >> /dev/null 2>&1
| The queue worker exits when empty; `withoutOverlapping(15)` keeps one worker even if a long sync job runs.
*/

Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3 --timeout=900')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground()
    // On a VPS a supervisor runs the workers (QUEUE_VIA_SCHEDULER=false, docs/DEPLOY_VPS.md).
    ->when(fn (): bool => (bool) config('queue.via_scheduler', true));

// Since v1.9 (L7): Live Assist's reports on their own queue, one at a time (a run can wait 300 s for the model).
Schedule::command('queue:work assist-reports --queue=assist-reports --stop-when-empty --max-time=55 --tries=1 --timeout=420')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn (): bool => (bool) config('queue.via_scheduler', true));

// Since 1.9.0-t (V23-14): Get ready on its own queue, so a prep never waits behind the default worker's long jobs.
Schedule::command('queue:work assist-prep --queue=assist-prep --stop-when-empty --max-time=55 --tries=1 --timeout=180')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn (): bool => (bool) config('queue.via_scheduler', true));

// Since 2.1 (AIX-01): For AI exports of large recordings on their own queue, one at a time (a PDF can take minutes).
Schedule::command('queue:work ai-exports --queue=ai-exports --stop-when-empty --max-time=55 --tries=1 --timeout=900')
    ->everyMinute()
    ->withoutOverlapping(20)
    ->runInBackground()
    ->when(fn (): bool => (bool) config('queue.via_scheduler', true));

// Since launch (2.3): a transcript's views on their own queue, one at a time (a job can run 30 minutes).
Schedule::command('queue:work transcript-views --queue=transcript-views --stop-when-empty --max-time=55 --tries=1 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35)
    ->runInBackground()
    ->when(fn (): bool => (bool) config('queue.via_scheduler', true));

// Madad: finished calls read for facts, one at a time (a question to the model can take 300 s), the next part of a long one first. Only while Madad is open.
Schedule::command('queue:work madad-reading --queue=madad-reading-next,madad-reading --stop-when-empty --max-time=55 --tries=1 --timeout=420')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn (): bool => config('madad.open') === true && (bool) config('queue.via_scheduler', true));

// Since v1.9: Live Assist's reservations left behind and reports that never came (AssistBudget, MakeAssistReportJob).
Schedule::command('assist:sweep')->everyFiveMinutes()->withoutOverlapping(10);
// Since B4: the relay's health, for the admin's up/down and uptime (one answer in 5 minutes kept, for 7 days). Every minute
// since the owner gets a mail when it is down: three misses in a row (RelayWatch).
Schedule::command('assist:relay-check')->everyMinute()->withoutOverlapping(5);
// One mail for each problem of the server and one when it is over: sends what waits, ends what is over (Alarms).
Schedule::command('echoledger:alarms')->everyMinute()->withoutOverlapping(5);

// Whether the mail server lets the site in, every 5 minutes and right after the mail settings were saved; less often while it
// refuses (MailWatch). In the background: a mail server that does not answer holds up nothing else.
Schedule::command('echoledger:mail-check')->everyMinute()
    ->when(static fn (): bool => app(MailWatch::class)->due())
    ->withoutOverlapping(5)->runInBackground();

Schedule::command('stt:reconcile')->everyFiveMinutes()->withoutOverlapping(10);
// Since launch (SW-14): the temp-file sweep on its own line too, so a failing reconcile step never skips it.
Schedule::command('files:sweep-temp')->everyTenMinutes()->withoutOverlapping(10);
// Since launch (2.3): a live session whose usage report never came counts at its full length once it ran out (SttGrants).
Schedule::command('stt:charge-unreported')->everyFiveMinutes()->withoutOverlapping(10);
// Since ADM-01: AssemblyAI refused live sessions for no credit or a bad key: the super admins get one mail, and one when it is over.
Schedule::command('stt:refusal-alert')->everyFifteenMinutes()->withoutOverlapping(10);

// W-INC-1124: the PHP extensions the server needs and a round trip through the recordings cipher. A failure writes one
// critical log line, shows on the admin dashboard and is one mail to the super admins, and one when it passes again
// (CheckServerHealth). W-INC-1125: the web PHP too (--web, /health/php), and the fix command in the Activity.
Schedule::command('echoledger:health --report --web')->everyFiveMinutes()->withoutOverlapping(5);

// Since QA-H10: the scheduler's heartbeat for /healthz, and the outside dead-man's switch when HEALTHCHECK_PING_URL is set.
Schedule::command('echoledger:heartbeat')->everyMinute();

// Since QA-H10: the deploy preflight every hour, run as the workers run; a check that still fails a minute later goes to
// the error alerts (one mail, and one more when another check fails later) and so does that it passes again (Preflight --report).
Schedule::command('echoledger:preflight --report')->hourlyAt(45)->withoutOverlapping(10)->runInBackground();

// Since QA-H01: the nightly backup, the database and (to an off-site target) the recordings (docs/ADMIN_GUIDE.md "Backups").
Schedule::command('echoledger:backup')->dailyAt('02:00')->timezone('Asia/Karachi')->withoutOverlapping(720)->runInBackground();

// Since launch: what was deleted, off the server within a minute (only when something was), so a backup that is restored
// can be brought up to date (docs/runbooks/BACKUP_RESTORE.md "After a restore").
Schedule::command('echoledger:send-deletions')->everyMinute()
    ->when(static fn (): bool => app(DeletionCopies::class)->due())
    ->withoutOverlapping(10)->runInBackground();

// Recordings left in "assembling" by a request or worker that died (docs/API.md "complete").
Schedule::command('recordings:recover')->everyFiveMinutes()->withoutOverlapping(10);

// Open sessions (status "recording") never finished within 6 hours become tombstones.
Schedule::command('sessions:sweep-open')->everyFifteenMinutes()->withoutOverlapping(10);

// Since STO-A daily at 03:00 Pakistan time (docs/PLAN_STORAGE.md §7); a dry run until an admin turns real deletion on.
Schedule::command('recordings:retention')->dailyAt('03:00')->timezone('Asia/Karachi')->withoutOverlapping(180);
// Trash still lets go every hour (whole recordings, and audio sent to Trash on its own, STO-B).
Schedule::command('recordings:empty-trash')->hourly()->withoutOverlapping(30);

// Since STO-B (docs/PLAN_STORAGE.md §2-§3): each person's storage level told by push and email, hourly within the admin's
// counts and quiet hours; every counter counted again at night (02:30 server time, like the other nightly jobs), drift
// corrected and logged.
Schedule::command('storage:alerts')->hourly()->withoutOverlapping(30);
Schedule::command('storage:recount')->dailyAt('02:30')->withoutOverlapping(60);
// Since launch (2.3): a customer spending far above their usual day, the server's day past its budget, and the monthly
// budget alert (no longer after every ledger row): told to the super admins, at most once a day each (SpendAlerts).
Schedule::command('usage:spend-alerts')->hourly()->withoutOverlapping(30);
// The prepaid money at AssemblyAI and Soniox gets low: told to the owner while there is still enough (CompanyBalances).
Schedule::command('usage:balances')->hourlyAt(35)->withoutOverlapping(30);
// Calls that lose translations, and facts that were wrong without a mark: told to the super admins (CallAlarms).
Schedule::command('calls:alarm')->hourlyAt(25)->withoutOverlapping(30);
// Since STO-D: storage add-ons whose period is over are written down as ended (they stop counting at their end).
Schedule::command('storage:expire-addons')->hourlyAt(20)->withoutOverlapping(30);

// Since v1.5: accounts past their 7-day deletion grace are erased; "Export my data" ZIPs go 24 hours after they are made.
Schedule::command('echoledger:erase-accounts')->hourly()->withoutOverlapping(60);
Schedule::command('echoledger:prune-exports')->hourly()->withoutOverlapping(30);
Schedule::command('model:prune')->daily()->withoutOverlapping(60);
// Since 1.9.0-t (V23-14): preps 180 days past their meeting, with their items and files, unless kept.
Schedule::command('assist:prune-preps')->dailyAt('03:30')->timezone('Asia/Karachi')->withoutOverlapping(60);
// PR-H08: ratings and reports of AI answers go 90 days after they were sent (the Privacy Policy says so). The general
// line above prunes them too; this line names the model so they still go if that line is ever limited to other models.
Schedule::command('model:prune', ['--model' => [AiFeedback::class]])->dailyAt('04:15')->withoutOverlapping(30);
// The apps' device reports go when a device has not sent one again for 90 days (DeviceReport::KEEP_DAYS). Named for
// the same reason as the line above.
Schedule::command('model:prune', ['--model' => [DeviceReport::class]])->dailyAt('04:30')->withoutOverlapping(30);
// Since 2.1 (RTX-01): the transcript an Improve replaced is kept 30 days as a version, then removed.
Schedule::command('transcripts:prune-versions')->daily()->withoutOverlapping(30);
// Since v1.6: a plan given until a date ends then; the workspace goes back to the default plan.
Schedule::command('echoledger:end-plans')->hourly()->withoutOverlapping(30);
// Since PR-H06: free trials past their end are closed and their person told (the trial's plan already stopped then).
Schedule::command('echoledger:end-trials')->hourlyAt(10)->withoutOverlapping(30);
// Since v1.7: payment receipts are erased 90 days after their request was decided or cancelled (the rows stay).
Schedule::command('echoledger:prune-payment-proofs')->daily()->withoutOverlapping(30);

Schedule::command('sanctum:prune-expired --hours=24')->daily();
// Expired rows of the database cache and its locks: only reading a key removes it, so one never read again would stay.
Schedule::command('echoledger:prune-cache')->dailyAt('04:45')->withoutOverlapping(30);
// And the tokens of devices 90 days without a call (Expired): refused since then, removed here.
Schedule::call(static fn (): int => Device::pruneExpiredTokens())->daily()->name('prune-expired-device-tokens')->withoutOverlapping(30);

// Checks during calls that were wrong too often go off for new people. At midnight only: at the moment of a "wrong" it would
// say when that call was.
Schedule::call(static fn () => app(CheckSwitches::class)->look())->daily()->name('madad-check-switches')->withoutOverlapping(30);
// Who called a check wrong is forgotten each night, as soon as nothing needs it: when the week is over (a hash), and a day after
// the call's last ticket (its own row).
Schedule::call(static fn () => CallNumbers::forgetMarks())->daily()->name('madad-forget-check-marks')->withoutOverlapping(30);
// A name that was deleted is not kept in other letters either (NameForms).
Schedule::call(static fn () => NameForms::forgetGone())->dailyAt('03:50')->name('madad-forget-old-names')->withoutOverlapping(60);
// The sentences before a call go when the facts they were made from are not the ones of the page any more.
Schedule::call(static fn () => Sentences::forgetOld())->dailyAt('03:55')->name('madad-forget-old-sentences')->withoutOverlapping(60);

// A call that still waits to be read for facts (no money yesterday, a job that never came back), and one no job was told about.
Schedule::call(static fn () => app(ReadForFacts::class)->nightly())->dailyAt('02:40')->name('madad-read-waiting-calls')->withoutOverlapping(60)
    ->when(fn (): bool => config('madad.open') === true);

// Since v1.5, the connector: Passport's used and expired tokens and codes, and apps that registered but never connected.
Schedule::command('passport:purge --hours=168')->daily();
Schedule::command('echoledger:prune-oauth-clients')->daily();
