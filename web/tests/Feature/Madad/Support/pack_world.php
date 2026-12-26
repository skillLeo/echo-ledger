<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\ClientTopic;
use App\Models\Transcript;
use App\Models\User;
use App\Providers\MadadServiceProvider;
use App\Services\InterfaceFlags;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\Where;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';
require_once dirname(__DIR__, 2).'/Assist/Support/assist_helpers.php';

/*
| An invented client for the tests of the call pack and of the page before a call: three calls in December, a quotation, a
| price both sides agreed on, a promise made twice, two private rules. It is the example of docs/MADAD_PACK.md.
*/

/** A finished call of [$file] with its words and its sound; read for facts unless [$read] is false. */
function packCall(Client $file, string $at, bool $read = true, SourceApp $app = SourceApp::Zoom): CaptureSession
{
    $call = CaptureSession::factory()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id,
        'source_app' => $app, 'started_at' => packTime($at), 'ended_at' => packTime($at)->addMinutes(30), 'status' => SessionStatus::Completed]);
    $call->recordings()->create(['role' => 'primary', 'mime' => 'audio/ogg', 'channels' => 2, 'declared_size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10,
        'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => UploadStatus::Ready, 'stored_path' => 'x/'.$call->id]);
    $words = factsTranscript($call);
    if ($read) {
        packRead($call, $words);
    }

    return $call->refresh();
}

/** A time as the clock in Riyadh shows it. */
function packTime(string $at): Carbon
{
    return Carbon::parse($at, 'Asia/Riyadh')->utc();
}

function packRead(CaptureSession $call, ?Transcript $words = null, string $state = 'read'): ClientFactSource
{
    return ClientFactSource::query()->create(['client_id' => $call->client_id, 'source_type' => 'call', 'capture_session_id' => $call->id,
        'transcript_id' => ($words ?? $call->finalTranscript)->id, 'state' => $state, 'happened_at' => $call->started_at, 'read_at' => now()]);
}

/**
 * @param  array<string, string>  $names
 * @param  array<string, list<string>>  $words
 */
function packTopic(Client $file, string $slug, string $kind, array $names, array $words = [], string $madeBy = 'ai'): ClientTopic
{
    return ClientTopic::query()->create(['client_id' => $file->id, 'slug' => $slug, 'kind' => $kind, 'names' => $names, 'words' => $words, 'made_by' => $madeBy]);
}

/**
 * Something said in [$call] at [$ms] of its clock, by them unless [$fact] says otherwise.
 *
 * @param  array<string, mixed>  $fact
 */
function packSaid(CaptureSession $call, ?ClientTopic $topic, int $ms, string $quote, array $fact = []): ClientFact
{
    return ClientFact::query()->create([
        'client_id' => $call->client_id, 'topic_id' => $topic?->id, 'kind' => $topic->kind ?? 'other', 'status' => 'said', 'said_by' => 'them', 'speaker' => 'Client',
        'source_type' => $call->source_app === SourceApp::VoiceNote ? 'voice_note' : 'call', 'capture_session_id' => $call->id, 'transcript_id' => $call->finalTranscript->id, 'segment_index' => 0,
        'start_ms' => $ms, 'end_ms' => $ms + 3000, 'quote' => $quote, 'language' => 'en', 'happened_at' => $call->started_at->copy()->addMilliseconds($ms), 'made_by' => 'after_call', ...$fact,
    ]);
}

/**
 * A price both sides said yes to in [$call], and the person said "Right" an hour later.
 *
 * @param  array<string, mixed>  $fact
 */
function packDeal(CaptureSession $call, ClientTopic $topic, int $ms, string $quote, int|float $amount, array $fact = []): ClientFact
{
    return packSaid($call, $topic, $ms, $quote, ['status' => 'agreed', 'closed_by' => 'user', 'verdict' => 'right', 'confirmed_at' => $call->started_at->copy()->addHour(),
        'value' => ['kind' => 'amount', 'value' => $amount, 'unit' => 'riyal'],
        'answer' => ['segment_index' => 1, 'said_by' => 'me', 'quote' => 'Yes, agreed.', 'start_ms' => $ms + 4000, 'end_ms' => $ms + 5500], ...$fact]);
}

/** @param  array<string, mixed>  $fact */
function packWritten(ClientFile $paper, ClientTopic $topic, int $page, string $quote, array $fact): ClientFact
{
    return ClientFact::query()->create(['client_id' => $paper->client_id, 'topic_id' => $topic->id, 'kind' => $topic->kind, 'status' => 'said', 'source_type' => 'document',
        'client_file_id' => $paper->id, 'line_ref' => "P{$page}:L4", 'page' => $page, 'quote' => $quote, 'language' => 'en', 'happened_at' => $paper->created_at, 'made_by' => 'after_call', ...$fact]);
}

/** What somebody else does at the very moment a pack is made: [$then] runs once, right after the first question to the database that [$is] knows. */
function packMeanwhile(Closure $is, Closure $then): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $is, $then): void {
        if (! $done && $is($query)) {
            $done = true;
            $then();
        }
    });
}

