<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\Device;
use App\Models\LiveTokenAnswer;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\LiveTokenAnswers;
use App\Services\Usage\SttGrants;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * Release-day monitoring (since 2.0.0-ca): each answer to a live session's key, given or the reason it was refused, with
 * the app and version that asked and no person (App\Services\Usage\LiveTokenAnswers), shown read-only in Admin ›
 * Settings › Monthly limit and in docs/runbooks/RELEASE_DAY_COSTS.md.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-account-key-1234567890');
    Http::fake([
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:lt-key']),
    ]);
});

/** A key of [$useCase] for the signed-in device, from app version [$version] ([$all]: an app that reports every session). */
function ltaAsk(object $test, string $useCase = 'dictation', ?string $version = '2.3.0', bool $all = false): TestResponse
{
    $headers = $version === null ? [] : ['X-App-Version' => $version];
    $body = $useCase === 'translate' ? ['mode' => 'game', 'target_language' => 'en'] : ['use_case' => $useCase];
    if ($useCase === 'live_captions') {
        $body['session_id'] = $test->openSession();
    }

    return $test->postJson($useCase === 'translate' ? '/api/live-translate/token' : '/api/stt/token', [...$body, ...($all ? ['reports_all' => true] : [])], $headers);
}

/** An answer [$minutes] ago, as the log keeps it. */
function ltaRow(string $outcome, int $minutes = 1, string $account = 'acc-1', bool $paid = false, string $platform = 'android', ?string $version = '2.2.0'): void
{
    LiveTokenAnswer::query()->create(['answered_at' => now()->subMinutes($minutes), 'kind' => 'captions', 'outcome' => $outcome, 'platform' => $platform,
        'app_version' => $version, 'account' => $account, 'paid' => $paid]);
}

