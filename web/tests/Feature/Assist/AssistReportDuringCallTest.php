<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistAskAi;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistReport;
use App\Services\Assist\AssistReportAi;
use App\Services\Assist\AssistReportFailed;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\ClaudeAssistReportAi;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Usage\AiRest;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/../Database/Support/meeting_saves.php';

uses(ApiClient::class);

/*
 * Calls one after the other (docs/API_ASSIST.md, `ai.reason` `held`). The token of a running call holds the rest
 * of the month's AI money, and the report of the call before it comes due half a minute after that call's end. Held is not
 * used up: the report waits for the money, says so, and comes by itself when the other call is over, once, for what a
 * report costs. Nothing here changes the hold itself. Times are the clock's: the reports' worker starts at each full
 * minute and the sweep at each fifth, as on the server (routes/console.php). On MariaDB somebody who comes at the same
 * moment has a connection of its own (Database/Support/meeting_saves.php).
 */

beforeEach(function () {
    saveForEverybody($this);
    assistRelaySetUp();
    Filament::setCurrentPanel('app');
    config(['queue.connections.assist-reports' => ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'assist-reports', 'retry_after' => 480, 'after_commit' => false]]);
    $this->travelTo(Carbon::parse('2026-12-15 09:00:00', 'UTC'));
    $this->ai = fakeAssistReportAi();
});

afterEach(fn () => putBackWhatWasThere($this));

/** The calls of [$device]'s person, by the clock. */
function callsInARow(object $test, Device $device): object
{
    return new class($test, $device, Fx::token($device))
    {
        /** The session that is on, and when its app asked for its last token; null once the app is gone. */
        public ?string $on = null;

        private ?Carbon $asked = null;

        /** @var list<string> jobs that failed */
        public array $failed = [];

        public function __construct(private readonly object $test, private readonly Device $device, private readonly string $token)
        {
            Event::listen(JobFailed::class, function (JobFailed $e): void {
                $this->failed[] = $e->exception->getMessage();
            });
        }

        public function api(): object
        {
            $token = $this->token;

            return (fn () => $this->api($token))->call($this->test);
        }

        /** Starts one; [$name] is said in it, so its report is known by it. */
        public function begin(string $name, array $with = []): string
        {
            $id = (string) $this->api()->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['relay', 'http'], ...$with])->assertCreated()->json('session.id');
            $this->api()->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [
                ['client_ref' => 'o-1', 'channel' => 'other', 'start_ms' => 1000, 'end_ms' => 4000, 'text' => "When can you send the {$name}?", 'is_question' => true],
                ['client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 5000, 'end_ms' => 20000, 'text' => "I will send the {$name} on Friday."],
            ]])->assertOk();
            $this->on = $id;
            $this->asked = now();

            return $id;
        }

        /** Its app went away: it says nothing any more. */
        public function gone(): void
        {
            $this->asked = null;
        }

        /** Ends the one that is on. */
        public function end(): void
        {
            $this->api()->postJson("/api/assist/sessions/{$this->on}/end")->assertOk()->assertJson(['report' => 'queued']);
            $this->on = $this->asked = null;
        }

        /** Goes on until [$time] (of the day, or a full date). */
        public function until(string $time): void
        {
            $to = Carbon::parse(strlen($time) > 8 ? $time : now()->format('Y-m-d').' '.$time, 'UTC');
            while (now()->lt($to)) {
                $next = now()->startOfMinute()->addMinute();
                $refresh = $this->on !== null ? $this->asked?->copy()->addMinutes(13) : null;
                if ($refresh !== null && $refresh->lte($next) && $refresh->lte($to)) {
                    $this->test->travelTo($refresh);
                    $this->api()->postJson("/api/assist/sessions/{$this->on}/token")->assertOk();
                    $this->asked = now();

                    continue;
                }
                $this->test->travelTo($next->gt($to) ? $to : $next);
                if (now()->second === 0) {
                    $this->worker();
                    if (now()->minute % 5 === 0) {
                        Artisan::call('assist:sweep');
                    }
                }
            }
        }

        /** The reports' worker: every job that is due, then it stops. */
        public function worker(): void
        {
            while ($this->jobs(due: true) > 0) {
                app('queue.worker')->runNextJob('assist-reports', 'assist-reports', new WorkerOptions(memory: 4096, timeout: 0, sleep: 0, maxTries: 1));
            }
        }

        public function jobs(bool $due = false): int
        {
            return DB::table('jobs')->where('queue', 'assist-reports')->when($due, fn ($q) => $q->where('available_at', '<=', now()->getTimestamp()))->count();
        }

        /** What the apps and the website get of its report. */
        public function report(string $id): array
        {
            return $this->api()->getJson("/api/assist/sessions/{$id}/report")->assertOk()->json();
        }

        public function left(bool $practice = false): int
        {
            return app(AssistPlans::class)->left($this->device->workspace_id, $this->device->user_id, $practice)['cents_left'];
        }
    };
}

