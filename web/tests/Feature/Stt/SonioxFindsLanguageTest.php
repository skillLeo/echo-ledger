<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Stt\Drivers\SonioxDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording on Auto that Soniox hears first. Soniox names a language for every piece of a word. The language of the
 * recording is decided over all of it, as it is for Whisper (App\Stt\ChannelLanguage), never by its first word: a call in
 * Urdu that begins with "Okay" would else go to English's own engine, and its Urdu would be lost.
 */

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    [$this->device] = $this->enroll(platform: 'macos');
    foreach (['groq' => 'gsk_test_key_1234567890', 'soniox' => 'soniox-test-key-123456'] as $engine => $key) {
        app(CredentialVault::class)->put($engine, 'api_key', $key);
    }
    $this->configureAssemblyAi();
    app(SettingsRepository::class)->set('routing.final', [
        'en' => ['assemblyai', 'groq', 'soniox'], 'ur' => ['soniox', 'groq', 'assemblyai'], 'ar' => ['soniox', 'groq', 'assemblyai'],
        'other' => ['soniox', 'assemblyai', 'groq'], 'auto' => ['soniox', 'assemblyai', 'groq'],
    ]);
});

/**
 * One side as Soniox answers it: each line [language, words], [$pause] ms after the one before (from 1,000 on the app begins
 * a new line there).
 *
 * @param  list<array{0: ?string, 1: string}>  $lines
 * @return array<string, mixed>
 */
function sonioxSide(array $lines, int $pause = 7_000): array
{
    $tokens = [];
    $at = 0;
    foreach ($lines as [$language, $words]) {
        foreach (explode(' ', $words) as $word) {
            $tokens[] = ['text' => ' '.$word, 'start_ms' => $at, 'end_ms' => $at + 250, 'confidence' => 0.95] + ($language === null ? [] : ['language' => $language]);
            $at += 300;
        }
        $at += $pause;
    }

    return ['text' => 'x', 'tokens' => $tokens];
}

const FINDS_ENGLISH = 'I will send you the contract tomorrow morning';
const FINDS_URDU = 'میں کل صبح آپ کو قیمت بتا دوں گا';
const FINDS_GREETING = 'السَّلامُ عليكم ورحمة الله وبركاته،';
const FINDS_ARABIC = 'سوف أرسل لكم السعر غدا صباحا';