describe('what is noted', function () {
    it('notes each key given with its kind, the app and version that asked, and no person, device or words', function () {
        ltaAsk($this, 'dictation')->assertOk();
        ltaAsk($this, 'live_captions', '2.3.1')->assertOk();
        ltaAsk($this, 'translate')->assertOk();

        $rows = LiveTokenAnswer::query()->orderBy('id')->get();
        expect($rows->pluck('kind')->all())->toBe(['dictation', 'captions', 'translate'])
            ->and($rows->pluck('outcome')->unique()->all())->toBe([LiveTokenAnswers::GRANTED])
            ->and($rows->pluck('platform')->unique()->all())->toBe(['android'])
            ->and($rows->pluck('app_version')->all())->toBe(['2.3.0', '2.3.1', '2.3.0'])
            ->and($rows->pluck('paid')->unique()->all())->toBe([false])
            // One account, the same keyed hash each time, which is not its id.
            ->and($rows->pluck('account')->unique()->all())->toHaveCount(1)
            ->and($rows[0]->account)->toHaveLength(16)->not->toBe((string) $this->device->user_id);
        $person = $this->device->user;
        $kept = json_encode(LiveTokenAnswer::query()->get()->toArray());
        expect($kept)->not->toContain($person->email)->not->toContain((string) $this->device->id)->not->toContain($person->name);
        expect(Schema::getColumnListing('live_token_answers'))->toEqualCanonicalizing(['id', 'answered_at', 'kind', 'outcome', 'platform', 'app_version', 'account', 'paid']);
    });

    it('takes the device\'s version when the app sends none, and notes a paid plan', function () {
        Device::query()->whereKey($this->device->id)->update(['app_version' => '2.2.0']);
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::query()->where('key', 'pro')->value('id')]);

        ltaAsk($this, 'dictation', null)->assertOk();

        expect(LiveTokenAnswer::query()->sole())->app_version->toBe('2.2.0')->paid->toBeTrue();
    });

    it('notes an app asked to update while the server wants every session reported, and gives the app that reports them its key', function () {
        app(SettingsRepository::class)->set(SttGrants::REPORTS_SETTING, true);

        ltaAsk($this, 'live_captions', '2.2.0')->assertStatus(403)->assertJsonPath('code', 'not_allowed');
        ltaAsk($this, 'dictation', '2.2.0')->assertStatus(403);
        ltaAsk($this, 'translate', '2.2.0')->assertStatus(403);
        ltaAsk($this, 'dictation', '2.3.0', all: true)->assertOk();

        expect(LiveTokenAnswer::query()->orderBy('id')->get()->map(fn (LiveTokenAnswer $a): string => "{$a->kind} {$a->outcome} {$a->app_version}")->all())->toBe([
            'captions reports_all 2.2.0', 'dictation reports_all 2.2.0', 'translate reports_all 2.2.0', 'dictation granted 2.3.0',
        ]);
    });

    it('tells the hourly limit apart from too many sessions open, though both answer live_sessions_open', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set(SttGrants::HOUR_SETTING_FREE, SttGrants::MIN_HOUR);
        foreach (range(1, SttGrants::MIN_HOUR) as $_) {
            $id = ltaAsk($this, 'dictation', all: true)->assertOk()->json('grant_id');
            $this->postJson('/api/usage', ['report_id' => 'rep-'.bin2hex(random_bytes(6)), 'use_case' => 'dictation', 'provider' => 'assemblyai',
                'streamed_ms' => 0, 'channels' => 1, 'grant_id' => $id])->assertCreated();
        }
        ltaAsk($this, 'dictation', all: true)->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');
        expect(LiveTokenAnswer::query()->latest('id')->value('outcome'))->toBe(LiveTokenAnswers::HOURLY);

        // Another person, one live session at a time: a second kind while the first has no report yet.
        $this->travel(2)->hours();
        app(SettingsRepository::class)->set(SttGrants::SETTING, SttGrants::MIN_OPEN);
        [, $other] = $this->enroll(platform: 'windows');
        $this->asToken($other);
        ltaAsk($this, 'dictation', '1.7.0', all: true)->assertOk();
        ltaAsk($this, 'translate', '1.7.0', all: true)->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');
        expect(LiveTokenAnswer::query()->latest('id')->first())->outcome->toBe(LiveTokenAnswers::OPEN)->platform->toBe('windows');
    });

    it('reads the other refusals from their code, and keeps no line for captions the server has turned off', function () {
        $answers = app(LiveTokenAnswers::class);
        $request = Request::create('/api/stt/token', 'POST');
        $refusal = fn (int $status, string $code): JsonResponse => new JsonResponse(['message' => 'x', 'code' => $code], $status);

        expect($answers->outcome($request, $refusal(403, 'budget_exceeded')))->toBe(LiveTokenAnswers::MONTHLY)
            ->and($answers->outcome($request, $refusal(403, 'limit_reached')))->toBe(LiveTokenAnswers::MONTHLY)
            ->and($answers->outcome($request, $refusal(402, 'budget_exhausted')))->toBe(LiveTokenAnswers::MONTHLY)
            ->and($answers->outcome($request, $refusal(429, 'streaming_busy')))->toBe(LiveTokenAnswers::BUSY)
            ->and($answers->outcome($request, $refusal(429, 'engines_full')))->toBe(LiveTokenAnswers::BUSY)
            // Free asking for live captions or dictation (2.0.0-ch).
            ->and($answers->outcome($request, $refusal(403, 'feature_not_in_plan')))->toBe(LiveTokenAnswers::PLAN)
            // A permission the person lacks answers not_allowed too: only the reports check names reports_all.
            ->and($answers->outcome($request, $refusal(403, 'not_allowed')))->toBe(LiveTokenAnswers::OTHER)
            ->and($answers->outcome($request, $refusal(422, 'validation_failed')))->toBe(LiveTokenAnswers::OTHER)
            ->and($answers->outcome($request, new JsonResponse(['provider' => null, 'mode' => 'off'])))->toBeNull();

        app(SettingsRepository::class)->set('captions.channels', 'off');
        ltaAsk($this, 'live_captions')->assertOk()->assertJsonPath('mode', 'off');
        expect(LiveTokenAnswer::query()->count())->toBe(0);
    });

    it('never changes the answer when the note cannot be kept, and reports why', function () {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->level.' '.$event->message;
        });
        Schema::drop('live_token_answers');

        ltaAsk($this, 'dictation')->assertOk()->assertJsonStructure(['grant_id']);
        expect(implode("\n", $logged))->toMatch('/^error .*(no such table: |Table \'\w+\.)live_token_answers\b/m');
    });

    it('keeps answers 7 days', function () {
        ltaRow(LiveTokenAnswers::GRANTED, minutes: 7 * 24 * 60 + 1);
        ltaRow(LiveTokenAnswers::GRANTED, minutes: 6 * 24 * 60);

        $this->artisan('model:prune', ['--model' => [LiveTokenAnswer::class]])->assertSuccessful();

        expect(LiveTokenAnswer::query()->count())->toBe(1);
    });
});

