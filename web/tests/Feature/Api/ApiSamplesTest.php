<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\RequestSubmission;
use App\Models\Screen;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Accounts\SignUp;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Passkeys;
use App\Services\RecordingIngestor;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Views\TranscriptConverter;
use App\Services\Workspaces\ChangeSwitch;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Support\SoftAuthenticator;

uses(ApiClient::class);

/*
| The answers this server really gives, kept in docs/api-samples: the phone (data/ApiSamplesTest.kt) and the desktop
| (tests/api_samples.rs) read these same files with their own models. Test fakes are written by hand and repeat what
| their author believes, so a wrong type survived them (workspace.id as text on the phone stopped every sign-in).
|
| This test walks an app's day against the real routes and checks each answer still has the shape of its file: the same
| keys holding the same kinds of value. After a deliberate change of the API:
|   UPDATE_API_SAMPLES=1 php vendor/bin/pest tests/Feature/Api/ApiSamplesTest.php
| and the two apps' tests then say whether they still read it.
*/

/** What kind of value this is: a list's elements together, an object's keys, a scalar's type. Numbers are one kind. */
function sampleShape(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        return get_object_vars($value) === [] ? 'empty object' : array_map('sampleShape', get_object_vars($value));
    }
    if (is_array($value)) {
        if ($value === []) {
            return 'empty';
        }
        if (array_is_list($value)) {
            return ['[]' => array_reduce($value, fn (mixed $all, mixed $item): mixed => mergeShapes($all, sampleShape($item)), null)];
        }

        return array_map('sampleShape', $value);
    }

    return match (true) {
        $value === null => null,
        is_bool($value) => 'bool',
        is_int($value), is_float($value) => 'number',
        default => 'string',
    };
}

/** One shape holding both, for a list whose elements differ: a key set on either, a value known on either. */
function mergeShapes(mixed $a, mixed $b): mixed
{
    if ($a === null || $a === 'empty') {
        return $b;
    }
    if ($b === null || $b === 'empty') {
        return $a;
    }
    if (is_array($a) && is_array($b)) {
        foreach ($b as $key => $value) {
            $a[$key] = array_key_exists($key, $a) ? mergeShapes($a[$key], $value) : $value;
        }
    }

    return $a;
}

/**
 * Where two shapes disagree: a missing or new key, or a different kind of value. A null or an empty list says nothing
 * about the kind, so it matches anything; dynamic maps are the caller's to skip.
 *
 * @return list<string>
 */
function shapeDifferences(mixed $old, mixed $new, string $at = ''): array
{
    if ($old === $new) {
        return [];
    }
    if ($old === null || $new === null || $old === 'empty' || $new === 'empty') {
        return ($old === 'empty' && $new === 'empty object') || ($old === 'empty object' && $new === 'empty')
            ? ["{$at}: an empty list and an empty object are different answers"]
            : [];
    }
    if ($old === 'empty object' || $new === 'empty object') {
        return is_array($old) || is_array($new) ? [] : ["{$at}: was ".json_encode($old).', now '.json_encode($new)];
    }
    if (is_array($old) !== is_array($new)) {
        return ["{$at}: was ".json_encode($old).', now '.json_encode($new)];
    }
    if (! is_array($old)) {
        return $old === $new ? [] : ["{$at}: was {$old}, now {$new}"];
    }
    $found = [];
    foreach (array_diff_key($old, $new) as $key => $_) {
        $found[] = "{$at}.{$key}: gone";
    }
    foreach (array_diff_key($new, $old) as $key => $_) {
        $found[] = "{$at}.{$key}: new";
    }
    foreach (array_intersect_key($old, $new) as $key => $value) {
        array_push($found, ...shapeDifferences($value, $new[$key], "{$at}.{$key}"));
    }

    return $found;
}