/** "We cancel it", as the gates write it: a yes of the other side, and it waits for the person. */
function packCalledOff(CaptureSession $call, ClientTopic $topic, string $by = 'them'): ClientFact
{
    return packSaid($call, $topic, 1000, 'We cancel it.', ['kind' => 'scope', 'status' => 'accepted', 'said_by' => $by, 'value' => ['kind' => 'scope', 'value' => 'cancelled'],
        'answer' => ['said_by' => $by === 'me' ? 'them' : 'me', 'quote' => 'Yes, agreed.', 'start_ms' => 5000]]);
}

/**
 * "Cancelled" as the gates keep it when nobody is known to have said it, and the newest word about its topic.
 *
 * @return array<string, mixed>
 */
function packOff(): array
{
    return ['kind' => 'scope', 'status' => 'said', 'said_by' => null, 'speaker' => null, 'value' => ['kind' => 'scope', 'value' => 'cancelled'], 'happened_at' => packTime('2026-12-24 10:00')];
}

/**
 * From here on the person has said "Right" to everything that is said or offered, in calls and in papers. Not to a line that nobody
 * is known to have said, and not to one that calls something off. What nobody has looked at: NotLookedAtTest.
 */
function packAllLookedAt(): void
{
    ClientFact::creating(static function (ClientFact $fact): void {
        if (in_array($fact->status, ['said', 'offered'], true) && ! $fact->isChecked() && ! OpenPoints::isCalledOff($fact) && ($fact->said_by !== null || $fact->source_type === 'document')) {
            $fact->fill(['verdict' => 'right', 'confirmed_at' => $fact->happened_at]);
        }
    });
}

/**
 * The whole story, on 25 December 2026 at eleven in Riyadh, with a call that runs now and has no file yet.
 *
 * @return array{user: User, file: Client, calls: array<string, CaptureSession>, paper: ClientFile, topics: array<string, ClientTopic>, facts: array<string, ClientFact>, rules: array<string, string>, now: CaptureSession}
 */