describe('the numbers', function () {
    it('counts the last hour and the last 24 hours by outcome, and the accounts and paying accounts refused', function () {
        ltaRow(LiveTokenAnswers::GRANTED, 5);
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 10, 'acc-1', paid: true);
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 20, 'acc-1', paid: true);
        ltaRow(LiveTokenAnswers::HOURLY, 30, 'acc-2');
        ltaRow(LiveTokenAnswers::MONTHLY, 120, 'acc-3', paid: true);
        ltaRow(LiveTokenAnswers::GRANTED, 23 * 60);
        ltaRow(LiveTokenAnswers::OPEN, 25 * 60, 'acc-4');

        $summary = app(LiveTokenAnswers::class)->summary();

        expect($summary['hour'])->toMatchArray(['refused' => 3, 'accounts' => 2, 'paid_accounts' => 1])
            ->and($summary['hour']['answers'])->toMatchArray(['granted' => 1, 'reports_all' => 2, 'hourly' => 1, 'monthly' => 0, 'open' => 0])
            ->and($summary['day'])->toMatchArray(['refused' => 4, 'accounts' => 3, 'paid_accounts' => 2])
            ->and($summary['day']['answers'])->toMatchArray(['granted' => 2, 'monthly' => 1, 'open' => 0])
            ->and($summary['alert'])->toBe(['paid_accounts' => 1, 'minutes' => 30, 'over' => 5, 'raised' => false]);
    });

    it('raises the alert past 5 paying accounts asked to update within 30 minutes', function () {
        foreach (range(1, 5) as $n) {
            ltaRow(LiveTokenAnswers::REPORTS_ALL, 10, "paid-{$n}", paid: true);
        }
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 10, 'free-1');
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 40, 'paid-old', paid: true);
        expect(app(LiveTokenAnswers::class)->summary()['alert']['raised'])->toBeFalse();

        ltaRow(LiveTokenAnswers::REPORTS_ALL, 29, 'paid-6', paid: true);
        expect(app(LiveTokenAnswers::class)->summary()['alert'])->toMatchArray(['paid_accounts' => 6, 'raised' => true]);
    });

    it('breaks the last 24 hours down by app and version, the busiest first', function () {
        ltaRow(LiveTokenAnswers::GRANTED, 5, platform: 'windows', version: '1.7.0');
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 5, platform: 'android', version: '2.2.0');
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 6, platform: 'android', version: '2.2.0');
        ltaRow(LiveTokenAnswers::GRANTED, 7, platform: 'android', version: '2.2.0');
        ltaRow(LiveTokenAnswers::GRANTED, 8, platform: 'macos', version: null);
        ltaRow(LiveTokenAnswers::GRANTED, 25 * 60, platform: 'android', version: '2.1.0');

        $apps = app(LiveTokenAnswers::class)->summary()['apps'];

        expect(array_map(fn (array $a): string => "{$a['platform']} {$a['version']} {$a['total']}", $apps))->toBe(['android 2.2.0 3', 'macos  1', 'windows 1.7.0 1'])
            ->and($apps[0]['answers'])->toMatchArray(['granted' => 1, 'reports_all' => 2]);
    });
});

describe('Admin › Settings › Monthly limit', function () {
    beforeEach(function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        WebProof::remember();
        Filament::setCurrentPanel('app');
    });

    it('shows the counts read-only, with the apps and versions, and the alert once it is raised', function () {
        ltaRow(LiveTokenAnswers::GRANTED, 5, platform: 'windows', version: '1.7.0');
        ltaRow(LiveTokenAnswers::REPORTS_ALL, 5, 'acc-1', paid: true, platform: 'android', version: '2.2.0');

        Livewire::test(Settings::class)->set('activeTab', 'storage')
            ->assertSee('Live sessions given and refused')->assertSee('Update needed')->assertSee('Paying accounts refused')
            ->assertSee('By app and version, last 24 hours')->assertSee('Android')->assertSee('2.2.0')->assertSee('Windows')->assertSee('1.7.0')
            ->assertSeeHtml('data-count="hour-reports_all">1<')->assertSeeHtml('data-count="day-paid-accounts">1<')
            ->assertDontSeeHtml('data-live-token-alert');

        foreach (range(2, 7) as $n) {
            ltaRow(LiveTokenAnswers::REPORTS_ALL, 5, "acc-{$n}", paid: true);
        }
        Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSeeHtml('data-live-token-alert')
            ->assertSee('7 paying accounts were asked to update in the last 30 minutes (more than 5).');
    });

    it('counts refusals for the plan in their own row, in English and Urdu, never as Other', function () {
        ltaRow(LiveTokenAnswers::PLAN, 5, 'free-1');
        ltaRow(LiveTokenAnswers::PLAN, 6, 'free-2');

        Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('Not in the plan')
            ->assertSeeHtml('data-count="hour-plan">2<')->assertSeeHtml('data-count="day-refused">2<')
            ->assertSeeHtml('data-count="hour-other">0<')->assertSeeHtml('data-count="plan">2<');

        app()->setLocale('ur');
        Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('پلان میں شامل نہیں');
    });

    it('says so when no app asked in the last 24 hours, and reads in Urdu', function () {
        Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('No app asked for a live session in the last 24 hours.');

        app()->setLocale('ur');
        Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('دیے گئے اور رد ہونے والے لائیو سیشن')->assertSee('پچھلے 24 گھنٹے')
            ->assertSee('پچھلے 24 گھنٹوں میں کسی ایپ نے لائیو سیشن نہیں مانگا۔');
    });
});
