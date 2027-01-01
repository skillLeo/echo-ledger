<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\RequestSubmission;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\PairingService;
use App\Services\Screens\ScreenStore;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestLinks;
use App\Services\UnsavedCalls;
use App\Services\Usage\AiOff;
use App\Services\Usage\AskOnce;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Accounts/Support/account_helpers.php';

/*
 * docs/API.md "Error codes" (since v1.1): every error answer is {"message", "code", "errors"?}, clients branch on code,
 * messages never name internal classes and a 429 always carries Retry-After. Each documented code is produced here
 * through the real endpoints.
 */

const ENVELOPE_MISSING_ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * Codes produced by later work packages; their own tests cover them until then. The v1.5 contract is written ahead
 * of the server: each phase removes its codes here when it adds their scenarios.
 */
const ENVELOPE_PENDING_CODES = [
    'budget_exceeded',
    // 2.0.0-cc, request messages: the contract came with the message cleaner, ahead of the routes that answer these.
    'message_too_long',
    'empty_submission',
    'uploads_not_ready',
    'voice_note_too_long',
    'send_token_invalid',
    'already_sent',
    'voice_unreadable',
    'upload_not_finished',
];

/**
 * Codes no app and no browser meets: what a provider's own call to our webhooks is told, and what the console's pages
 * turn into words of their own. Every other code of the program is in the contract (undocumentedErrorCodes()).
 */
const ENVELOPE_INNER_CODES = [
    // The transcription and card providers' webhooks (SttWebhookController, FreemiusWebhookController).
    'conflict', 'invalid_event', 'invalid_signature', 'not_configured', 'service_unavailable', 'wrong_product',
    // The invitation and invite link pages, the transcript's Find and replace, the student offer, a decided payment.
    'invitation_closed', 'link_closed', 'find_empty', 'not_university_email', 'student_email_in_use', 'wrong_kind',
    // Admin › API Credentials: the key that signs the tickets of captioned calls.
    'key_change_running',
    // The console's and a request link's own upload script: any other refusal of the framework.
    'upload_refused',
];

/** The contract's "Error codes" section: it runs up to the next section. */
function errorCodesSection(string $doc): string
{
    $start = (int) strpos($doc, '### Error codes');
    $end = strpos($doc, "\n## ", $start);

    return substr($doc, $start, $end === false ? null : $end - $start);
}

/** @return array<string, array{0: int, 1: string}> the docs table as code => [status, code] */
function documentedErrorCodes(): array
{
    $doc = (string) file_get_contents(dirname(__DIR__, 4).'/docs/API.md');
    preg_match_all('/^\| (\d{3}) \| `([a-z_]+)` \|/m', errorCodesSection($doc), $m, PREG_SET_ORDER);
    $codes = [];
    foreach ($m as [, $status, $code]) {
        $codes[$code] = [(int) $status, $code];
    }

    return $codes;
}

/**
 * What is wrong with the error table in [$doc]: a row that is not a status, a code, its meaning and what the client
 * does, and a code that stands in two rows. Branches add theirs side by side, so nobody writes down how many there are.
 *
 * @return list<string>
 */
function errorTableFaults(string $doc): array
{
    preg_match_all('/^\|.*$/m', errorCodesSection($doc), $lines);
    $faults = array_slice($lines[0], 0, 2) === ['| HTTP | `code` | Meaning | What the client does |', '|---|---|---|---|'] ? [] : ['the table has no heading'];
    $seen = [];
    foreach (array_slice($lines[0], 2) as $row) {
        // A pipe inside a cell is written \|.
        $cells = array_map(trim(...), preg_split('/(?<!\\\\)\|/', trim($row, " \t|")) ?: []);
        if (count($cells) !== 4 || in_array('', $cells, true) || preg_match('/^[45]\d\d$/', $cells[0]) !== 1 || preg_match('/^`[a-z_]+`$/', $cells[1]) !== 1) {
            $faults[] = 'not a row of the table: '.mb_strimwidth($row, 0, 80, '…');
        } elseif (isset($seen[$cells[1]])) {
            $faults[] = trim($cells[1], '`').' stands in two rows';
        }
        $seen[$cells[1] ?? ''] = true;
    }

    return $faults;
}

/**
 * Every code the program under [$folder] answers an error with, and a file that does.
 *
 * @return array<string, string>
 */
