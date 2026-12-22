<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Filament\Pages\Activity;
use App\Models\CaptureSession;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\SettingsRepository;
use Illuminate\Notifications\DatabaseNotification;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class, AdminTestHelpers::class);

/* The activity centre (B18): what makes a notification, the device API and the console bell. */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->owner = User::query()->findOrFail($this->device->user_id);
    $this->owner->notifications()->delete(); // the pairing above already made one
});

function kinds(User $user): array
{
    return $user->notifications()->oldest()->get()->map(fn (DatabaseNotification $n): ?string => ActivityFeed::kindOf($n))->all();
}

function usageRow(object $test, int $ms): void
{
    UsageLedgerEntry::query()->create([
        'user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'source' => 'device',
        'report_id' => 'r-'.bin2hex(random_bytes(6)), 'use_case' => 'live_captions', 'provider' => 'assemblyai',
        'duration_ms' => $ms, 'channels' => 1, 'billed_ms' => $ms, 'unit_price_usd' => 0.45, 'cost_usd' => 0.01,
        'billable' => true, 'occurred_at' => now(),
    ]);
}

describe('what makes a notification', function () {
    it('tells when a final transcript is ready or failed, not for live or other versions', function () {
        $session = CaptureSession::factory()->create(['user_id' => $this->owner->id, 'title' => 'Acme kickoff']);
        $final = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Processing]);
        $session->transcripts()->create(['kind' => TranscriptKind::Live, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'text' => 'x']);
        $session->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Completed, 'text' => 'x']);
        expect(kinds($this->owner))->toBe([]);

        $final->update(['status' => TranscriptStatus::Completed, 'text' => 'done']);
        $final->update(['text' => 'edited']);
        $other = CaptureSession::factory()->create(['user_id' => $this->owner->id]);
        // Made with the person's own key, so no other engine takes it over: they hear of it at once.
        $other->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Failed, 'error_code' => 'provider_rejected',
            'error' => 'The speech provider could not transcribe this recording: Groq Whisper refused the audio.', 'meta' => ['own_key' => true]]);

        expect(kinds($this->owner))->toEqualCanonicalizing(['transcript_ready', 'transcript_failed']);
        $ready = ActivityFeed::payload($this->owner->notifications()->get()->first(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === 'transcript_ready'));
        expect($ready)->toMatchArray(['title' => 'Transcript ready', 'body' => 'Acme kickoff', 'session_id' => $session->id, 'read' => false]);
        $failed = $this->owner->notifications()->get()->first(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === 'transcript_failed');
        // The reason in plain words, never the engine's own text, which names it (D-131).
        expect(ActivityFeed::payload($failed)['body'])->toBe($other->displayTitle().': The speech engines could not transcribe it this time. Your audio is safe: try again.')
            ->not->toContain('Groq')->not->toContain('Whisper');
    });

    it('tells when an upload failed and when a device was paired', function () {
        $session = $this->makeReadySession($this->device, Fixtures::audio(2000), ['title' => 'Late upload']);
        $session->recordings()->first()->update(['upload_status' => UploadStatus::Failed]);
        $this->enroll($this->owner, platform: 'android');

        expect(kinds($this->owner))->toEqualCanonicalizing(['upload_failed', 'device_paired']);
        $paired = $this->owner->notifications()->get()->first(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === 'device_paired');
        expect($paired->data['title'])->toEndWith('signed in');
    });

    it('warns at the monthly threshold and when the limit is reached, once each per month', function () {
        app(SettingsRepository::class)->set('budget.monthly_minutes', 10);
        usageRow($this, 60_000 * 5);
        expect(kinds($this->owner))->toBe([]);
        usageRow($this, 60_000 * 4);
        usageRow($this, 60_000 * 0 + 1_000);
        usageRow($this, 60_000 * 2);
        usageRow($this, 60_000);

        expect(kinds($this->owner))->toEqualCanonicalizing(['budget_warn', 'budget_reached']);
    });

    it('stays quiet about recordings in the undo bin', function () {
        $session = CaptureSession::factory()->create(['user_id' => $this->owner->id]);
        $final = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Processing]);
        $session->delete();
        $final->update(['status' => TranscriptStatus::Completed]);

        expect(kinds($this->owner))->toBe([]);
    });
});