/** Nothing that changes per run or could read as a credential stays in a sample. */
function cleanSample(mixed $value, ?string $key = null): mixed
{
    if ($value instanceof stdClass) {
        $out = new stdClass;
        foreach (get_object_vars($value) as $k => $item) {
            $out->{$k} = cleanSample($item, $k);
        }

        return $out;
    }
    if (is_array($value)) {
        // Since 2.0.0-l: recovery codes are shown once, and never kept in a sample.
        return array_map(fn (mixed $item): mixed => $key === 'recovery_codes' ? 'sample-recovery-code' : cleanSample($item), $value);
    }
    if (is_string($value)) {
        // Since 2.0.0-cd a project's `color_token` names a colour: no secret.
        if ($key !== null && $key !== 'color_token' && preg_match('/token|secret|password|signature|hash/i', $key) === 1) {
            return 'sample-'.$key;
        }

        return preg_replace('/([?&](?:signature|expires|token|secret)=)[^&"]+/', '$1sample', $value);
    }

    return $value;
}

it('keeps the shape of every answer the apps read', function () {
    $dir = dirname(__DIR__, 4).'/docs/api-samples';
    $update = (bool) getenv('UPDATE_API_SAMPLES');
    $seen = [];
    $differences = [];

    $record = function (string $name, TestResponse $response) use ($dir, $update, &$seen, &$differences): array {
        if ($response->status() >= 300) {
            $differences[] = "{$name}: answered {$response->status()} ".substr((string) $response->getContent(), 0, 400);
            if ($update) {
                fwrite(STDERR, end($differences)."\n");
            }

            return [];
        }
        $body = (array) $response->json();
        // Read again as objects: an empty {} and an empty [] are different answers to the apps.
        $real = json_decode((string) $response->getContent());
        $seen[] = $name;
        $file = "{$dir}/{$name}.json";
        if ($update) {
            file_put_contents($file, json_encode(cleanSample($real), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        } elseif (! is_file($file)) {
            $differences[] = "{$name}: no sample yet";
        } else {
            array_push($differences, ...array_map(
                fn (string $d): string => "{$name}{$d}",
                shapeDifferences(sampleShape(json_decode((string) file_get_contents($file))), sampleShape($real)),
            ));
        }

        return $body;
    };

    Fx::fakeRecordingsDisk();
    Http::fake(['*' => Http::response(['token' => 'tmp_tok_abc', 'api_key' => 'tmp_key', 'expires_in_seconds' => 300], 200)]);
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'provider-key-for-the-test');
    app(CredentialVault::class)->put('soniox', 'api_key', 'provider-key-for-the-test');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'provider-key-for-the-test');
    require_once __DIR__.'/Support/client_workspace_helpers.php';
    fakeClientAi();
    app()->instance(TranscriptConverter::class, new class implements TranscriptConverter
    {
        public function convert(array $lines, string $language, array $views): array
        {
            return [
                'lines' => array_map(fn (string $t): array => array_fill_keys($views, $t), $lines),
                'input_tokens' => 10, 'output_tokens' => 20, 'model' => 'claude-opus-5-5',
            ];
        }
    });

    $me = Fx::superAdmin(['email' => 'sample@example.test', 'name' => 'Sample Owner', 'password' => 'Sample-password-1234'], twoFactor: false);
    app(DemoSeeder::class)->run(app(RecordingIngestor::class));
    $teammate = User::factory()->create(['email' => 'teammate@example.test']);
    $teammate->workspaces()->syncWithoutDetaching([$me->current_workspace_id => ['role' => 'member']]);
    // Since 1.9.0-g: Live Assist on for this person, so the config shows the relay host's pins the apps read.
    app(InterfaceFlags::class)->set('live_assist', false, 0, [], [$me->id]);
    app(SettingsRepository::class)->set('relay.pins', ['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=', 'sha256/AgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgI=']);

    // Signing in: what the sign-in screen offers (since v1.5, Phase 1C), then the email and password.
    $record('auth_options', $this->api()->getJson('/api/auth/options'));
    $signedIn = $record('auth_password', $this->api()->postJson('/api/auth/password', [
        'email' => 'sample@example.test', 'password' => 'Sample-password-1234', 'name' => 'Sample phone',
        'platform' => 'android', 'app_version' => '1.5.0', 'os_version' => '14',
    ]));
    $token = $signedIn['token'];
    $api = fn () => $this->api($token);

    $record('config', $api()->getJson('/api/config'));
    $record('account', $api()->getJson('/api/account'));
    $record('storage', $api()->getJson('/api/storage'));
    // Since 2.0.0-al (STO-A): Settings › Storage › Keep recordings for and What to delete.
    $record('settings_retention', $api()->getJson('/api/settings/retention'));
    $record('settings_retention_preview', $api()->getJson('/api/settings/retention/preview?days=7&scope=audio'));
    $record('settings_retention_update', $api()->putJson('/api/settings/retention', ['days' => 14, 'scope' => 'audio']));
    $record('security', $api()->getJson('/api/security'));

    // Since v1.6 (P1): the email first, a code by email, a new address's sign-up token; entitlements, the person's own
    // key, an upgrade request; (P3) a device renamed.
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $record('auth_start', $this->api()->postJson('/api/auth/start', ['email' => 'sample@example.test']));
    $record('auth_start_new', $this->api()->postJson('/api/auth/start', ['email' => 'new.sample@example.test']));
    $record('auth_code', $this->api()->postJson('/api/auth/code', ['email' => 'new.sample@example.test', 'purpose' => 'sign_up']));
    $emailed = '';
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$emailed): bool {
        $emailed = $mail->code;

        return true;
    });
    $record('auth_code_verify_new', $this->api()->postJson('/api/auth/code/verify', [
        'email' => 'new.sample@example.test', 'code' => $emailed, 'name' => 'Sample phone', 'platform' => 'android', 'install_id' => '3f1c2b9e-7a44-4d61-9c1e-2f0b8a7d6e51',
    ]));
    $record('entitlements', $api()->getJson('/api/me/entitlements'));
    // Since 2.0.0-ap: what changing plan would do.
    $record('plan_change', $api()->getJson('/api/v1/plan-change?plan=business'));
    $record('transcription_key', $api()->putJson('/api/me/transcription-key', ['provider' => 'groq', 'key' => 'gsk_sample_key_00000000000000001234']));
    // Promo codes (v1.6.2): a code checked, then a request made with it.
    Plan::query()->where('key', 'business')->update(['price_label' => null, 'price_amount' => 7999, 'currency' => 'PKR']);
    PromoCode::query()->create(['code' => 'TEAM25', 'plan' => 'business', 'percent' => 25, 'months' => 1]);
    $record('promo_check', $api()->postJson('/api/promo-codes/check', ['code' => 'team25', 'plan' => 'business']));
    $record('upgrade_request', $api()->postJson('/api/upgrade-requests', ['plan' => 'business', 'message' => 'For the team', 'promo_code' => 'TEAM25']));
    $record('upgrade_request_latest', $api()->getJson('/api/upgrade-requests/latest'));
    $record('device_rename', $api()->patchJson('/api/devices/'.$signedIn['device']['id'], ['name' => 'Sample phone']));

    // Since 2.0.0-l: account and security from the apps.
    $picture = imagecreatetruecolor(300, 300);
    ob_start();
    imagepng($picture);
    $record('account_avatar', $api()->post('/api/account/avatar', ['image' => UploadedFile::fake()->createWithContent('me.png', (string) ob_get_clean())], ['Accept' => 'application/json']));
    $record('account_update', $api()->patchJson('/api/account', ['name' => 'Sample Owner']));
    $record('account_email', $api()->postJson('/api/account/email', ['email' => 'sample.new@example.test', 'password' => 'Sample-password-1234']));
    $record('account_email_confirm', $api()->postJson('/api/account/email/confirm', ['code' => Mail::queued(EmailCodeMail::class)->last()->code]));
    $begin = $record('account_two_factor', $api()->postJson('/api/account/two-factor', ['password' => 'Sample-password-1234']));
    $recovery = $record('account_two_factor_confirm', $api()->postJson('/api/account/two-factor/confirm', ['ceremony' => $begin['ceremony'], 'code' => app(Google2FA::class)->getCurrentOtp($begin['secret'])]));
    // With two-step on, every proof takes an authenticator or recovery code.
    $fresh = $record('account_recovery_codes', $api()->postJson('/api/account/two-factor/recovery-codes', ['otp' => $recovery['recovery_codes'][0]]));
    $ceremony = $record('account_passkey_options', $api()->postJson('/api/account/passkeys/options', ['otp' => $fresh['recovery_codes'][0]]));
    $record('account_passkey', $api()->postJson('/api/account/passkeys', ['ceremony' => $ceremony['ceremony'], 'name' => 'Sample phone',
        'credential' => (new SoftAuthenticator)->create($ceremony['options'], Passkeys::androidOrigins()[0])]));
    $record('account_security', $api()->getJson('/api/account/security'));

    // The library, with the demo recordings and their transcripts.
    $record('library', $api()->getJson('/api/library?limit=100'));
    $record('library_folder', $api()->getJson('/api/library?folder=whatsapp&limit=100'));
    $record('search', $api()->getJson('/api/search?q=retainer'));
    $record('clients', $api()->getJson('/api/clients'));
    $record('activity', $api()->getJson('/api/activity?limit=20'));
    // Since 2.0.0-r (BE-04): the one number on the Activity icon.
    $record('badge', $api()->getJson('/api/badge'));
    // Since 2.0.0-r (BE-02): the Activity's groups.
    $record('activity_groups', $api()->getJson('/api/activity/groups'));
    // Since 2.0.0-r (BE-03): Retry all.
    $record('activity_retry_all', $api()->postJson('/api/activity/retry-all', ['group' => 'upload_failed']));

    $session = unscoped(fn () => CaptureSession::query()->whereHas('transcripts')->firstOrFail());
    $transcript = unscoped(fn () => Transcript::query()->where('capture_session_id', $session->id)->firstOrFail());
    $record('session_update', $api()->patchJson("/api/sessions/{$session->id}", ['title' => 'Retainer check-in, renamed', 'tags' => ['follow-up']]));
    $record('sessions_bulk', $api()->postJson('/api/sessions/bulk', ['ids' => [$session->id], 'action' => 'label', 'label' => 'Sample']));
    $record('library_views', $api()->getJson('/api/library/views'));
    // Since 2.0.0-m: lists (the label "Sample" above is one already). Since 2.0.0-ce a list has an icon, and while
    // labels_v2 is on for the person a delete is kept a minute for Undo (`restore_until`).
    app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, false, 0, [], [$me->id]);
    $record('list_create', $api()->postJson('/api/lists', ['name' => 'Clients', 'color' => '#e15f56', 'icon' => 'briefcase']));
    $record('list_update', $api()->patchJson('/api/lists/clients', ['name' => 'Customers', 'color' => '#458cde']));
    $record('lists', $api()->getJson('/api/lists'));
    $record('list_order', $api()->putJson('/api/lists/order', ['keys' => ['customers', 'sample']]));
    $api()->postJson('/api/lists', ['name' => 'Someday'])->assertCreated();
    $record('list_delete', $api()->deleteJson('/api/lists/someday'));
    // Since 2.0.0-j: audio only and "Transcribe later", on two of the demo recordings kept as audio.
    $audio = unscoped(fn () => CaptureSession::query()->whereKeyNot($session->id)->whereHas('recordings')->orderBy('id')->limit(2)->pluck('id')->all());
    unscoped(fn () => CaptureSession::query()->whereKey($audio)->update(['status' => 'audio_only', 'transcribe' => false]));
    unscoped(fn () => Transcript::query()->whereIn('capture_session_id', $audio)->where('kind', 'final')->delete());
    $record('sessions_transcribe_estimate', $api()->postJson('/api/sessions/transcribe-estimate', ['ids' => $audio]));
    $record('session_transcribe', $api()->postJson("/api/sessions/{$audio[0]}/transcribe"));
    $record('sessions_transcribe', $api()->postJson('/api/sessions/transcribe', ['ids' => [$audio[1], $session->id]]));
    $record('session_marker', $api()->postJson("/api/sessions/{$session->id}/markers", ['at_ms' => 1000, 'tag' => 'Decision', 'note' => 'They agreed.']));
    $record('session_speakers', $api()->putJson("/api/sessions/{$session->id}/speakers", ['names' => ['Me' => 'Ali']]));
    $api()->postJson("/api/sessions/{$session->id}/opened")->assertSuccessful();
    unscoped(function () use ($session, $transcript): void {
        $session->update(['pauses' => [['at_ms' => 1000, 'resumed_at_ms' => 2000]], 'language_marks' => [['at_ms' => 0, 'language' => 'ur']]]);
        // Since 2.0.0-o: the engine named the first line's language (the demo's other lines are from before, so null).
        $segments = $transcript->segments ?? [];
        $segments[0]['language'] = 'en';
        // A fix of a word that stands in its line: with any other one Accept answers that it is no longer open.
        $transcript->update(['meta' => array_merge($transcript->meta ?? [], ['suggestions' => [['line' => 0, 'from' => explode(' ', (string) $segments[0]['text'])[0], 'to' => 'Omar', 'reason' => 'name', 'status' => 'open']]])]);
        $transcript->update(['segments' => $segments]);
        Screen::query()->create([
            'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id, 'at_ms' => 5000, 'width' => 1280, 'height' => 720,
            'trigger' => 'change', 'sha256' => str_repeat('a', 64), 'mime' => 'image/jpeg', 'image_path' => 'screens/sample.jpg', 'thumb_path' => 'screens/sample-thumb.jpg', 'bytes' => 1000, 'stored_bytes' => 1000, 'ocr_text' => 'A slide', 'description' => 'A slide with a price.', 'described_at' => now(),
        ]);
    });
    $record('session', $api()->getJson("/api/sessions/{$session->id}"));
    $record('transcript', $api()->getJson("/api/transcripts/{$transcript->id}"));
    $record('transcript_views_make', $api()->postJson("/api/transcripts/{$transcript->id}/views"));
    $record('transcript_views', $api()->getJson("/api/transcripts/{$transcript->id}/views"));
    $record('transcript_suggestion', $api()->postJson("/api/transcripts/{$transcript->id}/suggestions/0", ['accept' => true]));
    $record('session_screens', $api()->getJson("/api/sessions/{$session->id}/screens"));
    $record('session_notes_make', $api()->postJson("/api/sessions/{$session->id}/notes"));
    $record('session_notes', $api()->getJson("/api/sessions/{$session->id}/notes"));

    // A recording made on this device: an open session, its artifact, the chunks, complete.
    $open = $record('session_open', $api()->postJson('/api/sessions', [
        'client_ref' => (string) Str::uuid(), 'source_app' => 'whatsapp', 'status' => 'recording', 'started_at' => '2026-10-24T09:00:00Z',
    ]));
    // From a server that counts its engines' open streams (since 2.0.0-da): the answer then has every field it can have.
    app(SettingsRepository::class)->set(EngineRoom::SETTING, true);
    $record('stt_token', $api()->postJson('/api/stt/token', [
        'use_case' => 'live_captions', 'session_id' => $open['session']['id'], 'channels' => ['me', 'client'], 'changes_engine' => true,
    ]));
    // Soniox first for somebody who chose Arabic (since 2.0.0-dd): what only this answer has.
    app(SettingsRepository::class)->set(ChangeSwitch::LIVE_ARABIC, ChangeSwitch::EVERYONE);
    $record('stt_token_soniox_first', $api()->postJson('/api/stt/token', [
        'use_case' => 'live_captions', 'session_id' => $open['session']['id'], 'channels' => ['me', 'client'], 'language' => 'ar',
        'protocols' => ['soniox_rt_header', 'soniox_rt'], 'reports_all' => true, 'changes_engine' => true,
    ]));
    app(SettingsRepository::class)->set(ChangeSwitch::LIVE_ARABIC, ChangeSwitch::OFF);
    app(SettingsRepository::class)->set(EngineRoom::SETTING, false);
    $record('live_translate_token', $api()->postJson('/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en', 'language_hints' => ['ar']]));
    $plain = Fixtures::audio(2048);
    $finished = $record('session_finish', $api()->postJson('/api/sessions/'.$open['session']['id'].'/finish', [
        'ended_at' => '2026-10-24T09:10:00Z', 'duration_ms' => 600000,
        'artifacts' => [Fx::artifact(['byte_size' => strlen($plain), 'sha256' => hash('sha256', $plain)])],
    ]));
    $recordingId = $finished['recordings'][0]['id'];
    $record('recording_status', $api()->getJson("/api/recordings/{$recordingId}"));
    $record('recording_chunk', $this->putChunk($token, $recordingId, 0, $plain));
    $record('recording_complete', $api()->postJson("/api/recordings/{$recordingId}/complete"));
    $record('session_create', $api()->postJson('/api/sessions', Fx::sessionPayload()));
    // Several people in one room on one microphone (since 2.0.0-ag): the recording keeps its mode and gives it back.
    $record('session_create_in_person', $api()->postJson('/api/sessions', Fx::sessionPayload(['source_app' => 'other', 'recording_mode' => 'in_person'])));
    // A transcript while it is being made, in parts, with the time left (since v1.5, Phase 1C).
    $making = unscoped(fn () => Transcript::query()->updateOrCreate(
        ['capture_session_id' => $open['session']['id'], 'kind' => 'final'],
        ['provider' => 'groq', 'status' => 'processing', 'submitted_at' => now(), 'meta' => ['progress' => ['chunks_done' => 1, 'chunks_total' => 3]]],
    ));
    unscoped(fn () => Transcript::query()->create(['capture_session_id' => $session->id, 'kind' => 'trial', 'provider' => 'groq', 'status' => 'completed',
        'submitted_at' => now()->subMinutes(5), 'completed_at' => now()->subMinutes(5)->addSeconds(30)]));
    $record('transcript_in_progress', $api()->getJson("/api/transcripts/{$making->id}"));

    // Projects.
    // Since 2.0.0-cd with its icon, colour token and description.
    $project = $record('client_create', $api()->postJson('/api/clients', ['name' => 'Sample project', 'color' => '#8B5CF6', 'icon' => 'briefcase', 'color_token' => 'purple', 'description' => 'Spare parts shop, phase one']));
    $projectId = $project['data']['id'];
    $record('client_update', $api()->patchJson("/api/clients/{$projectId}", ['name' => 'Sample project, renamed']));
    $record('client_rule_create', $api()->postJson("/api/clients/{$projectId}/rules", ['kind' => 'contact', 'value' => '+923001234567']));
    $record('client_rules', $api()->getJson("/api/clients/{$projectId}/rules"));
    $record('client_brief', $api()->putJson("/api/clients/{$projectId}/brief", ['sections' => ['goal' => 'A short brief.', 'scope' => ['Login'], 'people' => ['Omar']]]));
    $record('client_memory', $api()->postJson("/api/clients/{$projectId}/memory", ['kind' => 'decision', 'text' => 'They chose the second plan.']));
    $record('client_instructions', $api()->postJson("/api/clients/{$projectId}/files", ['text' => 'Keep answers short.', 'name' => 'Notes']));
    $record('client_file', $api()->post("/api/clients/{$projectId}/files", ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'Some notes.')]));
    $api()->patchJson("/api/sessions/{$session->id}", ['client_id' => $projectId])->assertSuccessful();
    $record('client_workspace', $api()->getJson("/api/clients/{$projectId}/workspace"));
    // Since 2.0.0-cd: its Overview, the summary read from the brief and memory above.
    $record('client_overview', $api()->getJson("/api/clients/{$projectId}/overview"));
    $record('client_ask', $api()->postJson("/api/clients/{$projectId}/ask", ['question' => 'What did they choose?', 'language' => 'en']));
    // Since 2.0.0-o: Ask about one recording, and across the person's recordings.
    $record('session_ask', $api()->postJson("/api/sessions/{$session->id}/ask", ['question' => 'What did they choose?', 'language' => 'en']));
    $record('ask', $api()->postJson('/api/ask', ['question' => 'What did they choose?', 'language' => 'roman_urdu']));
    $record('client_bundle', $api()->getJson("/api/clients/{$projectId}/bundle?notes=10"));

    // Sharing.
    $record('share_create', $api()->postJson("/api/sessions/{$session->id}/shares", ['audience' => 'public', 'allow_download' => false]));
    $record('shares_list', $api()->getJson("/api/sessions/{$session->id}/shares"));
    $record('client_share_create', $api()->postJson("/api/clients/{$projectId}/shares", ['audience' => 'public', 'allow_download' => false]));
    $record('shares_by_client', $api()->getJson("/api/shares?client_id={$projectId}"));
    $record('send', $api()->postJson("/api/sessions/{$session->id}/send", ['to' => ['teammate@example.test'], 'note' => 'Please look.']));
    $record('sent', $api()->getJson("/api/sent?session_id={$session->id}"));
    $requestLink = $record('request_link_create', $api()->postJson('/api/request-links', ['title' => 'Send me the file']));
    $record('request_links', $api()->getJson('/api/request-links'));
    // Since 2.0.0-cc: request messages on for this person, and a message someone sent with that link.
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$me->id]);
    $submission = RequestSubmission::acrossPeople()->create(['request_link_id' => $requestLink['data']['id'], 'workspace_id' => $me->current_workspace_id, 'user_id' => $me->id,
        'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.test', 'message_html' => '<p>Here are the <strong>invoices</strong>.</p>',
        'message_text' => 'Here are the invoices.', 'message_chars' => 22]);
    $record('request_submissions', $api()->getJson('/api/request-submissions'));
    $record('request_submission', $api()->getJson("/api/request-submissions/{$submission->id}"));

    $theirs = Fx::token(Fx::device($teammate));
    $inbox = $record('shared_with_me', $this->api($theirs)->getJson('/api/shared-with-me'));
    $record('shared_save', $this->api($theirs)->postJson('/api/shared-with-me/'.$inbox['data'][0]['id'].'/save'));

    // Housekeeping.
    $record('activity_read', $api()->postJson('/api/activity/read'));
    $api()->deleteJson("/api/sessions/{$session->id}")->assertSuccessful();
    $record('bin', $api()->getJson('/api/bin'));
    $record('session_restore', $api()->postJson("/api/sessions/{$session->id}/restore"));
    $record('account_export', $api()->postJson('/api/account/export'));
    $record('client_delete', $api()->deleteJson("/api/clients/{$projectId}"));

    // Since 2.0.0-am (STO-A): one plan answer with locked choices. The desktop and phone tests read this very file and
    // must lock exactly what it locks: the apps never keep their own list of which plan allows what.
    Plan::query()->where('key', 'pro')->update(['max_retention_days' => 90]);
    Plan::query()->where('key', 'business')->update(['max_retention_days' => 365, 'never_delete_allowed' => true]);
    app('auth')->forgetGuards();
    $locked = $record('settings_retention_locked', $api()->getJson('/api/settings/retention'));
    expect(collect($locked['options'] ?? [])->mapWithKeys(fn (array $o): array => [$o['days'] => $o['available'] ? null : $o['lowest_plan']])->all())
        ->toBe([7 => null, 14 => null, 30 => null, 60 => 'pro', 90 => 'pro', 0 => 'business']);

    expect($differences)->toBe([], "The API's answers changed. If that is meant: UPDATE_API_SAMPLES=1 php vendor/bin/pest tests/Feature/Api/ApiSamplesTest.php\n");
    expect(array_map(fn (string $f): string => basename($f, '.json'), glob("{$dir}/*.json") ?: []))->each->toBeIn($seen);

    Fx::cleanupDisks();
});