function programErrorCodes(string $folder): array
{
    $codes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        // new ApiError(422, 'code', …), a helper's (422, 'code', …), and ['message' => …, 'code' => 'code'].
        preg_match_all('/\(\s*[45]\d\d,\s*\'([a-z_]+)\'|\'message\' => [^\n]*?\'code\' => \'([a-z_]+)\'/', (string) file_get_contents($file->getPathname()), $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $codes[$match[2] ?? $match[1]] ??= $file->getFilename();
        }
    }
    ksort($codes);

    return $codes;
}

/**
 * The codes of [$codes] an app can meet that the contract does not name: neither in the table nor, as `code`, at the
 * address that answers it (docs/API.md, docs/API_ASSIST.md).
 *
 * @param  array<string, string>  $codes
 * @return list<string>
 */
function undocumentedErrorCodes(array $codes, string $docs): array
{
    // Code words only, never prose: "expired" in a sentence is no code. A block of JSON is code too. Read by paragraph and
    // table row, so a stray ` turns only its own inside out.
    preg_match_all('/^ *```.*?^ *```/ms', $docs, $blocks);
    $code = $blocks[0];
    foreach (preg_split('/\n\s*\n|\n(?=\|)/', (string) preg_replace('/^ *```.*?^ *```/ms', '', $docs)) ?: [] as $part) {
        preg_match_all('/`[^`]+`/', $part, $m);
        array_push($code, ...$m[0]);
    }
    preg_match_all('/[a-z_]+/', implode(' ', $code), $words);

    return array_values(array_diff(array_keys($codes), $words[0], ENVELOPE_INNER_CODES));
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->bytes = Fixtures::audio(3000);
});