it('decides the language over the whole recording, not by its first word', function (array $sides, ?string $language, int $pause = 7_000) {
    $heard = array_map(fn (array $lines): array => sonioxSide($lines, $pause), $sides);
    expect(app(SonioxDriver::class)->normalize($heard)->language)->toBe($language);
})->with([
    'English' => [[[['en', FINDS_ENGLISH]]], 'en'],
    'Urdu' => [[[['ur', FINDS_URDU]]], 'ur'],
    'Arabic' => [[[['ar', FINDS_ARABIC]]], 'ar'],
    'Urdu that begins with "Okay"' => [[[['en', 'Okay'], ['ur', FINDS_URDU]]], 'ur'],
    'Arabic that begins with "Hello"' => [[[['en', 'Hello'], ['ar', FINDS_ARABIC]]], 'ar'],
    'Urdu after a whole English sentence' => [[[['en', FINDS_ENGLISH], ['ur', FINDS_URDU]]], 'ur'],
    'I speak English, my client Urdu' => [[[['en', FINDS_ENGLISH], ['en', FINDS_ENGLISH]], [['ur', FINDS_URDU]]], 'ur'],
    'English with one word taken for Urdu at the start' => [[[['ur', 'جی'], ['en', FINDS_ENGLISH]]], 'en'],
    'Urdu that Soniox calls Hindi' => [[[['hi', FINDS_URDU]]], 'ur'],
    'Urdu whose first word is taken for Persian' => [[[['fa', 'سلام'], ['ur', FINDS_URDU]]], 'ur'],
    'only another language: as Soniox names it' => [[[['fa', 'سلام حال شما چطور است']]], 'fa'],
    'mostly another language, and one English word' => [[[['fa', FINDS_URDU], ['fa', FINDS_URDU], ['en', 'Okay']]], 'fa'],
    'the same, and the English word comes first' => [[[['en', 'Okay'], ['pa', FINDS_URDU], ['pa', FINDS_URDU]]], 'pa'],
    'I speak English, my client is taken for Persian' => [[[['en', FINDS_ENGLISH], ['en', FINDS_ENGLISH]], [['fa', FINDS_URDU]]], 'fa'],
    'I speak Arabic, my client is taken for Persian' => [[[['ar', FINDS_ARABIC]], [['fa', FINDS_URDU]]], 'ar'],
    'I speak English, my client says one word taken for Persian' => [[[['en', FINDS_ENGLISH]], [['fa', 'سلام']]], 'en'],
    'a long English call with three words taken for Urdu' => [[[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ['ur', 'جی ہاں ٹھیک']]], 'en'],
    'a long English call with three sentences in Urdu' => [[[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ...array_fill(0, 3, ['ur', FINDS_URDU])]], 'ur'],
    'a long English side, and a client who says a whole sentence in Urdu' => [[array_fill(0, 60, ['en', FINDS_ENGLISH]), [['ur', FINDS_URDU]]], 'ur'],
    'a long English side, and a client of whom three words were taken for Urdu' => [[array_fill(0, 60, ['en', FINDS_ENGLISH]), [['ur', 'جی ہاں ٹھیک']]], 'en'],
    'the same three words taken for Persian' => [[array_fill(0, 60, ['en', FINDS_ENGLISH]), [['fa', 'جی ہاں ٹھیک']]], 'en'],
    'the same three words taken for Dutch' => [[array_fill(0, 60, ['en', FINDS_ENGLISH]), [['nl', 'ja dat klopt']]], 'en'],
    'a long Arabic side, and a client of whom three words were taken for Urdu' => [[array_fill(0, 60, ['ar', FINDS_ARABIC]), [['ur', 'جی ہاں ٹھیک']]], 'ar'],
    'a very long English call with twenty single words taken for Urdu' => [[array_merge(...array_fill(0, 20, [...array_fill(0, 50, ['en', FINDS_ENGLISH]), ['ur', 'جی']]))], 'en'],
    'I speak English, my client is taken for Persian in one sentence' => [[[['en', FINDS_ENGLISH], ['en', 'We can start on Monday']], [['fa', FINDS_URDU]]], 'fa'],
    'a long English call with one sentence taken for French' => [[[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ['fr', 'je vous envoie le contrat']]], 'en'],
    'an Arabic client who names many products in English, all without a pause' => [[[['ar', 'نحتاج نظام الكاميرات قبل الافتتاح'], ['en', 'Hikvision ColorVu camera eight megapixel network video recorder and the Ajax hub'], ['ar', 'مع التركيب'], ['en', 'please']]], 'ar', 0],
    'a long English call, and an Urdu sentence without a pause before it' => [[[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ['ur', FINDS_URDU], ['en', FINDS_ENGLISH.' and then we can sign it']]], 'ur', 0],
    'a long English call, and Urdu words one by one between the English ones' => [[[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ...array_merge(...array_fill(0, 12, [['ur', 'جی'], ['en', 'the price is']]))]], 'en', 0],
    'a long English call that begins with a greeting in Arabic' => [[[['ar', 'السلام عليكم'], ...array_fill(0, 60, ['en', FINDS_ENGLISH])]], 'en'],
    'the same, with the whole greeting' => [[[['ar', FINDS_GREETING], ...array_fill(0, 60, ['en', FINDS_ENGLISH])]], 'en'],
    'the greeting and its answer, on both sides, as Soniox writes them in Urdu' => [[[['ur', 'السلام علیکم ورحمۃ اللہ وبرکاتہ'], ...array_fill(0, 60, ['en', FINDS_ENGLISH])], [['ur', 'وعلیکم السلام ورحمۃ اللہ وبرکاتہ'], ['en', FINDS_ENGLISH]]], 'en'],
    'the greeting, and an Urdu call' => [[[['ar', FINDS_GREETING], ['ur', FINDS_URDU]]], 'ur'],
    'the greeting, and an Arabic call' => [[[['ar', FINDS_GREETING], ['ar', FINDS_ARABIC]]], 'ar'],
    'the greeting, and a call taken for Persian' => [[[['ar', FINDS_GREETING], ...array_fill(0, 60, ['fa', FINDS_URDU])]], 'fa'],
    'nothing but the greeting' => [[[['ar', FINDS_GREETING]]], 'ar'],
    'I speak English, and my client gives only short answers, in Urdu' => [[array_fill(0, 6, ['en', FINDS_ENGLISH]), array_fill(0, 8, ['ur', 'جی ہاں'])], 'ur'],
    'the same in Arabic' => [[array_fill(0, 6, ['en', FINDS_ENGLISH]), array_fill(0, 8, ['ar', 'نعم صحيح'])], 'ar'],
    'Urdu and English words by turns' => [[[...array_merge(...array_fill(0, 6, [['ur', 'یہ والا'], ['en', 'contract is ready']]))]], 'ur', 0],
    'a short English note with two words taken for Urdu' => [[[['en', 'Please call me'], ['ur', 'جی ہاں']]], 'en'],
    'the whole greeting, its answer, and a short English talk' => [[[['ar', FINDS_GREETING], ['en', 'Hello this is Adam']], [['ar', 'وعليكم السلام ورحمة الله وبركاته'], ['en', 'Hi Adam']]], 'en'],
    'only two words' => [[[['ur', 'جی ہاں']]], 'ur'],
    'Urdu with many English words' => [[[['en', FINDS_ENGLISH], ['en', FINDS_ENGLISH], ['ur', FINDS_URDU]]], 'ur'],
    'nothing named' => [[[[null, FINDS_ENGLISH]]], null],
    'nothing heard' => [[[]], null],
]);

