<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\ClientRule;
use App\Models\ClientSentences;
use App\Models\ClientTopic;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Madad\Where;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Projects with facts for the tests: one of them (factsWorld, factsFill), or two of everything with marker words
| (factsTwoOfEverything). Invented people and words only.
*/

/** The migration of these tables, to take it away and bring it back inside a test. */
function factsMigration(): object
{
    return require database_path('migrations/2027_03_01_000001_create_client_facts_tables.php');
}

/**
 * A project of [$user] (a new person when null) with one finished call of two months ago, its final transcript and one
 * file.
 *
 * @param  array<string, mixed>  $project
 * @return array{user: User, client: Client, session: CaptureSession, transcript: Transcript, file: ClientFile}
 */
function factsWorld(?User $user = null, array $project = []): array
{
    $user ??= User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id, 'name' => 'Invented Trading '.Str::random(6), ...$project]);
    $session = CaptureSession::factory()->create(['user_id' => $user->id, 'client_id' => $client->id, 'workspace_id' => $client->workspace_id,
        'started_at' => now()->subDays(60), 'ended_at' => now()->subDays(60)->addMinutes(10)]);

    return [
        'user' => $user,
        'client' => $client,
        'session' => $session,
        'transcript' => factsTranscript($session),
        'file' => ClientFile::query()->create([
            'workspace_id' => $client->workspace_id, 'user_id' => $user->id, 'client_id' => $client->id, 'name' => 'Quotation.pdf',
            'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'text' => "=== Page 1 ===\nWebsite 5,000 SAR",
        ]),
    ];
}

function factsTranscript(CaptureSession $session): Transcript
{
    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => 'x', 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'The website is five thousand riyals'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Yes, agreed'],
        ]]);
}

/**
 * A fact both sides said yes to in the call of [$w]; the person tapped "Right" after it. With another status nobody
 * closed it.
 *
 * @param  array<string, mixed>  $attributes
 */