/** Drives the API into the error named by $code and returns the answer. */
function produceError(object $test, string $code): TestResponse
{
    switch ($code) {
        case 'unauthenticated':
            app('auth')->forgetGuards();

            return $test->flushHeaders()->getJson('/api/config');
        case 'missing_ability':
            [, $limited] = $test->enroll($test->device->user, ['library:read']);

            return $test->asToken($limited)->getJson('/api/config');
        case 'not_found':
            return $test->getJson('/api/no-such-route');
        case 'session_not_found':
            return $test->getJson('/api/sessions/'.ENVELOPE_MISSING_ID);
        case 'recording_not_found':
            return $test->getJson('/api/recordings/'.ENVELOPE_MISSING_ID);
        case 'transcript_not_found':
            return $test->getJson('/api/transcripts/'.ENVELOPE_MISSING_ID);
        case 'client_not_found':
            return $test->createSession($test->bytes, ['client_id' => ENVELOPE_MISSING_ID]);
        case 'method_not_allowed':
            return $test->deleteJson('/api/config');
        case 'upload_complete':
            $flow = $test->uploadRecording($test->bytes);

            return $test->postChunk($flow['recording'], 0, $test->bytes);
        case 'session_not_recording':
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'status' => SessionStatus::Uploading]);

            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $session->id]);
        case 'too_many_open_uploads':
            foreach (range(1, ChunkedUploadService::MAX_OPEN_UPLOADS) as $_) {
                $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'status' => SessionStatus::Uploading]);
                app(ChunkedUploadService::class)->createRecording($session, Fixtures::artifact($test->bytes), 1024 * 1024);
            }

            return $test->createSession($test->bytes);
        case 'too_many_open_sessions':
            foreach (range(1, 10) as $i) {
                $test->openSession(['client_ref' => "open-{$i}"]);
            }

            return $test->postJson('/api/sessions', Fixtures::openSessionBody());
        case 'too_large':
            $created = $test->createSession($test->bytes)->assertCreated();

            return $test->postChunk((string) $created->json('recordings.0.id'), 0, $test->bytes.'extra bytes');
        case 'validation_failed':
            return $test->postJson('/api/sessions', []);
        case 'session_required':
            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions']);
        case 'upload_incomplete':
            $created = $test->createSession($test->bytes)->assertCreated();

            return $test->postJson('/api/recordings/'.$created->json('recordings.0.id').'/complete');
        case 'verification_failed':
            return $test->uploadRecording($test->bytes, [], ['sha256' => str_repeat('0', 64)])['complete'];
        case 'restore_expired':
            $gone = CaptureSession::factory()->create(['user_id' => $test->device->user_id]);
            $gone->delete();
            CaptureSession::onlyTrashed()->whereKey($gone->id)->update(['deleted_at' => now()->subHours(CaptureSession::BIN_HOURS + 1)]);

            return $test->postJson("/api/sessions/{$gone->id}/restore");
        case 'part_removed':
            // Since 2.0.0-cc: a submission's message taken out to Trash, then named in a move.
            app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, true, 0, [], []);
            ['link' => $link] = app(RequestLinks::class)->create($test->device->workspace_id, $test->device->user_id, null, 'Papers', null, 20, 100);
            $submission = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id,
                'user_id' => $test->device->user_id, 'message_html' => '<p>Hi</p>', 'message_text' => 'Hi', 'message_chars' => 2]);
            $submission->forceFill(['message_removed_at' => now()])->save();

            return $test->postJson("/api/request-submissions/{$submission->id}/move", ['client_id' => null, 'part_ids' => ['message']]);
        case 'device_not_found':
            return $test->deleteJson('/api/devices/'.ENVELOPE_MISSING_ID);
        case 'current_device':
            return $test->deleteJson('/api/devices/'.$test->device->id);
        case 'ai_budget_reached':
            app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
            app(SettingsRepository::class)->set('client_ai.monthly_usd', 0);

            return $test->postJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/ask', ['question' => 'When?']);
        case 'ai_unavailable':
            return $test->postJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/ask', ['question' => 'When?']);
        case 'ask_in_progress':
            // The same question, from the same person, while its first answer is still being worked on.
            Cache::add(AskOnce::id(['recordings', $test->device->user_id, $test->device->workspace_id, null, 'en'], 'When?', null).':running', true);

            return $test->postJson('/api/ask', ['question' => 'When?']);
        case 'no_transcript':
            app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');

            return $test->postJson('/api/sessions/'.$test->makeReadySession($test->device, $test->bytes)->id.'/ask', ['question' => 'When?']);
        case 'notes_not_found':
            return $test->getJson('/api/sessions/'.$test->makeReadySession($test->device, $test->bytes)->id.'/notes');
        case 'no_client':
            return $test->postJson('/api/sessions/'.$test->makeReadySession($test->device, $test->bytes)->id.'/notes');
        case 'memory_not_found':
            return $test->deleteJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/memory/'.ENVELOPE_MISSING_ID);
        case 'file_not_found':
            return $test->deleteJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/files/'.ENVELOPE_MISSING_ID);
        case 'suggestion_not_found':
            $transcript = $test->makeReadySession($test->device, $test->bytes)->transcripts()->create(['kind' => 'final', 'provider' => 'groq', 'status' => 'completed',
                'text' => 'x', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'x']]]);

            return $test->postJson("/api/transcripts/{$transcript->id}/suggestions/0", ['accept' => true]);
        case 'line_changed':
        case 'transcript_replaced':
            // Since 2.0.0-TBD: an edit of a line with the words the person saw (`was`), which another device changed, or whose
            // whole version an earlier one replaced ("Use this version").
            $session = $test->makeReadySession($test->device, $test->bytes, ['status' => SessionStatus::Completed]);
            [$shown, $earlier] = array_map(fn (string $kind) => $session->transcripts()->create(['kind' => $kind, 'provider' => 'groq', 'status' => 'completed', 'completed_at' => now(),
                'text' => 'Me: '.$kind, 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => $kind]]]), ['final', 'previous']);
            $code === 'line_changed' ? $test->patchJson("/api/transcripts/{$shown->id}", ['edits' => [['index' => 0, 'text' => 'Changed', 'was' => 'final']]])->assertOk()
                : $test->postJson("/api/sessions/{$session->id}/versions/{$earlier->id}/use")->assertOk();

            return $test->patchJson("/api/transcripts/{$shown->id}", ['edits' => [['index' => 0, 'text' => 'Mine', 'was' => 'final']]]);
        case 'duplicate_recording':
            $test->createSession($test->bytes)->assertCreated();

            return $test->createSession($test->bytes, ['skip_duplicate' => true]);
        case 'screen_limit_reached':
            $session = $test->makeReadySession($test->device, $test->bytes, ['status' => SessionStatus::Completed]);
            $now = now();
            foreach (array_chunk(range(1, ScreenStore::MAX_PER_RECORDING), 200) as $chunk) {
                DB::table('screens')->insert(array_map(fn (int $i): array => ['id' => (string) Str::ulid(), 'workspace_id' => $session->workspace_id,
                    'capture_session_id' => $session->id, 'at_ms' => $i, 'width' => 1, 'height' => 1, 'trigger' => 'change', 'sha256' => hash('sha256', (string) $i),
                    'mime' => 'image/png', 'bytes' => 1, 'created_at' => $now, 'updated_at' => $now], $chunk));
            }
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

            return $test->post("/api/sessions/{$session->id}/screens", ['image' => UploadedFile::fake()->createWithContent('screen.png', $png), 'at_ms' => 0,
                'width' => 1, 'height' => 1, 'trigger' => 'manual', 'sha256' => hash('sha256', $png)], ['Accept' => 'application/json']);
        case 'rule_not_found':
            return $test->deleteJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/rules/999');
        case 'rule_exists':
            $test->postJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/rules', ['kind' => 'app', 'value' => 'zoom'])->assertCreated();

            return $test->postJson('/api/clients/'.Client::factory()->create(['user_id' => $test->device->user_id])->id.'/rules', ['kind' => 'app', 'value' => 'zoom']);
        case 'invalid_parent':
            $project = Client::factory()->create(['user_id' => $test->device->user_id]);

            return $test->patchJson("/api/clients/{$project->id}", ['parent_id' => $project->id]);
        case 'project_archived':
            $archived = Client::factory()->create(['user_id' => $test->device->user_id, 'archived_at' => now()]);

            return $test->postJson('/api/clients', ['name' => 'Inside', 'parent_id' => $archived->id]);
        case 'too_deep':
            $parent = null;
            foreach (range(1, 4) as $level) {
                $parent = Client::factory()->create(['user_id' => $test->device->user_id, 'parent_id' => $parent?->id]);
            }

            return $test->postJson('/api/clients', ['name' => 'Fifth', 'parent_id' => $parent?->id]);
        case 'nothing_to_export':
            return $test->postJson('/api/sessions/export', ['ids' => [ENVELOPE_MISSING_ID], 'format' => 'txt']);
        case 'views_unavailable':
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'status' => SessionStatus::Completed]);
            $transcript = $session->transcripts()->create(['kind' => 'final', 'provider' => 'assemblyai', 'status' => 'completed', 'language' => 'en', 'text' => 'Hello', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Hello']]]);

            // No Anthropic key is set.
            return $test->postJson("/api/transcripts/{$transcript->id}/views");
        case 'audio_in_trash':
            // Since STO-B: the audio Free up space sent to Trash is restored before it is transcribed again.
            $session = $test->makeReadySession($test->device, $test->bytes, ['status' => SessionStatus::Completed]);
            $session->forceFill(['audio_deleted_at' => now()])->save();

            return $test->postJson("/api/sessions/{$session->id}/retranscribe", ['language' => 'ur']);
        case 'audio_gone':
            // Its Trash hours are over: the audio is erased, the mark stays.
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'status' => SessionStatus::Completed]);
            $session->forceFill(['audio_deleted_at' => now()])->save();

            return $test->postJson("/api/sessions/{$session->id}/audio/restore");
        case 'cannot_retranscribe':
            // No audio on the server for this recording.
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id, 'status' => SessionStatus::Completed]);

            return $test->postJson("/api/sessions/{$session->id}/retranscribe", ['language' => 'ur']);
        case 'storage_limit_reached':
            // Since STO-B storage answers 507 storage_full; older apps still get this code for the plan's recordings a day.
            Plan::personal()->update(['uploads_per_day' => 0]);

            return $test->createSession($test->bytes);
        case 'storage_full':
            // Since STO-B; an app before 2.2.0 gets the 403 its version knows (EntitlementsTest).
            $test->device->forceFill(['app_version' => '2.2.0'])->save();
            Plan::personal()->update(['storage_bytes' => 1]);

            return $test->createSession($test->bytes);
        case 'device_limit_reached':
            app('auth')->forgetGuards();
            $code = app(PairingService::class)->createCode($test->device->user);
            Plan::personal()->update(['max_devices' => 1]);

            return $test->flushHeaders()->postJson('/api/devices/register', ['pairing_code' => $code, 'name' => 'Second', 'platform' => 'android']);
        case 'not_allowed':
            // Since v1.5 someone else's recording is a 404; a viewer's device is what `not_allowed` is left for.
            $viewer = withoutWorkspace(User::factory()->create());
            app(Workspaces::class)->addMember(Workspace::query()->findOrFail($test->device->workspace_id), $viewer, WorkspaceRole::Viewer);
            [, $viewerToken] = $test->enroll($viewer->fresh());

            return $test->asToken($viewerToken)->createSession($test->bytes);
        case 'feature_not_in_plan':
            Plan::personal()->update(['features' => ['screen_moments' => false]]);
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id, 'device_id' => $test->device->id]);

            return $test->postJson("/api/sessions/{$session->id}/screens", ['at_ms' => 0, 'width' => 1, 'height' => 1, 'trigger' => 'manual']);
        case 'seat_limit_reached':
            // Only the console and the invitation page invite (no device route does): the plan's own refusal, answered
            // by the API's error handler as a device would get it.
            Plan::personal()->update(['seats' => 1]);
            $workspaceId = (int) $test->device->workspace_id;
            Route::middleware('api')->post('api/__test-seat', function () use ($workspaceId) {
                app(PlanLimits::class)->assertSeat($workspaceId);

                return response()->noContent();
            });

            return $test->postJson('/api/__test-seat');
            // Since 2.0.0-m: lists.
        case 'name_reserved':
            return $test->postJson('/api/lists', ['name' => 'Important']);
        case 'list_exists':
            $test->postJson('/api/lists', ['name' => 'Clients'])->assertCreated();

            return $test->postJson('/api/lists', ['name' => 'clients']);
        case 'list_not_found':
            return $test->patchJson('/api/lists/nobody', ['name' => 'Somebody']);
            // Since 2.0.0-ce, while labels_v2 is on: at most 100 lists.
        case 'label_limit_reached':
            app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, false, 0, [], [$test->device->user_id]);
            DB::table('label_lists')->insert(array_map(fn (int $i): array => ['workspace_id' => $test->device->workspace_id, 'user_id' => $test->device->user_id,
                'label_key' => "list {$i}", 'name' => "List {$i}", 'color' => null, 'position' => $i - 1, 'created_at' => now(), 'updated_at' => now()], range(1, 100)));

            return $test->postJson('/api/lists', ['name' => 'One more']);
            // Since 2.0.0-p: saved views.
        case 'views_limit':
            foreach (range(1, 30) as $i) {
                $test->postJson('/api/views', ['name' => "View {$i}"])->assertCreated();
            }

            return $test->postJson('/api/views', ['name' => 'One more']);
        case 'view_not_found':
            return $test->patchJson('/api/views/'.str_repeat('Z', 26), ['name' => 'Somebody']);
        case 'too_many_labels':
            $session = CaptureSession::factory()->create(['user_id' => $test->device->user_id]);

            return $test->patchJson("/api/sessions/{$session->id}", ['labels' => array_map(fn (int $i): string => "label {$i}", range(1, 21))]);
        case 'invalid_cursor':
            return $test->getJson('/api/library?cursor=not-a-cursor');
        case 'rate_limited':
            foreach (range(1, 30) as $_) {
                $test->postJson('/api/stt/token', ['use_case' => 'bogus']);
            }

            return $test->postJson('/api/stt/token', ['use_case' => 'bogus']);
        case 'provider_error':
            $test->configureAssemblyAi();
            Http::fake(['streaming.assemblyai.com/*' => Http::response(['error' => 'Invalid API key'], 401)]);

            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession()]);
        case 'otp_required':
        case 'invalid_otp':
            $person = User::factory()->create(['email' => 'two.step@example.test']);
            accountsEnrolTotp($person);
            app('auth')->forgetGuards();

            return $test->flushHeaders()->postJson('/api/auth/password', ['email' => $person->email, 'password' => 'password', 'otp' => $code === 'invalid_otp' ? '000000' : null, 'name' => 'Phone', 'platform' => 'android']);
        case 'email_not_verified':
        case 'invalid_credentials':
            $person = User::factory()->unverified()->create(['email' => 'unconfirmed@example.test']);
            app('auth')->forgetGuards();

            return $test->flushHeaders()->postJson('/api/auth/password', ['email' => $person->email, 'password' => $code === 'invalid_credentials' ? 'wrong-password-1' : 'password', 'name' => 'Phone', 'platform' => 'android']);
        case 'too_many_attempts':
            app('auth')->forgetGuards();
            $test->flushHeaders();
            foreach (range(1, 5) as $i) {
                $test->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->postJson('/api/auth/password', ['email' => 'locked@example.test', 'password' => 'wrong-password-1', 'name' => 'Phone', 'platform' => 'android']);
            }

            return $test->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])->postJson('/api/auth/password', ['email' => 'locked@example.test', 'password' => 'wrong-password-1', 'name' => 'Phone', 'platform' => 'android']);
        case 'owner_of_team':
            $teammate = withoutWorkspace(User::factory()->create());
            app(Workspaces::class)->addMember(Workspace::query()->findOrFail($test->device->workspace_id), $teammate);

            return $test->deleteJson('/api/account', ['password' => 'password']);
        case 'invalid_code':
            app('auth')->forgetGuards();

            return $test->flushHeaders()->postJson('/api/auth/device/token', ['code' => 'not-a-code', 'code_verifier' => str_repeat('v', 43), 'name' => 'Laptop', 'platform' => 'windows']);
        case 'streaming_busy':
            // Starts are counted per clock minute (StreamingStarts): a held clock keeps both starts in the same one.
            $test->freezeTime();
            $test->configureAssemblyAi();
            Http::fake(['streaming.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200)]);
            app(SettingsRepository::class)->set(StreamingStarts::SETTING, 2);
            $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession()])->assertOk();

            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession()]);
        case 'engines_full':
            $test->configureAssemblyAi();
            foreach ([EngineRoom::SETTING => true, EngineRoom::setting('assemblyai') => 2, EngineRoom::RESERVE_SETTING => 2] as $key => $value) {
                app(SettingsRepository::class)->set($key, $value);
            }
            app(SttGrants::class)->note(Device::factory()->create(), SttGrants::KIND_CAPTIONS, 'live_captions', 'assemblyai', 2, 10800, 10860, true);

            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession(), 'changes_engine' => true]);
        case 'live_sessions_open':
            $test->configureAssemblyAi();
            Http::fake(['streaming.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200)]);
            app(SettingsRepository::class)->set(StreamingStarts::SETTING, 200);
            app(SettingsRepository::class)->set(SttGrants::SETTING, 1);
            $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession()])->assertOk();

            // Another kind: the device's own captions retry would be granted (one session per device and kind).
            return $test->postJson('/api/stt/token', ['use_case' => 'dictation']);
        case 'provider_not_configured':
            return $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $test->openSession()]);
        case 'turned_off':
            $test->configureAssemblyAi();
            app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::DICTATION]);

            return $test->postJson('/api/stt/token', ['use_case' => 'dictation']);
        case 'keep_nothing':
            app(InterfaceFlags::class)->set(UnsavedCalls::FLAG, true, 0, [], [], 'everyone');
            $id = $test->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertCreated()->json('session.id');

            return $test->patchJson("/api/sessions/{$id}", ['title' => 'Kept after all']);
        case 'session_saved':
            return $test->deleteJson('/api/sessions/'.$test->makeReadySession($test->device, $test->bytes)->id.'?forever=1');
        default:
            throw new LogicException("No scenario for {$code}.");
    }
}