it('leaves a French call French when Auto may pick French, and one sentence in it is Urdu', function () {
    app(SettingsRepository::class)->set('languages.auto_more', ['fr']);

    expect(app(SonioxDriver::class)->normalize([sonioxSide([...array_fill(0, 60, ['fr', 'je vous envoie le contrat demain matin']), ['ur', FINDS_URDU]])])->language)->toBe('fr');
});

it('keeps the language that was chosen', function () {
    expect(app(SonioxDriver::class)->normalize([sonioxSide([['en', FINDS_ENGLISH]])], 'ur')->language)->toBe('ur');
});

it('asks once more, as Urdu, when most of the call was taken for Persian and one word for English', function () {
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'soniox', 'duration_ms' => 60_000], ['channels' => 1, 'duration_ms' => 60_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted, 'language' => null, 'meta' => []]);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide([['fa', FINDS_URDU], ['fa', FINDS_URDU], ['en', 'Okay']])]));

    $again = Transcript::query()->findOrFail($transcript->id);
    expect($again->status)->toBe(TranscriptStatus::Pending)
        ->and($again->provider)->toBe('soniox') // never English's engine
        ->and($again->language)->toBe('ur')
        ->and($again->meta['forced_reason'])->toBe('not_allowed:fa');
});

it('leaves an Urdu call that begins in English with Soniox, and does not send it to the engine of English', function () {
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'soniox', 'duration_ms' => 60_000], ['channels' => 2, 'duration_ms' => 60_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted, 'language' => null,
        'meta' => ['route' => ['used' => 'soniox', 'wanted' => 'soniox', 'language' => null, 'fallback' => false]]]);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([
        sonioxSide([['en', FINDS_ENGLISH]]), sonioxSide([['ur', FINDS_URDU]]),
    ]));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and($kept->provider)->toBe('soniox')
        ->and($kept->language)->toBe('ur')
        ->and($kept->text)->toContain(FINDS_URDU)
        ->and($kept->meta)->not->toHaveKeys(['rerouted_from', 'forced_language']);
});

/*
 * Hindi letters: Soniox answers for a whole call at once, so a few lines in Hindi letters are far below a fifth of its
 * letters (App\Stt\ScriptCheck). They are looked for line by line on Auto, as Whisper's parts are.
 */

const FINDS_HINDI = 'मैं कल सुबह आपको कीमत बता दूंगा और फिर हम समझौते पर दस्तखत करेंगे';

/** A recording on Auto at Soniox, or the second run of one, forced to Urdu. */
function atSoniox(object $test, bool $second = false, ?string $picked = null): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $picked, 'final_provider' => 'soniox', 'duration_ms' => 60_000], ['channels' => 1, 'duration_ms' => 60_000]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted, 'language' => $second ? 'ur' : $picked,
        'meta' => $second ? ['forced_language' => 'ur', 'forced_reason' => 'devanagari'] : []]);
}