function factsFact(array $w, array $attributes = []): ClientFact
{
    $deal = in_array($attributes['status'] ?? 'agreed', ClientFact::DEAL_STATUSES, true);

    return ClientFact::query()->create([
        'client_id' => $w['client']->id, 'kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'],
        'status' => 'agreed', 'closed_by' => $deal ? 'user' : null, 'said_by' => 'me', 'speaker' => 'Me', 'source_type' => 'call', 'capture_session_id' => $w['session']->id,
        'transcript_id' => $w['transcript']->id, 'segment_index' => 0, 'start_ms' => 0, 'end_ms' => 1000, 'quote_start' => 15, 'quote_end' => 35,
        'quote' => 'five thousand riyals', 'answer' => ['segment_index' => 1, 'start_ms' => 1500, 'quote' => 'Yes, agreed'],
        'language' => 'en', 'happened_at' => now()->subDay(), 'made_by' => 'after_call', 'reader' => 'kf-1',
        ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function factsDocumentFact(array $w, array $attributes = []): ClientFact
{
    return factsFact($w, ['source_type' => 'document', 'said_by' => null, 'speaker' => null, 'capture_session_id' => null, 'transcript_id' => null,
        'segment_index' => null, 'start_ms' => null, 'end_ms' => null, 'answer' => null, 'status' => 'said', 'client_file_id' => $w['file']->id,
        'page' => 1, 'line_ref' => 'P1:L1', 'quote' => 'Website 5,000 SAR', ...$attributes]);
}

function factsTopic(array $w, string $slug = 'website-price', string $kind = 'price', string $name = 'Website'): ClientTopic
{
    return ClientTopic::query()->create(['client_id' => $w['client']->id, 'slug' => $slug, 'kind' => $kind,
        'names' => ['en' => $name, 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], 'made_by' => 'code']);
}

/** @param  array<string, mixed>  $attributes */
function factsRule(array $w, array $attributes = []): ClientRule
{
    return ClientRule::query()->create(['client_id' => $w['client']->id, 'kind' => 'price', 'op' => 'at_least',
        'value' => ['kind' => 'amount', 'value' => 4321, 'unit' => 'SAR'], 'text' => 'Never below 4,321 riyals', ...$attributes]);
}

/**
 * What the card and the client's page show, in English and Arabic.
 *
 * @return array<string, array{from: string, when: string, points: list<array{0: string, 1: string}>}>
 */
function factsShown(string $website = '5,000'): array
{
    return [
        'en' => ['from' => 'Khalid', 'when' => 'Tuesday 5 January 2027, 8:00 AM', 'points' => [['Website', "{$website} SAR"], ['First payment', '50% before the work starts']]],
        'ar' => ['from' => 'خالد', 'when' => 'الثلاثاء 5 يناير 2027، 8:00 ص', 'points' => [['الموقع', "{$website} ريال"], ['الدفعة الأولى', '50% قبل بدء العمل']]],
    ];
}

/**
 * A version both sides said yes to in the call of [$w].
 *
 * @param  array<string, mixed>  $attributes  `shown` and `points` make its text
 */
function factsAgreement(array $w, array $attributes = []): ClientAgreement
{
    ['shown' => $shown, 'points' => $points] = $attributes + ['shown' => factsShown(), 'points' => []];

    return ClientAgreement::query()->create(['client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id, 'status' => 'agreed',
        'text' => ClientAgreement::exactText($attributes['version'] ?? 1, $shown, $points), 'agreed_at' => now(), ...Arr::except($attributes, ['shown', 'points'])]);
}

/** @param  array<string, mixed>  $attributes */
function factsSource(array $w, array $attributes = []): ClientFactSource
{
    return ClientFactSource::query()->create(['client_id' => $w['client']->id, 'source_type' => 'call', 'capture_session_id' => $w['session']->id,
        'transcript_id' => $w['transcript']->id, 'state' => 'read', 'kept' => 2, 'dropped' => ['quote' => 1], 'happened_at' => now()->subDay(), 'read_at' => now(), ...$attributes]);
}

/**
 * Every kind of row for the project of [$w]: topics with a cover, facts from a call, a file, the web and the person
 * (one replaced by another), a rule, two versions of an agreement, the two sources that were read, where the person is and a sentence for the next call. Every text
 * holds a marker word of this project ([$name]: MARKTOPIC…, MARKFACT…, MARKRULE…, MARKDEAL…, MARKASK…), so a leak says where it is from.
 *
 * @return array{topics: list<string>, facts: list<string>, rules: list<string>, agreements: list<string>, sources: list<string>}
 */
function factsFill(array $w, string $name = 'ONE'): array
{
    $everything = factsTopic($w, 'everything', 'scope', "MARKTOPIC{$name} all");
    $site = factsTopic($w, 'website-price', 'price', "MARKTOPIC{$name} site");
    $everything->cover($site);
    $deal = ['shown' => ['en' => ['from' => 'Khalid', 'when' => 'Tuesday 5 January 2027, 8:00 AM', 'points' => [["MARKDEAL{$name} website", '5,000 SAR']]]],
        'points' => [['topic' => $site->id]], 'lines' => ['yes' => ['quote' => "MARKDEAL{$name} yes"]], 'client_note' => "MARKDEAL{$name} note"];
    $v1 = factsAgreement($w, $deal);
    $v2 = factsAgreement($w, ['root_id' => $v1->id, 'previous_id' => $v1->id, 'version' => 2, ...$deal]);
    $words = ['topic_id' => $site->id, 'quote' => "MARKFACT{$name} five thousand riyals", 'answer' => ['segment_index' => 1, 'quote' => "MARKFACT{$name} yes"]];
    $noCall = ['capture_session_id' => null, 'transcript_id' => null];
    $new = factsFact($w, ['agreement_id' => $v2->id, 'closed_by' => 'read_back', 'happened_at' => now()->subHour(), ...$words]);
    $facts = [
        $new,
        factsFact($w, ['agreement_id' => $v1->id, 'closed_by' => 'read_back', 'happened_at' => now()->subDays(9), 'replaced_at' => now(), 'replaced_by' => $new->id, ...$words]),
        factsDocumentFact($w, ['topic_id' => $site->id, 'quote' => "MARKFACT{$name} on paper"]),
        factsFact($w, ['source_type' => 'web', 'source_url' => 'https://example.test/vat', 'status' => 'said', ...$noCall, ...$words]),
        factsFact($w, ['source_type' => 'user', 'made_by' => 'user', 'confirmed_at' => now(), 'happened_at' => now()->subDays(20), ...$noCall, ...$words]),
    ];
    $rule = factsRule($w, ['topic_id' => $site->id, 'text' => "MARKRULE{$name} never below 4,321", 'value' => ['kind' => 'amount', 'value' => 4321, 'unit' => 'SAR', 'text' => "MARKRULE{$name}"]]);
    Where::say($w['client'], ['country' => 'PK', 'city' => 'karachi']);
    ClientSentences::query()->create(['client_id' => $w['client']->id, 'mark' => hash('sha256', $name), 'state' => 'written', 'items' => [['n' => 0, 'en' => "MARKASK{$name}?", 'ar' => 'x', 'ur' => 'x']]]);
    $sources = [factsSource($w), factsSource($w, ['source_type' => 'document', 'capture_session_id' => null, 'transcript_id' => null, 'client_file_id' => $w['file']->id])];

    return [
        'topics' => [$everything->id, $site->id],
        'facts' => array_map(fn (ClientFact $fact): string => $fact->id, $facts),
        'rules' => [$rule->id],
        'agreements' => [$v1->id, $v2->id],
        'sources' => array_map(fn (ClientFactSource $source): string => $source->id, $sources),
    ];
}

/**
 * Two of everything: people A and B, each with workspaces 1 and 2, each with files X and Y, all of them filled with
 * their own marker words (MARKFACTA1X …).
 *
 * @return array<string, array{user: User, client: Client, session: CaptureSession, transcript: Transcript, file: ClientFile, topics: list<string>, facts: list<string>, rules: list<string>, agreements: list<string>, sources: list<string>}>
 */
function factsTwoOfEverything(): array
{
    $files = [];
    foreach (['A', 'B'] as $person) {
        $user = User::factory()->create();
        $workspaces = [1 => (int) $user->current_workspace_id, 2 => app(Workspaces::class)->createFor($user, "Second {$person}")->id];
        foreach ($workspaces as $number => $workspaceId) {
            foreach (['X', 'Y'] as $letter) {
                $name = $person.$number.$letter;
                $w = factsWorld($user, ['workspace_id' => $workspaceId]);
                $files[$name] = $w + factsFill($w, $name);
            }
        }
    }

    return $files;
}

/**
 * The marker words of every file but [$name] that stand in [$answer]. A search that finds nothing proves nothing until
 * it found a word that is there: callers check the file's own marker too.
 *
 * @param  array<string, mixed>  $files
 * @return list<string>
 */
function factsForeignMarkers(mixed $answer, array $files, string $name): array
{
    $text = is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $found = [];
    foreach (array_diff(array_keys($files), [$name]) as $other) {
        foreach (['MARKTOPIC', 'MARKFACT', 'MARKRULE', 'MARKDEAL', 'MARKASK'] as $kind) {
            if (str_contains($text, $kind.$other)) {
                $found[] = $kind.$other;
            }
        }
    }

    return $found;
}

/** @return array<string, int> */
function factsCounts(string $clientId): array
{
    $topics = DB::table('client_topics')->where('client_id', $clientId)->pluck('id');

    return [
        'topics' => $topics->count(),
        'covers' => DB::table('client_topic_covers')->whereIn('topic_id', $topics)->count(),
        'facts' => DB::table('client_facts')->where('client_id', $clientId)->count(),
        'rules' => DB::table('client_rules')->where('client_id', $clientId)->count(),
        'agreements' => DB::table('client_agreements')->where('client_id', $clientId)->count(),
        'sources' => DB::table('client_fact_sources')->where('client_id', $clientId)->count(),
        'places' => DB::table('client_places')->where('client_id', $clientId)->count(),
        'sentences' => DB::table('client_sentences')->where('client_id', $clientId)->count(),
    ];
}

const FACTS_NONE = ['topics' => 0, 'covers' => 0, 'facts' => 0, 'rules' => 0, 'agreements' => 0, 'sources' => 0, 'places' => 0, 'sentences' => 0];