/** Nothing internal may appear in an error body. */
function expectNoInternals(TestResponse $response): void
{
    foreach (['App\\', 'Illuminate', 'Symfony', 'Exception', 'vendor', '.php', 'No query results'] as $needle) {
        expect($response->getContent())->not->toContain($needle);
    }
}

it('produces each documented code with its status, a message and nothing internal', function (int $status, string $code) {
    $response = produceError($this, $code);

    $response->assertStatus($status)->assertJsonPath('code', $code);
    expect($response->json('message'))->toBeString()->not->toBe('');
    // Since v1.5 rule_exists names the project that has the rule and feature_not_in_plan the feature; since v1.6 a limit
    // names its key (`limit`) and feature_not_in_plan the plan that has it (`lowest_plan`); since 2.0.0-m list_exists names
    // the list that has the name (`name`); since 2.0.0-al storage_full the person's storage in bytes, the level, the days a
    // device keeps a recording and what the app offers (`actions`); since 2.0.0-ba streaming_busy its wait in the body
    // (`retry_after_ms`), and since 2.0.0-bf live_sessions_open too; since 2.0.0-TBD line_changed and transcript_replaced the
    // line (`index`) and the transcript as it is now.
    expect(array_diff(array_keys($response->json()), ['message', 'code', 'errors', 'missing_chunks', 'session_id', 'client_id', 'client_name', 'feature', 'lowest_plan', 'limit', 'name',
        'used_bytes', 'total_bytes', 'incoming_bytes', 'level', 'full_device_days', 'actions', 'retry_after_ms', 'index', 'transcript']))->toBe([]);
    expectNoInternals($response);
})->with(array_diff_key(documentedErrorCodes(), array_flip(ENVELOPE_PENDING_CODES)));