function packStory(): array
{
    test()->travelTo(packTime('2026-11-20 09:00:00'));
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $user->id, 'name' => 'James · Harbor Foods', 'kind' => 'client']);
    $paper = ClientFile::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $user->id, 'client_id' => $file->id, 'name' => 'Quotation-v2.pdf', 'mime' => 'application/pdf',
        'size_bytes' => 1200, 'status' => 'ready', 'pages' => 2, 'path' => 'x', 'text' => 'x']);
    ClientFactSource::query()->create(['client_id' => $file->id, 'source_type' => 'document', 'client_file_id' => $paper->id, 'state' => 'read']);
    $file->contacts()->create(['name' => 'James Carter', 'phone' => '+44 20 7946 0000', 'language' => 'en']);
    $file->keyterms()->create(['term' => 'Harbor Foods']);
    Where::say($file, ['country' => 'GB', 'city' => 'london']);
    $topics = [
        'website' => packTopic($file, 'website', 'price', ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], ['en' => ['website', 'site'], 'ar' => ['الموقع', 'الويب سايت'], 'ur' => ['ویب سائٹ', 'سائٹ']]),
        'app' => packTopic($file, 'mobile-app', 'price', ['en' => 'Mobile app', 'ar' => 'التطبيق', 'ur' => 'موبائل ایپ'], ['en' => ['app', 'mobile app'], 'ar' => ['التطبيق'], 'ur' => ['ایپ']]),
        'payment' => packTopic($file, 'first-payment', 'payment', ['en' => 'First payment', 'ar' => 'الدفعة الأولى', 'ur' => 'پہلی ادائیگی'], ['en' => ['first payment', 'advance'], 'ar' => ['الدفعة الأولى', 'مقدم']]),
        'logo' => packTopic($file, 'logo-payment', 'promise', ['en' => 'Logo payment', 'ar' => 'دفعة الشعار', 'ur' => 'لوگو کی ادائیگی']),
        'discount' => packTopic($file, 'discount', 'price', ['en' => 'Discount', 'ar' => 'الخصم'], ['en' => ['discount', 'less'], 'ar' => ['خصم']], 'user'),
    ];
    packWritten($paper, $topics['website'], 1, 'Website 5,500 SAR', ['value' => ['kind' => 'amount', 'value' => 5500, 'unit' => 'SAR']]);
    $facts = ['app' => packWritten($paper, $topics['app'], 2, 'Mobile app: separate price.', ['kind' => 'scope', 'value' => ['kind' => 'scope', 'value' => 'own_price']])];
    $rules = ['website' => factsRule(['client' => $file], ['topic_id' => $topics['website']->id, 'text' => 'Never below 4,321 riyals'])->id];
    $rules['discount'] = factsRule(['client' => $file], ['topic_id' => $topics['discount']->id, 'text' => 'No discount over 700', 'op' => 'at_most', 'value' => ['kind' => 'amount', 'value' => 700, 'unit' => 'SAR']])->id;

    test()->travelTo(packTime('2026-12-25 11:00:00'));
    $calls = ['first' => packCall($file, '2026-12-01 14:57:28'), 'second' => packCall($file, '2026-12-08 10:00:00'), 'third' => packCall($file, '2026-12-15 10:00:00')];
    $facts['website'] = packDeal($calls['first'], $topics['website'], 872_000, 'Five thousand for the website is fine.', 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'tax' => 'plus']]);
    packSaid($calls['first'], $topics['logo'], 1_204_000, 'I will pay for the logo next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-13']]);
    $facts['payment'] = packSaid($calls['second'], $topics['payment'], 370_000, 'Fifty percent before we start.', ['status' => 'offered', 'said_by' => 'me', 'speaker' => 'Me', 'value' => ['kind' => 'percent', 'value' => 50]]);
    $facts['logo'] = packSaid($calls['third'], $topics['logo'], 224_000, 'The logo, next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27']]);
    $now = CaptureSession::factory()->open()->create(['user_id' => $user->id, 'workspace_id' => $file->workspace_id]);

    return compact('user', 'file', 'calls', 'paper', 'topics', 'facts', 'rules', 'now');
}

/** What the relay gets when it asks for the pack of [$fileId] in [$callId]; null leaves one of them out. */
function packAsk(?string $callId, ?string $fileId): TestResponse
{
    $uri = '/api/internal/madad/calls/pack';
    $body = (string) json_encode(array_filter(['call' => $callId, 'file_id' => $fileId], static fn (?string $part): bool => $part !== null));

    return test()->call('POST', $uri, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $uri, $body)), $body);
}

/** Opens Madad's doors with the files of its cards, for everyone. */
function packDoor(): void
{
    config(['madad.open' => true]);
    MadadServiceProvider::load(base_path('routes/madad'));
    Route::getRoutes()->refreshNameLookups();
    foreach ([InterfaceFlags::MD_CHECK, InterfaceFlags::MD_WINDOW, InterfaceFlags::MD_PEOPLE] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
}