/** How often the AI was asked for the report of the call in which [$name] was said. */
function askedFor(object $ai, string $name): int
{
    return count(array_filter($ai->inputs, fn (array $input): bool => str_contains((string) json_encode($input), $name)));
}

/** What the reports of the session cost: [runs, US$, lines in the month's ledger]. */
function reportCost(string $id): array
{
    $rows = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'report')->get();

    return [$rows->count(), (float) $rows->sum('cost_usd'), UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'like', "assist/report-{$id}-%")->count()];
}

/** The report's page of [$device]'s person, as it reads. */
function reportPage(object $test, Device $device, string $id, string $language = 'en'): string
{
    $device->user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();
    $html = (string) $test->actingAs($device->user->fresh(), 'web')->get(AssistReportPage::getUrl(['session' => $id], panel: 'app'))->assertOk()->getContent();
    app('auth')->forgetGuards();
    app()->setLocale('en');

    return str_replace(["\u{2068}", "\u{2069}"], '', (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
}

const HELD_BY_CALL = 'A call is running now. When it is over, the AI adds its part of this report by itself. The rest is below.';
const HELD_BY_PRACTICE = 'A practice is running now. When it is over, the AI adds its part of this report by itself. The rest is below.';
const REALLY_USED_UP = "This month's allowance was used up, so the AI did not write the summary, the better answers or the email.";
const AI_COULD_NOT = 'The AI could not write its part of this report. The rest is below.';
const IS_BEING_MADE = 'The report is being made. It shows here in a moment.';

/** What a report costs at the prices of the fake AI's answer. */
const ONE_REPORT = [1, 0.0377, 1];

describe('a call right after a call', function () {
    it('gives the first one its AI part soon after the second is over, once, for what a report costs', function (bool $practice) {
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $with = $practice ? ['practice' => true] : [];
        $a = $calls->begin('first invoice', $with);
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $b = $calls->begin('second invoice', $with);

        // The report is there, with everything but the AI's part, and says why. What the second call holds stays as it is.
        foreach (['09:32:00', '10:00:00', '10:30:30'] as $time) {
            $calls->until($time);
            $report = $calls->report($a);
            expect($report['ai'])->toBe(['status' => 'skipped', 'reason' => 'held', 'model' => null, 'runs' => 0], $time)
                ->and($report['qa'])->toHaveCount(1)->and($report['summary'])->toBeNull()
                ->and(assistSessionOf($a)->report_status)->toBe('ready')->and($calls->left($practice))->toBe(0)->and(reportCost($a))->toBe([0, 0.0, 0]);
        }
        expect($this->ai->inputs)->toBe([])
            ->and(reportPage($this, $device, $a))->toContain($practice ? HELD_BY_PRACTICE : HELD_BY_CALL)->not->toContain('allowance was used up')->not->toContain('Try again');

        $calls->until('10:30:40');
        $calls->end();
        $calls->until('10:32:00');
        foreach ([[$a, 'first invoice'], [$b, 'second invoice']] as [$id, $name]) {
            expect($calls->report($id)['ai'])->toBe(['status' => 'ready', 'reason' => null, 'model' => 'claude-sonnet-5-5', 'runs' => 1], $name)
                ->and($calls->report($id)['summary'])->toBe('They asked about your notice period and salary.')
                ->and(askedFor($this->ai, $name))->toBe(1)->and(reportCost($id))->toBe(ONE_REPORT);
        }
        expect(reportPage($this, $device, $a))->toContain('They asked about your notice period')->not->toContain(HELD_BY_CALL)->not->toContain(HELD_BY_PRACTICE);

        // Nothing asks a second time, and no job is left.
        $calls->until('12:00:00');
        expect($this->ai->inputs)->toHaveCount(2)->and($calls->jobs())->toBe(0)->and($calls->failed)->toBe([])->and(reportCost($a))->toBe(ONE_REPORT);
    })->with(['a call after a call' => false, 'a practice after a practice' => true]);

    it('gives all of three calls in a row their AI part, each once', function () {
        $calls = callsInARow($this, assistPerson('pro'));
        $ids = [];
        // 20 seconds between two of them, and the worker never looks in between.
        foreach (['first' => '09:10:20', 'second' => '09:20:20', 'third' => '09:30:20'] as $name => $end) {
            $ids[$name] = $calls->begin("{$name} invoice");
            $calls->until($end);
            $calls->end();
            $calls->until(substr($end, 0, 6).'40');
        }

        $calls->until('09:32:00');
        foreach ($ids as $name => $id) {
            expect($calls->report($id)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1], $name)->and(askedFor($this->ai, "{$name} invoice"))->toBe(1)->and(reportCost($id))->toBe(ONE_REPORT);
        }
        $calls->until('11:00:00');
        expect($this->ai->inputs)->toHaveCount(3)->and($calls->jobs())->toBe(0)->and($calls->failed)->toBe([]);
    });

    it('does not wait for a call whose app never came back', function () {
        $calls = callsInARow($this, assistPerson('pro'));
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $b = $calls->begin('second invoice');
        $calls->until('09:40:00');
        $calls->gone();

        // Its last token is of 09:30:40. What it held is free 16 minutes later; the call itself is ended by the sweep after 20.
        $calls->until('09:46:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held'])->and($this->ai->inputs)->toBe([]);
        $calls->until('09:57:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(assistSessionOf($b)->status)->toBe('ended')
            ->and($calls->report($b)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1]);

        $calls->until('11:30:00');
        expect($this->ai->inputs)->toHaveCount(2)->and(reportCost($a))->toBe(ONE_REPORT)->and(reportCost($b))->toBe(ONE_REPORT)->and($calls->jobs())->toBe(0)->and($calls->failed)->toBe([]);
    });

    it('comes also when the next call begins because the app of the one before never came back', function () {
        $calls = callsInARow($this, assistPerson('pro'));
        $a = $calls->begin('first invoice');
        $calls->until('09:05:00');
        $calls->gone();
        // The next start ends it, and begins at the same moment.
        $calls->until('09:21:30');
        $calls->begin('second invoice');
        $calls->until('09:40:00');
        expect(assistSessionOf($a)->status)->toBe('ended')->and($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held']);

        $calls->end();
        $calls->until('09:42:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
    });

    it('says used up when it is, and does not wait for what no call gives back', function (string $when, float $spent, int $left) {
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $a = $calls->begin('first invoice');
        // $15 a month, and the least a report may cost is 7 cents.
        if ($when === 'before') {
            assistSpend($a, $spent);
        }
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $b = $calls->begin('second invoice');
        $calls->until('09:33:00');
        if ($when === 'after') {
            expect($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held']);
            assistSpend($b, $spent);
            $calls->until('09:50:00');
        }
        $calls->end();
        $calls->until('09:52:00');

        expect($calls->left())->toBe($left)->and($calls->report($a)['ai'])->toBe(['status' => 'skipped', 'reason' => 'budget', 'model' => null, 'runs' => 0])
            ->and(reportPage($this, $device, $a))->toContain(REALLY_USED_UP)->not->toContain(HELD_BY_CALL);
        $calls->until('11:30:00');
        expect($calls->report($a)['ai']['reason'])->toBe('budget')->and($this->ai->inputs)->toBe([])->and($calls->jobs())->toBe(0)->and(reportCost($a))->toBe([0, 0.0, 0]);
    })->with([
        'before the first call was over' => ['before', 14.96, 4],
        'by the second call, but for 4 cents' => ['after', 14.96, 4],
        'by the second call, to the last cent' => ['after', 15.0, 0],
    ]);

    it('comes over the change of the month, from the new month\'s money', function () {
        $this->travelTo(Carbon::parse('2026-12-31 23:20:00', 'UTC'));
        $calls = callsInARow($this, assistPerson('pro'));
        $a = $calls->begin('first invoice');
        // So little of December is left that nothing but the new month's money can pay it.
        assistSpend($a, 14.90);
        $calls->until('2026-12-31 23:50:20');
        $calls->end();
        $calls->until('2026-12-31 23:50:40');
        $b = $calls->begin('second invoice');
        $calls->until('2026-12-31 23:52:00');
        expect($calls->report($a)['ai']['reason'])->toBe('held');
        assistSpend($b, 0.06);

        $calls->until('2027-01-01 00:30:40');
        $calls->end();
        $calls->until('2027-01-01 00:33:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT)->and(reportCost($b))->toBe(ONE_REPORT)
            ->and($calls->left())->toBe(1500 - 8)->and($calls->failed)->toBe([]);
    });

    it('is made also when the recording of the call is deleted while it waits', function () {
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $recording = Fx::session($device->user, $device, ['status' => 'recording', 'workspace_id' => $device->workspace_id]);
        $a = $calls->begin('first invoice', ['recording_session_id' => $recording->id]);
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $calls->begin('second invoice');
        $calls->until('09:40:00');
        CaptureSession::query()->withoutGlobalScopes()->findOrFail($recording->id)->forceDelete();
        expect($calls->report($a)['ai']['reason'])->toBe('held');

        $calls->until('10:00:40');
        $calls->end();
        $calls->until('10:02:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT)->and($calls->failed)->toBe([]);
    });

    it('asks nothing and keeps nothing for a call that is deleted while its report waits', function () {
        $calls = callsInARow($this, assistPerson('pro'));
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $calls->begin('second invoice');
        $calls->until('09:40:00');
        $calls->api()->deleteJson("/api/assist/sessions/{$a}")->assertNoContent();

        $calls->until('10:00:40');
        $calls->end();
        $calls->until('11:30:00');
        $gone = AssistSession::query()->withoutGlobalScopes()->withTrashed()->findOrFail($a);
        expect($gone)->toMatchArray(['report' => null, 'report_status' => 'none'])->and($gone->trashed())->toBeTrue()
            ->and(askedFor($this->ai, 'first invoice'))->toBe(0)->and(reportCost($a))->toBe([0, 0.0, 0])->and($calls->jobs())->toBe(0)->and($calls->failed)->toBe([]);
    });

    it('comes at once while the next call goes over the server, which holds nothing', function () {
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
        $calls = callsInARow($this, assistPerson('pro'));
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $calls->begin('second invoice');
        $calls->until('09:32:00');

        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
    });
});

describe('one call after the other, all day', function () {
    it('gives each report its AI part while the call after the next one runs, at the latest', function (string $plan, bool $practice) {
        $device = assistPerson($plan);
        $calls = callsInARow($this, $device);
        $left = $calls->left($practice);
        $ids = [];
        // Calls of 5 minutes with 20 seconds between two, and the worker never looks in between: so no report finds the money free.
        foreach (range(1, $plan === 'free' ? 3 : 8) as $n) {
            $ids[$n] = $calls->begin("invoice {$n}0", $practice ? ['practice' => true] : []);
            // What the call may spend, what is free beside it and what was spent: never more than the month has.
            expect(assistSessionOf($ids[$n])->claimed_cents + $calls->left($practice) + 100 * (float) AssistUsage::query()->sum('cost_usd'))->toBeLessThanOrEqual($left);
            $calls->until(now()->addMinutes(2)->format('H:i:s'));
            if ($n > 1) {
                expect($calls->report($ids[$n - 1])['ai']['reason'])->toBe('held');
            }
            if ($n > 2) {
                expect($calls->report($ids[$n - 2])['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1], "the report of call {$n} less 2");
            }
            $calls->until(now()->addMinutes(3)->startOfMinute()->addSeconds(20)->format('H:i:s'));
            $calls->end();
            $calls->until(now()->addSeconds(20)->format('H:i:s'));
        }

        $calls->until(now()->addMinutes(3)->format('H:i:s'));
        foreach ($ids as $n => $id) {
            expect($calls->report($id)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(askedFor($this->ai, "invoice {$n}0"))->toBe(1)->and(reportCost($id))->toBe(ONE_REPORT);
        }
        expect($calls->failed)->toBe([])->and($calls->left($practice))->toBe($left - (int) ceil(3.77 * count($ids)));
    })->with(['Pro' => ['pro', false], 'Free, whose month is 25 cents' => ['free', false], 'practice after practice' => ['pro', true]]);

    /** A call begins while the report of the call before the last one still waits, with [$spent] US$ of the month gone; its tokens' cents. */
    function nextCallsMoney(object $test, float $spent): array
    {
        [$calls, $a] = waitingReport($test);
        assistSpend($a, $spent);
        $calls->until('09:40:20');
        $calls->end();
        $calls->until('09:40:40');
        $money = fn (TestResponse $answer): int => relayClaims($answer->json('relay.token'))['budget']['cents_left'];
        $start = $calls->api()->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['relay']])->assertCreated();
        $free = $calls->left();
        $test->travel(13)->minutes();

        return [$money($start), $free, $money($calls->api()->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()), $calls->left()];
    }

    it('leaves a report that waited for the call before no more than the call keeps, and only until its next token', function (float $spent, array $money) {
        expect(nextCallsMoney($this, $spent))->toBe($money);
    })->with([
        'enough for both' => [5.0, [993, 7, 1000, 0]],
        'just enough: 14 cents, and the report may cost 7' => [14.86, [7, 7, 14, 0]],
        'too little: the call keeps all' => [14.87, [13, 0, 13, 0]],
    ]);

    it('knows again what a report needs after the cache was emptied', function () {
        [$calls, $a] = waitingReport($this);
        expect(cache()->get(AssistReport::needs($a)))->toBe(7);
        cache()->flush();
        $calls->until('09:50:00');
        expect(cache()->get(AssistReport::needs($a)))->toBe(7)->and($calls->report($a)['ai']['reason'])->toBe('held');

        // Once it is made nothing is kept for it any more.
        $calls->end();
        $calls->until('09:52:00');
        $calls->begin('third invoice');
        expect($calls->report($a)['ai']['status'])->toBe('ready')->and(cache()->get(AssistReport::needs($a)))->toBeNull()->and($calls->left())->toBe(0);
    });

    it('starts and ends a call also when nobody can say which reports wait', function () {
        [$calls] = waitingReport($this);
        $failed = 0;
        DB::listen(function ($query) use (&$failed): void {
            if (str_contains($query->sql, 'not exists') && str_contains($query->sql, 'assist_usage')) {
                $failed++;
                throw new RuntimeException('The database is away.');
            }
        });
        $calls->end();
        $calls->begin('third invoice');
        $calls->end();
        expect($failed)->toBe(3);
    });
});

describe('a report is paid once and never lost', function () {
    /** A report that waits for the call that is on, and the calls it is of. */
    function waitingReport(object $test, ?Device $device = null): array
    {
        $calls = callsInARow($test, $device ?? assistPerson('pro'));
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:40');
        $calls->begin('second invoice');
        $calls->until('09:32:00');
        expect($calls->report($a)['ai']['reason'])->toBe('held');

        return [$calls, $a];
    }

    it('is made by one of two jobs that come at the same moment', function () {
        [$calls, $a] = waitingReport($this);
        $calls->until('09:40:30');
        $calls->end();
        // While the AI writes, another worker takes the job the call's end asked for, and the next look comes too.
        $ai = new class($a) implements AssistReportAi
        {
            /** @var list<string> the calls it was asked about, by what was said in them */
            public array $asked = [];

            public function __construct(private readonly string $id) {}

            public function promptText(array $input): string
            {
                return (string) json_encode($input);
            }

            public function write(array $input): array
            {
                $this->asked[] = str_contains((string) json_encode($input), 'first invoice') ? 'first' : 'second';
                if ($this->asked === ['first']) {
                    (new MakeAssistReportJob($this->id))->handle();
                    (new MakeAssistReportJob($this->id))->handle();
                }

                return ['data' => ['summary' => 'Written once.'], 'model' => 'claude-sonnet-5-5', 'tokens' => ['input' => 10000, 'cached' => 2000, 'written' => 1000, 'output' => 1500]];
            }
        };
        app()->instance(AssistReportAi::class, $ai);

        (new MakeAssistReportJob($a))->handle();
        expect($ai->asked)->toBe(['first'])->and($calls->report($a)['summary'])->toBe('Written once.')->and($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])
            ->and(reportCost($a))->toBe(ONE_REPORT);

        // The turn is given back: a late word of the relay makes it again, as ever.
        MakeAssistReportJob::stale(assistSessionOf($a));
        $calls->until('09:42:00');
        expect($ai->asked)->toBe(['first', 'first', 'second'])->and($calls->report($a)['ai']['runs'])->toBe(2)->and($calls->failed)->toBe([]);
    });

    it('goes on waiting when a worker dies over it', function () {
        [$calls, $a] = waitingReport($this);
        // The worker that looks at it is killed: the queue gives the job up, and says so.
        $calls->until('09:45:30');
        DB::table('jobs')->delete();
        $this->travel(1)->minutes();
        (new MakeAssistReportJob($a))->failed(new RuntimeException('killed'));
        expect(assistSessionOf($a)->report_status)->toBe('ready')->and($calls->report($a)['ai']['reason'])->toBe('held')->and($calls->jobs())->toBe(1);
    });

    it('asks again within a minute when the other call ends just while it looks', function () {
        [$calls, $a] = waitingReport($this);
        $calls->until('09:45:30');
        MakeAssistReportJob::stale(assistSessionOf($a));
        // It has found nothing free, and looks why: the other call is over by then, and whoever ended it found this job at work.
        $met = meanwhile('/^select \* from assist_sessions where .*user_id = \? .*order by started_at desc limit 1/', function () use ($calls): void {
            $calls->end();
            DB::table('jobs')->delete();
        });
        (new MakeAssistReportJob($a))->handle();
        expect($met())->toBe(1)->and($calls->report($a)['ai']['reason'])->toBe('held');

        $calls->until('09:47:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
    });

    it('waits a minute for a question that is being answered from the last of the money', function () {
        config(['assist.ask.max_output_tokens' => 20000]); // a question may cost 2 cents, and costs far less
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $a = $calls->begin('first invoice');
        assistSpend($a, 14.915);
        $calls->until('09:30:20');
        $calls->end();
        $calls->until('09:30:55');
        // 8.5 cents are left and the report may cost 7: its job comes while the AI answers the question.
        $ai = new class(fakeAssistAskAi(), $a) implements AssistAskAi
        {
            public function __construct(private readonly AssistAskAi $ai, private readonly string $id) {}

            public function promptText(array $input): string
            {
                return $this->ai->promptText($input);
            }

            public function ask(array $input): array
            {
                (new MakeAssistReportJob($this->id))->handle();

                return $this->ai->ask($input);
            }
        };
        app()->instance(AssistAskAi::class, $ai);
        $calls->api()->postJson("/api/assist/sessions/{$a}/ask", ['question' => 'When?'])->assertOk();

        expect($calls->report($a)['ai']['reason'])->toBe('held')->and(reportPage($this, $device, $a))->toContain(IS_BEING_MADE)->not->toContain(HELD_BY_CALL);
        $calls->until('09:32:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
    });

    it('goes on waiting when a late word of the relay made it again and that job was lost', function () {
        [$calls, $a] = waitingReport($this);
        $calls->until('09:45:30');
        MakeAssistReportJob::stale(assistSessionOf($a));
        DB::table('jobs')->delete();
        $calls->until('09:55:30');
        expect(assistSessionOf($a)->report_status)->toBe('ready')->and($calls->report($a)['ai']['reason'])->toBe('held')->and($calls->jobs())->toBe(1);
    });

    it('does not stand in the way of a call\'s end when a report that waits cannot be read', function () {
        [$calls, $a] = waitingReport($this);
        DB::table('assist_sessions')->where('id', $a)->update(['report' => 'not what this server wrote']);
        $b = $calls->on;
        $calls->until('09:40:30');
        $calls->end();
        $calls->until('09:42:00');
        expect($calls->report($b)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1]);
    });

    it('says what is in the way now, when that changes: the AI rests, and then another call is on', function () {
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        AiRest::refused(AiRest::NO_CREDIT);
        $calls->end();
        $calls->until('09:32:00');
        expect($calls->report($a)['ai']['reason'])->toBe('resting');
        // The AI is back, and at the hourly look a call is on.
        $calls->until('10:20:00');
        $calls->begin('second invoice');
        $calls->until('10:33:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held'])->and(reportPage($this, $device, $a))->toContain(HELD_BY_CALL);

        // The AI rests again when that call is over: it is not said to be on its way then.
        $calls->until('10:40:30');
        AiRest::refused(AiRest::NO_CREDIT);
        $calls->end();
        $calls->until('10:42:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'resting'])->and(reportPage($this, $device, $a))->toContain(AiRest::REPORT)->not->toContain(IS_BEING_MADE);

        $calls->until('11:45:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
        $calls->until('13:00:00');
        expect($this->ai->inputs)->toHaveCount(2)->and($calls->jobs())->toBe(0)->and($calls->failed)->toBe([]);
    });

    it('says that it is on its way as soon as the other call is over', function () {
        $device = assistPerson('pro');
        [$calls, $a] = waitingReport($this, $device);
        $html = fn (): string => (string) $this->actingAs($device->user->fresh(), 'web')->get(AssistReportPage::getUrl(['session' => $a], panel: 'app'))->assertOk()->getContent();
        expect($html())->toContain(HELD_BY_CALL)->toContain('wire:poll.60s')->not->toContain('wire:poll.5s')->not->toContain(IS_BEING_MADE);

        $calls->until('09:40:30');
        $calls->end();
        expect($html())->toContain(IS_BEING_MADE)->toContain('wire:poll.5s')->not->toContain(HELD_BY_CALL)->not->toContain('Try again');
        // A practice holds nothing of a call's money.
        $calls->begin('a practice', ['practice' => true]);
        expect($html())->toContain(IS_BEING_MADE)->not->toContain(HELD_BY_CALL);
        $calls->until('09:42:00');
        expect($html())->toContain('They asked about your notice period')->not->toContain('wire:poll')->not->toContain(IS_BEING_MADE);
    });

    it('stops waiting when the call is two weeks old, says that the AI could not, and the button makes it', function () {
        // The AI itself answers nothing for weeks: the one thing that can take so long.
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $a = $calls->begin('first invoice');
        $calls->until('09:30:20');
        AiRest::refused(AiRest::NO_CREDIT);
        $calls->end();
        $calls->until('09:32:00');
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'resting']);

        $this->travelTo(Carbon::parse('2026-12-29 09:31:00', 'UTC'));
        AiRest::refused(AiRest::NO_CREDIT);
        $calls->worker();
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'failed', 'reason' => 'unavailable', 'runs' => 0])->and($calls->jobs())->toBe(0)
            ->and(reportPage($this, $device, $a))->toContain(AI_COULD_NOT)->toContain('Try again')->not->toContain('comes later by itself');

        $this->travel(AiRest::PAUSE_SECONDS + 1)->seconds();
        $this->actingAs($device->user->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $a])->callAction('again')->assertHasNoActionErrors();
        $calls->worker();
        expect($calls->report($a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and(reportCost($a))->toBe(ONE_REPORT);
    });
});

describe('the button that makes a report again', function () {
    beforeEach(function () {
        $this->device = assistPerson('pro');
        $this->calls = callsInARow($this, $this->device);
        $this->a = $this->calls->begin('first invoice');
        $this->open = function () {
            $this->actingAs($this->device->user->fresh(), 'web');

            return Livewire::test(AssistReportPage::class, ['session' => $this->a]);
        };
        $this->press = fn () => ($this->open)()->callAction('again');
    });

    it('says the true reason while it cannot, and makes it once in the next month', function () {
        assistSpend($this->a, 14.96);
        $this->calls->until('09:30:20');
        $this->calls->end();
        $this->calls->until('09:32:00');
        expect(reportPage($this, $this->device, $this->a))->toContain(REALLY_USED_UP)->toContain('Try again');

        ($this->press)()->assertNotified("This month's Live Assist allowance is used up.");
        expect(assistSessionOf($this->a)->report_status)->toBe('ready')->and($this->calls->jobs())->toBe(0);

        // The new month has its own money. The page says that it is being made, and then shows it.
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        ($this->press)()->assertHasNoActionErrors()->assertNotNotified();
        expect(reportPage($this, $this->device, $this->a))->toContain(IS_BEING_MADE)->not->toContain('Try again')->not->toContain(REALLY_USED_UP)->and($this->calls->jobs())->toBe(1);
        // Another page of it, open since before, has no button any more either: one report.
        ($this->open)()->assertActionHidden('again');
        $this->calls->until('09:02:00');
        expect($this->calls->report($this->a)['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and($this->ai->inputs)->toHaveCount(1)->and(reportCost($this->a))->toBe(ONE_REPORT)
            ->and(reportPage($this, $this->device, $this->a))->toContain('They asked about your notice period')->not->toContain('Try again');
    });

    it('asks once when it is pressed on two pages at the same moment', function () {
        assistSpend($this->a, 14.96);
        $this->calls->until('09:30:20');
        $this->calls->end();
        $this->calls->until('09:32:00');
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        // Both pages have read the report before either of them asks.
        [$one, $two] = [assistSessionOf($this->a), assistSessionOf($this->a)];
        MakeAssistReportJob::again($one);
        MakeAssistReportJob::again($two);
        expect($this->calls->jobs())->toBe(1);
    });

    it('is there too when nobody asked any more and the call is two weeks old', function () {
        $this->calls->until('09:30:20');
        AiRest::refused(AiRest::NO_CREDIT);
        $this->calls->end();
        $this->calls->until('09:32:00');
        // The job that would ask again is lost, whatever took it.
        DB::table('jobs')->delete();
        expect(reportPage($this, $this->device, $this->a))->toContain('comes later by itself')->not->toContain('Try again');
        $this->travel(14)->days();
        expect(reportPage($this, $this->device, $this->a))->toContain(AI_COULD_NOT)->toContain('Try again')->not->toContain('comes later by itself');
        ($this->press)()->assertHasNoActionErrors();
        expect($this->calls->jobs())->toBe(1);
    });

    it('does not make one of an old call wait for a call that is on: it says so', function () {
        assistSpend($this->a, 14.96);
        $this->calls->until('09:30:20');
        $this->calls->end();
        $this->calls->until('09:32:00');
        $this->travelTo(Carbon::parse('2027-01-05 09:00:00', 'UTC'));
        $this->calls->begin('second invoice');

        ($this->press)()->assertNotified('A call is running now. Try again when it is over.');
        expect($this->calls->report($this->a)['ai']['reason'])->toBe('budget')->and($this->calls->jobs())->toBe(0);
    });

    it('is there for a report that could not be made at all, and for one the AI could not write, but not without a use', function () {
        $this->calls->until('09:30:20');
        $this->calls->end();
        $session = assistSessionOf($this->a);
        $session->forceFill(['report_status' => 'failed', 'report' => null])->save();
        expect(reportPage($this, $this->device, $this->a))->toContain('The report could not be made.')->toContain('Try again');
        ($this->press)()->assertHasNoActionErrors();
        $fails = fakeAssistReportAi(fails: new AssistReportFailed(ClaudeAssistReportAi::UNAVAILABLE, unknownCost: true));
        $this->calls->until('09:32:00');
        expect($this->calls->report($this->a)['ai'])->toMatchArray(['status' => 'failed', 'reason' => 'unavailable', 'runs' => 1])
            ->and(reportPage($this, $this->device, $this->a))->toContain(AI_COULD_NOT)->toContain('Try again');

        // Three times paid and never an answer: no fourth.
        foreach ([2, 3] as $run) {
            ($this->press)()->assertHasNoActionErrors();
            $this->calls->until(now()->addMinutes(2)->format('H:i:s'));
            expect($this->calls->report($this->a)['ai']['runs'])->toBe($run);
        }
        expect($fails->inputs)->toHaveCount(3)->and(reportPage($this, $this->device, $this->a))->toContain(AI_COULD_NOT)->not->toContain('Try again');
        ($this->open)()->assertActionHidden('again');
    });

    it('makes a report that could not be made at all also without the AI\'s part', function () {
        assistSpend($this->a, 14.96);
        $this->calls->until('09:30:20');
        $this->calls->end();
        assistSessionOf($this->a)->forceFill(['report_status' => 'failed', 'report' => null])->save();

        ($this->press)()->assertHasNoActionErrors()->assertNotNotified();
        $this->calls->until('09:31:00');
        expect($this->calls->report($this->a)['qa'])->toHaveCount(1)->and($this->calls->report($this->a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'budget'])->and($this->ai->inputs)->toBe([]);
    });

    it('is not there for somebody who may only read', function () {
        $owner = assistPerson('pro');
        $viewer = Fx::user();
        $team = Workspace::query()->findOrFail($owner->workspace_id);
        app(Workspaces::class)->addMember($team, $viewer, WorkspaceRole::Viewer);
        app(Workspaces::class)->switchTo($viewer, $team);
        app(InterfaceFlags::class)->set('live_assist', false, 0, [], [$viewer->id]);
        $session = assistSessionOf($this->a);
        $session->forceFill(['workspace_id' => $team->id, 'user_id' => $viewer->id, 'status' => 'ended', 'ended_at' => now(), 'report_status' => 'failed'])->save();

        $this->actingAs($viewer->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertSee('The report could not be made.')->assertDontSee('Try again')->assertActionHidden('again');
    });

    it('is not there when nothing was said', function () {
        $this->calls->until('09:30:20');
        $this->calls->end();
        assistSessionOf($this->a)->turns()->where('channel', 'me')->delete();
        $this->calls->until('09:32:00');
        expect($this->calls->report($this->a)['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'nothing_said'])
            ->and(reportPage($this, $this->device, $this->a))->toContain('Nothing you said was heard')->not->toContain('Try again');
    });
});

describe('a question about a call while another one runs', function () {
    beforeEach(function () {
        $this->asked = fakeAssistAskAi();
        $this->device = assistPerson('pro');
        $this->calls = callsInARow($this, $this->device);
    });

    it('says that a call is running, and answers when it is over', function (bool $practice, string $sentence, string $urdu) {
        $with = $practice ? ['practice' => true] : [];
        $a = $this->calls->begin('first invoice', $with);
        $this->calls->until('09:10:20');
        $this->calls->end();
        $this->calls->until('09:12:00');
        $this->calls->begin('second invoice', $with);
        $this->calls->until('09:13:00');

        $this->calls->api()->postJson("/api/assist/sessions/{$a}/ask", ['question' => 'When?'])->assertStatus(402)
            ->assertExactJson(['message' => $sentence, 'code' => 'budget_exhausted', 'fallback' => 'none', 'reason' => 'held']);
        $this->actingAs($this->device->user->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $a])->callAction('ask', ['question' => 'When?'])->assertNotified($sentence);
        app()->setLocale('ur');
        Livewire::test(AssistReportPage::class, ['session' => $a])->callAction('ask', ['question' => 'When?'])->assertNotified($urdu);
        app()->setLocale('en');
        expect($this->asked->inputs)->toBe([])->and(AssistUsage::query()->where('kind', 'ask')->count())->toBe(0);

        $this->calls->end();
        $this->calls->api()->postJson("/api/assist/sessions/{$a}/ask", ['question' => 'When?'])->assertOk()->assertJsonPath('answer', 'They expect 300,000 rupees.');
    })->with([
        'a call' => [false, 'A call is running now. Try again when it is over.', 'ایک کال ابھی جاری ہے۔ اس کے ختم ہونے پر دوبارہ کوشش کریں۔'],
        'a practice' => [true, 'A practice is running now. Try again when it is over.', 'ایک مشق ابھی جاری ہے۔ اس کے ختم ہونے پر دوبارہ کوشش کریں۔'],
    ]);

    it('says used up when it is, with a call on or without', function (bool $on) {
        config(['assist.ask.max_output_tokens' => 20000]); // a question may cost 2 cents
        $a = $this->calls->begin('first invoice');
        assistSpend($a, 14.99);
        $this->calls->until('09:10:20');
        $this->calls->end();
        if ($on) {
            $this->calls->begin('second invoice');
        }

        $this->calls->api()->postJson("/api/assist/sessions/{$a}/ask", ['question' => 'When?'])->assertStatus(402)
            ->assertExactJson(['message' => "This month's Live Assist allowance is used up.", 'code' => 'budget_exhausted', 'fallback' => 'none']);
    })->with(['a call is on' => true, 'none is' => false]);

    it('does not call it a running call when other questions on their way have the last of the money', function () {
        config(['assist.ask.max_output_tokens' => 20000]);
        $a = $this->calls->begin('first invoice');
        assistSpend($a, 14.97);
        $this->calls->until('09:10:20');
        $this->calls->end();
        // While the first is being answered, a second comes: 3 cents left, and each may cost 2.
        $ai = new class($a) implements AssistAskAi
        {
            /** @var array<string, mixed>|null */
            public ?array $second = null;

            public function __construct(private readonly string $id) {}

            public function promptText(array $input): string
            {
                return (string) json_encode($input);
            }

            public function ask(array $input): array
            {
                try {
                    app(AssistAsk::class)->ask(assistSessionOf($this->id), 'And the second?');
                } catch (ApiError $e) {
                    $this->second = [$e->getMessage(), $e->extra()];
                }

                return ['data' => ['answer' => 'On Friday.', 'lines' => [2]], 'model' => 'claude-haiku-5-5', 'tokens' => ['input' => 2000, 'cached' => 0, 'written' => 0, 'output' => 100]];
            }
        };
        app()->instance(AssistAskAi::class, $ai);

        $this->calls->api()->postJson("/api/assist/sessions/{$a}/ask", ['question' => 'When?'])->assertOk();
        expect($ai->second)->toBe(["This month's Live Assist allowance is used up.", ['fallback' => 'none']]);
    });
});

it('reads in Urdu', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    foreach ([false, true] as $practice) {
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00', 'UTC'));
        $device = assistPerson('pro');
        $calls = callsInARow($this, $device);
        $a = $calls->begin('first invoice', $practice ? ['practice' => true] : []);
        $calls->until('09:10:20');
        $calls->end();
        $calls->begin('second invoice', $practice ? ['practice' => true] : []);
        $calls->until('09:12:00');

        expect(reportPage($this, $device, $a, 'ur'))->not->toContain('When it is over')->toContain($practice
            ? 'ایک مشق ابھی جاری ہے۔ جب وہ ختم ہوگی تو AI اس رپورٹ میں اپنا حصہ خود شامل کر دے گا۔ باقی نیچے ہے۔'
            : 'ایک کال ابھی جاری ہے۔ جب وہ ختم ہوگی تو AI اس رپورٹ میں اپنا حصہ خود شامل کر دے گا۔ باقی نیچے ہے۔');
    }
});