it('keeps streaming_busy\'s two starts in one clock minute, however long the first one takes', function () {
    // The clock as a slow run sees it: a minute ends while the first start's token is granted. Starts are counted per
    // clock minute, so the second one would be counted afresh and let in.
    $granted = false;
    Carbon::setTestNow(function () use (&$granted) {
        return Carbon::parse('2026-12-24 10:00:59')->addSeconds($granted ? 2 : 0);
    });
    Http::fake(['streaming.assemblyai.com/*' => function () use (&$granted) {
        $granted = true;

        return Http::response(['token' => 'tmp_tok'], 200);
    }]);

    produceError($this, 'streaming_busy')->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
});

it('reads every row of the documented table', function () {
    expect(array_keys(documentedErrorCodes()))->toContain('unauthenticated', 'rate_limited', 'session_required', ...ENVELOPE_PENDING_CODES)
        // No row is lost by accident: a branch adds its own, and who takes one out on purpose lowers this number.
        ->and(count(documentedErrorCodes()))->toBeGreaterThanOrEqual(78)
        ->and(errorTableFaults((string) file_get_contents(dirname(__DIR__, 4).'/docs/API.md')))->toBe([]);
});

it('names a row that is doubled, short or broken', function (string $row, string $fault) {
    $doc = "### Error codes\n\n| HTTP | `code` | Meaning | What the client does |\n|---|---|---|---|\n| 409 | `already_sent` | Sent before | Stop |\n{$row}\n\n## Next\n";

    expect(errorTableFaults($doc))->toBe($fault === '' ? [] : [$fault]);
})->with([
    'a good one' => ['| 404 | `gone` | It went, a \\| b | Say so |', ''],
    'the same code again' => ['| 422 | `already_sent` | Again | Stop |', 'already_sent stands in two rows'],
    'a cell missing' => ['| 404 | `gone` | It went |', 'not a row of the table: | 404 | `gone` | It went |'],
    'an empty cell' => ['| 404 | `gone` | | Say so |', 'not a row of the table: | 404 | `gone` | | Say so |'],
    'no status' => ['| 4O4 | `gone` | It went | Say so |', 'not a row of the table: | 4O4 | `gone` | It went | Say so |'],
    'a code without its marks' => ['| 404 | gone | It went | Say so |', 'not a row of the table: | 404 | gone | It went | Say so |'],
]);

