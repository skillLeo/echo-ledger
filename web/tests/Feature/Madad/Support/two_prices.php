<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\Saver;
use App\Services\Madad\TwoValues;

require_once __DIR__.'/../../Facts/Support/fact_world.php';

/*
| Calls in which a model gives two prices to one thing, read to the end: through the gates and the saver into the file. All
| people, things and prices are invented.
*/

/** The things of these calls, what each costs in the languages of the calls, and what the other side says to it. */
const PRICED = [
    'printer' => ['names' => ['en' => 'Printer', 'ar' => 'الطابعة', 'ur' => 'پرنٹر'], 'costs' => ['en' => 'The printer is 1,200 riyals.', 'ar' => 'سعر الطابعة 1200 ريال.', 'ur' => 'پرنٹر 1200 ریال کا ہے۔', 'ur-Latn' => 'printer 1200 riyal ka hai.']],
    'website' => ['names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], 'costs' => ['en' => 'The website is 1,200 riyals.', 'ar' => 'سعر الموقع 1200 ريال.', 'ur' => 'ویب سائٹ 1200 ریال کی ہے۔', 'ur-Latn' => 'website 1200 riyal ki hai.']],
    'app' => ['names' => ['en' => 'App', 'ar' => 'التطبيق', 'ur' => 'ایپ'], 'costs' => ['en' => 'The app is 1,200 riyals.', 'ar' => 'سعر التطبيق 1200 ريال.', 'ur' => 'ایپ 1200 ریال کی ہے۔', 'ur-Latn' => 'app 1200 riyal ki hai.']],
    'kitchen' => ['names' => ['en' => 'Kitchen', 'ar' => 'المطبخ', 'ur' => 'کچن'], 'costs' => ['en' => 'The kitchen is 1,200 riyals.']],
    'car' => ['names' => ['en' => 'Car', 'ar' => 'السيارة', 'ur' => 'گاڑی'], 'costs' => ['en' => 'The car is 1,200 riyals.']],
    'contract' => ['names' => ['en' => 'Contract', 'ar' => 'العقد', 'ur' => 'معاہدہ'], 'costs' => ['en' => 'The contract is 1,200 riyals.']],
    'maths' => ['names' => ['en' => 'Maths', 'ar' => 'الرياضيات', 'ur' => 'ریاضی'], 'costs' => ['en' => 'Maths is 1,200 riyals.']],
];

const PRICED_1200 = ['en' => '1,200 riyals', 'ar' => '1200 ريال', 'ur' => '1200 ریال', 'ur-Latn' => '1200 riyal'];

/** The price of something else, that the model gives to the thing. */
const OTHER_340 = ['en' => '340 riyals', 'ar' => '340 ريال', 'ur' => '340 ریال', 'ur-Latn' => '340 riyal'];

const PRICED_WELL = ['en' => 'Good.', 'ar' => 'طيب.', 'ur' => 'اچھا۔', 'ur-Latn' => 'acha.'];

const PRICED_YES = ['en' => 'Okay, agreed.', 'ar' => 'تمام، اتفقنا.', 'ur' => 'ٹھیک ہے، منظور ہے۔', 'ur-Latn' => 'theek hai, manzoor hai.'];

/** @return array{user: User, client: Client} a new file of [$user] */
function pricedFile(User $user): array
{
    return ['user' => $user, 'client' => Client::factory()->create(['user_id' => $user->id])];
}

function pricedDoor(array $file): ProjectFacts
{
    return ProjectFacts::of($file['client']->id, (int) $file['client']->workspace_id, (int) $file['user']->id);
}

/**
 * One more finished call of [$file], read to its end. A line is what our user says; one that begins with "them: " is the other
 * side's. The model gives every price to [$thing].
 *
 * @param  list<string>  $lines
 * @param  list<array{0: int, 1: string, 2?: int}>  $prices  the number of the line, its words of the price, and the line with a yes to it
 * @return array{session: CaptureSession, taken: array<string, mixed>}
 */
function pricedCall(array $file, string $thing, string $language, array $lines, array $prices, int $daysAgo = 30, ?CaptureSession $again = null, string $kind = 'price'): array
{
    $session = $again ?? CaptureSession::factory()->create(['user_id' => $file['user']->id, 'client_id' => $file['client']->id, 'workspace_id' => $file['client']->workspace_id,
        'started_at' => now()->subDays($daysAgo), 'ended_at' => now()->subDays($daysAgo)->addMinutes(10)]);
    $transcript = $again?->finalTranscript ?? factsTranscript($session);
    $transcript->update(['language' => $language, 'segments' => array_map(static function (string $line, int $n) use ($language): array {
        $isTheirs = str_starts_with($line, 'them: ');

        return ['channel' => $isTheirs ? 2 : 1, 'speaker' => $isTheirs ? 'Client' : 'Me', 'start_ms' => $n * 60_000, 'end_ms' => $n * 60_000 + 4000, 'text' => $isTheirs ? substr($line, 6) : $line, 'language' => $language];
    }, $lines, array_keys($lines))]);
    $segments = $transcript->refresh()->segments;
    $door = pricedDoor($file);
    $taken = $door->takeToRead(['source_type' => 'call', 'capture_session_id' => $session->id, 'transcript_id' => $transcript->id, 'happened_at' => $session->started_at],
        ['text_hash' => hash('sha256', json_encode($segments).microtime()), 'reader' => 'kf-1', 'prompt' => 'p-1']) ?? throw new LogicException('Taken already.');
    pricedSaved($file, $session, $taken, $thing, $prices, kind: $kind);

    return ['session' => $session, 'taken' => $taken];
}

/** What the model says about some lines of a call goes through the gates into the file. */
function pricedSaved(array $file, CaptureSession $session, array $taken, string $thing, array $prices, bool $first = true, bool $last = true, string $kind = 'price'): ?int
{
    $door = pricedDoor($file);
    $transcript = $session->finalTranscript()->firstOrFail();
    $lines = Lines::ofCall($transcript->segments);
    $topics = array_map(NamedTopic::known(...), array_column($door->topics(), null, 'id'));
    $key = array_find_key($topics, static fn (NamedTopic $topic): bool => $topic->kind === $kind && $topic->names['en'] === PRICED[$thing]['names']['en']) ?? 'it';
    $topics[$key] ??= NamedTopic::fresh($kind, PRICED[$thing]['names'], [], $lines) ?? throw new LogicException('The call does not name it.');
    $claims = array_map(static fn (array $price): Claim => new Claim('L'.($price[0] + 1), $price[1], $kind, 'offered', topic: (string) $key,
        yesRef: isset($price[2]) ? 'L'.($price[2] + 1) : null, yesQuote: isset($price[2]) ? $lines[$price[2]]->text : null), $prices);
    $said = (new Claims($claims, $topics))->where($lines);

    return (new Saver)->save($door, $taken, $said, Gates::run('call', $lines, $said->claims, $session->started_at), fn (Found $found): array => [
        'capture_session_id' => $session->id, 'transcript_id' => $transcript->id, 'made_by' => 'after_call',
        'happened_at' => $session->started_at->copy()->addMilliseconds((int) $found->quote->line->startMs),
    ], null, $first, $last);
}

/** @return list<string> every price of [$file] in the order it was said: "printer 1200 offered", with "waits" when the person is to say which one is right */
function pricedRows(array $file): array
{
    $slugs = array_column(pricedDoor($file)->topics(), 'slug', 'id');

    return ClientFact::acrossPeople()->where('client_id', $file['client']->id)->orderBy('happened_at')->orderBy('id')->get()
        ->map(static fn (ClientFact $fact): string => implode(' ', array_filter([str_replace('-price', '', $slugs[$fact->topic_id] ?? '-'), $fact->value['value'] ?? '?', $fact->status,
            match ($fact->proof_state) {
                'ok' => null, 'changed' => 'waits', default => $fact->proof_state
            }, $fact->replaced_at === null ? null : 'behind', $fact->verdict])))->all();
}

/** @return array{deal: int|float|null, last: int|float|null} what the next call knows about the price of [$thing] */
function pricedPack(array $file, string $thing): array
{
    $topic = array_column(CallPack::of($file['client'])['topics'], null, 'id')["{$thing}-price"] ?? [];
    $known = Known::of($file['client']->fresh());
    $stands = array_find($known->facts, static fn (array $fact): bool => ($known->topics[$fact['topic_id'] ?? '']['slug'] ?? null) === "{$thing}-price" && $fact['kind'] === 'price' && $fact['value'] !== null);
    $isDeal = $stands !== null && $stands['id'] === ($topic['deal']['fact_id'] ?? null);
    $moment = static fn (array $fact): array => [$fact['happened_at'], $fact['source']['start_ms'] ?? null];
    $isOlder = $stands !== null && array_any($known->doubts, static fn (array $fact): bool => $fact['topic_id'] === $stands['topic_id'] && $moment($fact) > $moment($stands));
    // The pack has the number only once somebody has looked at it, and while no newer price waits for the person.
    expect($topic['last']['value']['value'] ?? null)->toBe($stands === null || $isDeal || $isOlder || ! $stands['checked'] ? null : $stands['value']['value']);

    return ['deal' => $topic['deal']['value']['value'] ?? null, 'last' => $isDeal ? null : $stands['value']['value'] ?? null];
}

/** @return list<int|float>|null the two prices the person is asked about, the newer one first */
function pricedAsked(array $file): ?array
{
    $asked = TwoValues::ask(Known::of($file['client']->fresh()));

    return $asked === null ? null : array_map(static fn (array $fact): int|float => $fact['value']['value'], $asked['facts']);
}