it('hears a long call again as Urdu when one sentence of it came in Hindi letters', function (array $lines) {
    $transcript = atSoniox($this);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide($lines)]));

    $again = Transcript::query()->findOrFail($transcript->id);
    expect($again->status)->toBe(TranscriptStatus::Pending)
        ->and($again->provider)->toBe('soniox')
        ->and($again->language)->toBe('ur')
        ->and($again->meta['forced_reason'])->toBe('devanagari');
})->with([
    'an Urdu call' => [[...array_fill(0, 60, ['ur', FINDS_URDU]), ['hi', FINDS_HINDI]]],
    'an English call with an Urdu client' => [[...array_fill(0, 60, ['en', FINDS_ENGLISH]), ['hi', FINDS_HINDI]]],
    'a short note of a few words' => [[['hi', 'जी बिल्कुल ठीक है']]],
]);

it('shows a mark instead of Hindi letters, and every other line as it was heard', function (bool $second, string $hindi) {
    $transcript = atSoniox($this, $second);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide([...array_fill(0, 60, ['ur', FINDS_URDU]), ['hi', $hindi]])], $transcript->language));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and($kept->language)->toBe('ur')
        ->and($kept->text)->not->toMatch('/\p{Devanagari}/u')
        ->and(array_slice(array_column($kept->segments, 'text'), 0, 60))->toBe(array_fill(0, 60, FINDS_URDU))
        ->and($kept->segments[60]['text'])->toBe(TranscriptStore::WRONG_SCRIPT_TEXT)
        ->and($kept->segments[60]['raw_text'])->toBe($hindi)
        ->and($kept->meta['script_warning'])->toBe('devanagari');
})->with([
    'the second run still wrote a sentence so' => [true, FINDS_HINDI],
    'a word or two in a long call are not worth a second run' => [false, 'जी हां'],
]);

it('marks a line with some Hindi letters in it and keeps its words', function (bool $second, string $line) {
    $transcript = atSoniox($this, $second);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide([...array_fill(0, 60, ['ur', FINDS_URDU]), ['ur', $line]])], $transcript->language));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and($kept->segments[60]['text'])->toBe($line)
        ->and($kept->segments[60]['uncertain'])->toBeTrue()
        ->and(array_filter(array_slice($kept->segments, 0, 60), fn (array $s): bool => isset($s['uncertain'])))->toBe([])
        ->and($kept->meta['script_warning'])->toBe('devanagari');
})->with([
    'one word, first run' => [false, FINDS_URDU.' जी'],
    'one word, second run' => [true, FINDS_URDU.' जी'],
    'a third of the line, second run' => [true, FINDS_URDU.' आपको कीमत बता'],
]);

it('keeps an Arabic call Arabic when one line of it came in Hindi letters, and marks the line', function (int $lines) {
    $transcript = atSoniox($this);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide([...array_fill(0, $lines, ['ar', FINDS_ARABIC]), ['hi', FINDS_HINDI]])]));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and($kept->language)->toBe('ar')
        ->and($kept->meta)->not->toHaveKey('forced_language')
        ->and(array_slice(array_column($kept->segments, 'text'), 0, $lines))->toBe(array_fill(0, $lines, FINDS_ARABIC))
        ->and($kept->segments[$lines]['text'])->toBe(TranscriptStore::WRONG_SCRIPT_TEXT)
        ->and($kept->meta['script_warning'])->toBe('devanagari');
})->with(['a long call' => [60], 'a short one' => [4]]);

it('does not send a long call to Groq again, which asks for each of its parts itself, and marks the line', function () {
    app(SettingsRepository::class)->set('routing.final', ['ur' => ['groq', 'soniox'], 'auto' => ['groq', 'soniox']] + app(SettingsRepository::class)->get('routing.final'));
    $transcript = atSoniox($this);
    $transcript->update(['provider' => 'groq']);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide([...array_fill(0, 60, ['ur', FINDS_URDU]), ['hi', FINDS_HINDI]])]));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and($kept->segments[60]['text'])->toBe(TranscriptStore::WRONG_SCRIPT_TEXT);
    Queue::assertNotPushed(TranscribeFinalJob::class);
});

it('leaves a call alone that has no Hindi letters', function () {
    $transcript = atSoniox($this);

    app(TranscriptStore::class)->complete($transcript, app(SonioxDriver::class)->normalize([sonioxSide(array_fill(0, 3, ['ur', FINDS_URDU]))]));

    $kept = Transcript::query()->findOrFail($transcript->id);
    expect($kept->status)->toBe(TranscriptStatus::Completed)
        ->and(array_column($kept->segments, 'uncertain'))->toBe([])
        ->and($kept->meta)->not->toHaveKeys(['wrong_script_segments', 'script_warning', 'forced_language']);
});