it('has every code of the program in the contract', function () {
    // The contract is every page of it: API.md, API_ASSIST.md, and one a new door brings.
    $docs = implode("\n", array_map(file_get_contents(...), glob(dirname(__DIR__, 4).'/docs/*API*.md') ?: []));
    $codes = programErrorCodes(app_path());

    // The search finds what the program says; a pattern that found nothing would pass everything.
    expect($codes)->toHaveKeys(['not_found', 'already_sent', 'server_error', 'label_not_found', 'upload_refused', 'budget_exhausted'])
        ->and(undocumentedErrorCodes($codes, $docs))->toBe([])
        // A code the contract loses, or a new one it never got, is named.
        ->and(undocumentedErrorCodes($codes, str_replace('already_sent', 'another_word', $docs)))->toBe(['already_sent'])
        ->and(undocumentedErrorCodes([...$codes, 'brand_new' => 'New.php'], $docs))->toBe(['brand_new'])
        // An exception the program no longer has goes from the list too.
        ->and(array_values(array_diff(ENVELOPE_INNER_CODES, array_keys($codes))))->toBe([]);
});

it('answers 403 budget_exceeded when the monthly limit is reached', function () {
    app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
    UsageLedgerEntry::query()->create([
        'user_id' => $this->device->user_id, 'source' => 'device', 'report_id' => 'seed-limit', 'use_case' => 'dictation',
        'provider' => 'assemblyai', 'duration_ms' => 120_000, 'channels' => 1, 'billed_ms' => 120_000,
        'unit_price_usd' => 0.45, 'cost_usd' => 0.015, 'billable' => true, 'occurred_at' => now(),
    ]);

    $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertExactJson([
        'message' => 'Monthly transcription limit reached', 'code' => 'budget_exceeded',
    ]);
});