describe('the device API', function () {
    beforeEach(function () {
        $session = CaptureSession::factory()->create(['user_id' => $this->owner->id, 'title' => 'One']);
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'text' => 'x']);
        $this->travel(1)->seconds();
        $second = CaptureSession::factory()->create(['user_id' => $this->owner->id, 'title' => 'Two']);
        $second->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'text' => 'x']);
        app(ActivityFeed::class)->post(User::factory()->create(), 'device_paired', 'Someone else', 'x', null, 'heroicon-o-bell');
    });

    it('lists the owner\'s notifications newest first with the unread count', function () {
        $answer = $this->getJson('/api/activity')->assertOk();

        expect(array_column($answer->json('data'), 'body'))->toBe(['Two', 'One'])
            ->and($answer->json('unread_count'))->toBe(2)
            ->and($answer->json('data.0'))->toHaveKeys(['id', 'kind', 'title', 'body', 'session_id', 'read', 'at']);
        expect($this->getJson('/api/activity?limit=1')->json('data'))->toHaveCount(1);
    });

    it('marks some or all as read, never another owner\'s', function () {
        $first = $this->getJson('/api/activity')->json('data.1.id');
        $this->postJson('/api/activity/read', ['ids' => [$first]])->assertOk()->assertExactJson(['unread_count' => 1]);
        $this->postJson('/api/activity/read')->assertOk()->assertExactJson(['unread_count' => 0]);
        expect(DatabaseNotification::query()->whereNull('read_at')->count())->toBe(1);
        $this->postJson('/api/activity/read', ['ids' => ['not-a-uuid']])->assertStatus(422);
    });
});

describe('the console bell', function () {
    it('stores a Filament notification that opens the recording', function () {
        $admin = $this->signInAsAdmin();
        $session = CaptureSession::factory()->create(['user_id' => $admin->id, 'title' => 'Acme kickoff']);
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'text' => 'x']);

        $data = $admin->notifications()->sole()->data;
        expect($data['format'])->toBe('filament')->and($data['title'])->toBe('Transcript ready')
            ->and($data['actions'][0]['url'])->toContain($session->id);
        expect(Filament\Facades\Filament::getPanel('app')->hasDatabaseNotifications())->toBeTrue();
    });

    it('forgets old notifications', function () {
        app(ActivityFeed::class)->post($this->owner, 'device_paired', 'Old read', 'x', null, 'heroicon-o-bell');
        app(ActivityFeed::class)->post($this->owner, 'device_paired', 'Old unread', 'x', null, 'heroicon-o-bell');
        app(ActivityFeed::class)->post($this->owner, 'device_paired', 'Fresh', 'x', null, 'heroicon-o-bell');
        DatabaseNotification::query()->where('data', 'like', '%Old read%')->update(['created_at' => now()->subDays(91), 'read_at' => now()->subDays(90)]);
        DatabaseNotification::query()->where('data', 'like', '%Old unread%')->update(['created_at' => now()->subDays(181)]);

        expect(ActivityFeed::prune())->toBe(2)->and($this->owner->notifications()->sole()->data['title'])->toBe('Fresh');
    });
});

describe('the Activity page', function () {
    it('lets a line that ends with its point wrap rather than cut it, and keeps the others to one line', function () {
        $user = Fx::user();
        $feed = app(ActivityFeed::class);
        $feed->post($user, 'transcript_failed', ActivityFeed::line('Transcription failed'), ActivityFeed::failedLine('Supplier call', 'no_audio'), null, 'heroicon-o-exclamation-triangle');
        $feed->post($user, 'upload_failed', ActivityFeed::line('Upload failed — retry'), ActivityFeed::line(':title did not finish uploading. The device that recorded it can send it again.', ['title' => 'Board call']), null, 'heroicon-o-arrow-up-tray');
        $feed->post($user, 'budget_reached', ActivityFeed::line('Monthly transcription limit reached'), ActivityFeed::line('New transcripts wait until the limit is raised in Settings or the month ends.'), null, 'heroicon-o-no-symbol');
        $feed->post($user, 'transcript_ready', ActivityFeed::line('Transcript ready'), 'Weekly sync', null, 'heroicon-o-document-text');
        $this->actingAs($user, 'web');

        // Why it failed is at the end of a failed transcript's line, what to do at a failed upload's and a reached
        // limit's, as why it was missed is at a missed recording's and the sums at a Call Assistant budget alert's
        // (AssistBudgetAlertTest): every red item's line.
        $html = (string) $this->get('/app/activity')->assertOk()->getContent();
        expect(Activity::LINE_WRAPS)->toBe(['missed_recording', 'transcript_failed', 'upload_failed', 'budget_reached', 'assist_budget'])
            ->and($html)->toMatch('#<span class="el-row-meta el-row-meta-wraps">Supplier call: [^<]+</span>#')
            ->and($html)->toContain('<span class="el-row-meta el-row-meta-wraps">Board call did not finish uploading. The device that recorded it can send it again.</span>')
            ->and($html)->toContain('<span class="el-row-meta el-row-meta-wraps">New transcripts wait until the limit is raised in Settings or the month ends.</span>')
            ->and($html)->toContain('<span class="el-row-meta">Weekly sync</span>');
    });
});