it('answers 422 verification_failed when the assembled file does not verify', function () {
    $flow = $this->uploadRecording($this->bytes, [], ['sha256' => str_repeat('0', 64)]);

    $flow['complete']->assertStatus(422)->assertExactJson([
        'message' => 'The uploaded file did not match its checksum. Send it again.', 'code' => 'verification_failed',
    ]);
});

it('lists field errors only on validation failures', function () {
    $response = $this->postJson('/api/sessions', ['client_ref' => '', 'source_app' => 'fax'])->assertStatus(422);

    expect($response->json('code'))->toBe('validation_failed')
        ->and($response->json('errors'))->toHaveKeys(['client_ref', 'source_app', 'started_at']);
    expect($this->getJson('/api/sessions/'.ENVELOPE_MISSING_ID)->json())->not->toHaveKey('errors');
});

it('keeps the missing chunks next to the code when an upload is incomplete', function () {
    $created = $this->createSession($this->bytes)->assertCreated();

    $this->postJson('/api/recordings/'.$created->json('recordings.0.id').'/complete')
        ->assertStatus(422)
        ->assertExactJson(['message' => 'Upload is incomplete.', 'code' => 'upload_incomplete', 'missing_chunks' => [0]]);
});

it('answers a missing chunk index header with validation_failed', function () {
    $created = $this->createSession($this->bytes)->assertCreated();

    $this->postChunk((string) $created->json('recordings.0.id'), null, $this->bytes)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['index']);
});

it('gives the same generic 404 for every model, never the model class', function (string $uri, string $code, string $message) {
    $response = $this->getJson(str_replace('{id}', ENVELOPE_MISSING_ID, $uri))->assertNotFound();

    $response->assertExactJson(['message' => $message, 'code' => $code]);
})->with([
    'session' => ['/api/sessions/{id}', 'session_not_found', 'Session not found.'],
    'recording' => ['/api/recordings/{id}', 'recording_not_found', 'Recording not found.'],
    'transcript' => ['/api/transcripts/{id}', 'transcript_not_found', 'Transcript not found.'],
    'route' => ['/api/nothing/{id}', 'not_found', 'Not found.'],
]);

it('always sends Retry-After with a 429, on every limiter', function () {
    $sttBlocked = produceError($this, 'rate_limited')->assertStatus(429);
    expect((int) $sttBlocked->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($sttBlocked->headers->get('X-RateLimit-Limit'))->toBe('30')
        ->and($sttBlocked->json())->toBe(['message' => 'Too Many Attempts.', 'code' => 'rate_limited']);

    $this->flushHeaders();
    foreach (range(1, 5) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->postJson('/api/devices/register', ['pairing_code' => 'AAAA-AAAA', 'name' => 'x', 'platform' => 'android']);
    }
    $pairingBlocked = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->postJson('/api/devices/register', ['pairing_code' => 'AAAA-AAAA', 'name' => 'x', 'platform' => 'android']);
    $pairingBlocked->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    expect((int) $pairingBlocked->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('hides the details of an unexpected server error', function () {
    Route::middleware('api')->get('api/__test-failure', fn () => throw new RuntimeException('database password in App\\Models\\Secret'));

    $response = $this->getJson('/api/__test-failure')->assertStatus(500);

    expect($response->json())->toBe(['message' => 'Server Error', 'code' => 'server_error']);
    expectNoInternals($response);
});

it('leaves console pages to the console', function () {
    $response = $this->flushHeaders()->get('/admin/no-such-page');

    expect($response->getStatusCode())->toBeIn([302, 404])
        ->and((string) $response->getContent())->not->toContain('"code"');
});
