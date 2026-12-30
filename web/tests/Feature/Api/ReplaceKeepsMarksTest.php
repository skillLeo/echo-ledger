<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\DoubleCheck;
use App\Services\Madad\Facts\Lines;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Support\UnsureMarkers;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
| "Find and replace" in a finished transcript: the words that a person put there are sure, every other word keeps its mark and its time,
| and "Restore original" makes no word surer than the engine was. Lines are written here as a file shows them, "[?five]" for a word that
| the engine was not sure of. All prices, days and pages are invented.
*/

const SWAPPED_LINE = 'The website is [?five] thousand riyals, and we do [?not] need the app before [?Friday.]';

beforeEach(function () {
    config(['madad.open' => true]);
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
});

/**
 * A line of an engine that scores its words: "[?…]" is one word (or one mark over more) that it was not sure of, and each begins half a
 * second after the one before it. [$more]: what else is known about the line.
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function swappedLine(string $said, array $more = [], ?float $sure = 0.95): array
{
    preg_match_all('/\[\?([^\]]+)\]|\S+/u', $said, $found, PREG_SET_ORDER);
    $words = array_map(static fn (array $word, int $i): array => ['text' => $word[1] ?? $word[0], 'start_ms' => $i * 500, 'end_ms' => $i * 500 + 400, 'confidence' => isset($word[1]) ? 0.2 : $sure], $found, array_keys($found));

    return ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 20_000, 'text' => implode(' ', array_column($words, 'text')), 'words' => $words, 'language' => 'en', ...$more];
}

/**
 * [$line] after a check of its recording: what a second engine heard there, and what a third one, when there was one.
 *
 * @param  array<string, mixed>  $line
 * @return array<string, mixed>
 */
function swappedChecked(array $line, string $second, ?string $third = null): array
{
    return $third === null ? ShortNoteCheck::compared($line, ['check' => ['text' => $second]], SttProviderKey::Groq)
        : ShortNoteCheck::mark([$line], [1 => $second], SttProviderKey::Groq, [1 => $third], SttProviderKey::Soniox)['segments'][0];
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $meta
 */
function swappedCall(array $lines, array $meta = []): Transcript
{
    $session = CaptureSession::factory()->create(['user_id' => test()->device->user_id, 'device_id' => test()->device->id]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => TranscriptEditor::plainText($lines), 'segments' => $lines, 'meta' => $meta]);
}

/**
 * "Replace all", as an app presses it.
 *
 * @param  array<string, bool>  $how
 */
function swapped(Transcript $transcript, string $find, string $replace, array $how = []): Transcript
{
    test()->postJson("/api/transcripts/{$transcript->id}/replace", ['find' => $find, 'replace' => $replace, ...$how])->assertOk();

    return $transcript->refresh();
}

/** "Restore original" in History. */
function swappedBack(Transcript $transcript): Transcript
{
    test()->postJson("/api/transcripts/{$transcript->id}/restore")->assertOk();

    return $transcript->refresh();
}

/** Line [$i] as a file shows it, after a look at what the apps read: its words are the whole line in its order, and none begins before the last. */
function swappedShown(Transcript $transcript, int $i = 0): string
{
    $line = $transcript->segments[$i];
    $starts = array_column($line['words'] ?? [], 'start_ms');
    $inOrder = $starts;
    sort($inOrder);
    expect(implode(' ', array_column($line['words'] ?? [], 'text')))->toBe($line['text'])
        ->and($starts)->toBe($inOrder)->and(count($starts))->toBe(count($line['words']));
    $file = test()->get("/api/transcripts/{$transcript->id}/export?format=txt&timestamps=0&speakers=0", ['Authorization' => 'Bearer '.test()->token])->assertOk()->getContent();

    // Above the lines it says what a mark is, when there is one.
    return array_values(array_filter(explode("\n", $file), static fn (string $row): bool => $row !== '' && ! str_starts_with($row, 'Note: ')))[$i];
}

/** Whether Madad must not be sure of the line. */
function swappedInDoubt(Transcript $transcript): bool
{
    [$line] = Lines::ofCall($transcript->segments);

    return ! $line->clear || $line->unsure !== [] || ($line->second !== null && DoubleCheck::isInDoubt(['text' => $line->text], $line->second));
}

describe('the words', function () {
    it('takes the mark from the replaced word alone, in the app, the file and the Library', function () {
        $transcript = swapped(swappedCall([
            swappedLine(SWAPPED_LINE), swappedLine('Then [?five] days.'), swappedLine('And [?not] one more.'),
            // Words that came in Hindi letters: the text that a Library row and a question read has the marks in it as well.
            swappedLine('ویب سائٹ [?پانچ] ہزار [?ریال] کی ہے', ['language' => 'ur', 'raw_text' => 'वेब साइट पांच हज़ार रियाल की है', 'uncertain' => true]),
        ]), 'five', 'six');

        expect(swappedShown($transcript))->toBe('The website is six thousand riyals, and we do [?not] need the app before [?Friday.]')
            ->and(swappedShown($transcript, 1))->toBe('Then six days.')
            ->and($transcript->segments[2])->toBe(swappedCall([swappedLine('And [?not] one more.')])->segments[0]);

        swapped($transcript, 'پانچ', 'چھ', ['whole_word' => true]);
        expect(swappedShown($transcript, 3))->toBe('ویب سائٹ چھ ہزار [?ریال] کی ہے')
            ->and($transcript->segments[3]['uncertain'])->toBeTrue()
            ->and(explode("\n", $transcript->text)[3])->toBe('Me: ویب سائٹ چھ ہزار [?ریال] کی ہے');

        swapped($transcript, 'ریال', 'روپے');
        expect(swappedShown($transcript, 3))->toBe('ویب سائٹ چھ ہزار روپے کی ہے')
            ->and($transcript->segments[3])->not->toHaveKey('uncertain')
            ->and(explode("\n", $transcript->text)[3])->toBe('Me: ویب سائٹ چھ ہزار روپے کی ہے');
    });

    it('keeps the marks of all other words', function (string $said, string $find, string $replace, string $shown, array $how = []) {
        $transcript = swappedCall([swappedLine($said)]);
        $before = $transcript->segments;

        expect(swappedShown(swapped($transcript, $find, $replace, $how)))->toBe($shown)
            // Undone through History, every word is as unsure as it was.
            ->and(swappedBack($transcript)->segments)->toBe($before)
            ->and(swappedShown($transcript))->toBe($said);
    })->with([
        'a longer one' => ['It is [?five] [?thousand] riyals', 'five', 'twenty five', 'It is twenty five [?thousand] riyals'],
        'a shorter one' => ['It is [?five] [?thousand] [?riyals]', 'five thousand', '6,000', 'It is 6,000 [?riyals]'],
        'as many words' => ['It is [?five] thousand [?riyals]', 'five thousand', 'six hundred', 'It is six hundred [?riyals]'],
        'nothing in its place' => ['We do [?not] really need [?it]', 'really', '', 'We do [?not] need [?it]'],
        'the first word' => ['[?Five] or [?six] pages', 'five', 'Nine', 'Nine or [?six] pages'],
        'the last word' => ['Not [?before] [?Friday.]', 'friday', 'Sunday', 'Not [?before] Sunday.'],
        'a word that stands there twice' => ['From [?Friday] to [?Friday] at [?nine]', 'Friday', 'Sunday', 'From Sunday to Sunday at [?nine]'],
        'only one of the two' => ['Not [?friday] but [?Friday]', 'Friday', 'Sunday', 'Not [?friday] but Sunday', ['match_case' => true]],
        'the same word where nobody changed it' => ['Is it [?five] or [?six] or [?five]', 'five', 'six', 'Is it six or [?six] or six'],
        'only its capital letter' => ['Not [?friday] but [?Friday]', 'friday', 'Friday', 'Not Friday but [?Friday]'],
        'two words that become one' => ['A [?web] [?site] in [?May]', 'web site', 'website', 'A website in [?May]'],
        'a part of a word' => ['It is [?twenty-five] or [?forty]', 'five', 'six', 'It is [?twenty-six] or [?forty]'],
        'a part of a sure word' => ['It is twenty-five or [?forty]', 'five', 'six', 'It is twenty-six or [?forty]'],
        'letters that join an unsure word' => ['It is a web [?site]', 'web s', 'webs', 'It is a [?website]'],
        'letters of a sure and of an unsure word' => ['It is a web [?site]', 'b s', 'bs', 'It is a [?website]'],
        'a word between the signs of a sentence' => ['The price [?(five,] [?maybe)] is [?good]', 'five', 'six', 'The price (six, [?maybe)] is [?good]'],
        'Urdu' => ['ویب سائٹ [?پانچ] ہزار ریال کی ہے، ایپ [?نہیں] چاہیے', 'پانچ', 'پچیس', 'ویب سائٹ پچیس ہزار ریال کی ہے، ایپ [?نہیں] چاہیے'],
        'Urdu, more words' => ['ویب سائٹ [?پانچ] [?ہزار] ریال کی ہے، ایپ [?نہیں] چاہیے', 'پانچ ہزار', 'چھ ہزار پانچ سو', 'ویب سائٹ چھ ہزار پانچ سو ریال کی ہے، ایپ [?نہیں] چاہیے'],
        'Arabic' => ['سعر الموقع [?خمسة] آلاف ريال، [?ولا] نريد التطبيق قبل [?الجمعة]', 'خمسة', 'ستة', 'سعر الموقع ستة آلاف ريال، [?ولا] نريد التطبيق قبل [?الجمعة]'],
        'Arabic, a part of a word' => ['السعر ألف [?وخمسة] ريال [?فقط]', 'خمسة', 'ستة', 'السعر ألف [?وستة] ريال [?فقط]'],
        // One mark from end to end, as a line gets it whose words nobody can tell apart (HindiLines).
        'inside a mark' => ['[?پانچ ہزار ریال نہیں]', 'ہزار', 'سو', '[?پانچ] سو [?ریال نہیں]'],
        'at the beginning of a mark' => ['[?پانچ ہزار ریال نہیں]', 'پانچ', 'چھ', 'چھ [?ہزار ریال نہیں]'],
        'at the end of a mark' => ['[?پانچ ہزار ریال نہیں]', 'نہیں', 'صرف', '[?پانچ ہزار ریال] صرف'],
        'from a mark into the next word' => ['It is [?five thousand] riyals [?only]', 'thousand riyals', 'hundred dollars', 'It is [?five] hundred dollars [?only]'],
        'twice inside a mark' => ['[?five or five or six] [?riyals]', 'five', 'nine', 'nine [?or] nine [?or six] [?riyals]'],
        'nothing in the middle of a mark' => ['[?five or six riyals]', 'or six ', '', '[?five riyals]'],
    ]);

    it('gives a new word the time of the one it stands for, and leaves all that is known about the others', function () {
        $line = swappedLine('It is [?five] thousand riyals [?only]');
        $line['words'][5] += ['alt' => 'alone', 'alt_by' => 'groq', 'probably' => 'alone', 'tie_by' => 'soniox'];
        [$it, $is, , , $riyals, $only] = $line['words'];
        $typed = static fn (string $text, int $from, int $to): array => ['text' => $text, 'start_ms' => $from, 'end_ms' => $to, 'confidence' => null, 'typed' => true];

        // One for each of the two.
        expect(swapped(swappedCall([$line]), 'five thousand', 'six hundred')->segments[0]['words'])
            ->toBe([$it, $is, $typed('six', 1000, 1400), $typed('hundred', 1500, 1900), $riyals, $only])
            // All of them for both.
            ->and(swapped(swappedCall([$line]), 'five thousand', 'six thousand five hundred')->segments[0]['words'])
            ->toBe([$it, $is, $typed('six', 1000, 1900), $typed('thousand', 1000, 1900), $typed('five', 1000, 1900), $typed('hundred', 1000, 1900), $riyals, $only])
            ->and(swapped(swappedCall([$line]), 'five thousand', '6,000')->segments[0]['words'])
            ->toBe([$it, $is, $typed('6,000', 1000, 1900), $riyals, $only])
            ->and(swapped(swappedCall([$line]), 'five thousand ', '')->segments[0]['words'])->toBe([$it, $is, $riyals, $only]);

        // What a second engine heard for all of a word says nothing about a part of it. That part is as unsure as the word was.
        $line = swappedLine('It is [?twenty-five] riyals');
        $line['words'][2] += ['alt' => 'thirty-five', 'alt_by' => 'groq'];
        expect(swapped(swappedCall([$line]), '-five', '')->segments[0]['words'][2])->toBe(['text' => 'twenty', 'start_ms' => 1000, 'end_ms' => 1400, 'confidence' => 0.2]);
    });

    it('gives a line whose engine left words out all of its words, and only the marks that were there', function () {
        $line = swappedLine('We need [?five] pages, not [?six].');
        // As Whisper writes them, without the signs of the sentence, and with two words that it gave no time.
        $line['words'] = array_values(array_filter(array_map(static fn (array $word): array => [...$word, 'text' => trim($word['text'], ',.')], $line['words']), static fn (array $word): bool => ! in_array($word['text'], ['need', 'not'], true)));
        $line['text'] = 'We need five pages, not six.';
        $transcript = swapped(swappedCall([$line]), 'We', 'They');
        $new = $transcript->segments[0];

        expect(UnsureMarkers::mark($new, 0.5))->toBe('They need [?five] pages, not [?six].')
            ->and(array_column($new['words'], 'text'))->toBe(['They', 'need', 'five', 'pages', 'not', 'six'])
            ->and(array_column($new['words'], 'start_ms'))->toBe([0, 400, 1000, 1500, 1900, 2500]);
    });

    it('is a line without marks when a person wrote all of it', function () {
        $line = swappedLine('[?Five] [?thousand.]', ['uncertain' => true, 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => 'Nine thousand.'], DoubleCheck::NOT_HEARD => true]);

        expect(swapped(swappedCall([$line], ['short_check' => ['words' => 2]]), 'five thousand', 'Six thousand')->segments[0])
            ->toBe(['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 20_000, 'text' => 'Six thousand.', 'language' => 'en']);
    });

    it('leaves a line alone in which nothing was replaced', function () {
        $transcript = swappedCall([swappedLine(SWAPPED_LINE)]);
        $before = $transcript->segments;

        expect(swapped($transcript, 'friday', 'Friday')->segments)->toBe($before)->and($transcript->edited_at)->toBeNull();
    });
});

describe('the line', function () {
    it('stays in dispute as long as the second engine heard something else in what stays', function (string $said, string $second, array $changes, string $shown, bool $isDisputed) {
        $transcript = swappedCall([swappedChecked(swappedLine($said), $second)], ['short_check' => ['words' => 9]]);
        $before = $transcript->segments;
        expect(swappedShown($transcript))->toBe($said)->and($before[0]['uncertain'])->toBeTrue();
        foreach ($changes as $find => $replace) {
            swapped($transcript, $find, $replace);
        }
        $line = $transcript->segments[0];

        expect(swappedShown($transcript))->toBe($shown)
            ->and($line['check'] ?? null)->toBe($isDisputed ? $before[0]['check'] : null)
            ->and($line['uncertain'] ?? false)->toBe($isDisputed || str_contains($shown, '[?'))
            ->and(swappedInDoubt($transcript))->toBe($isDisputed || str_contains($shown, '[?'))
            ->and(swappedBack($transcript)->segments)->toBe($before);
    })->with([
        'the price was the only difference' => ['The website is [?five] thousand riyals.', 'The website is nine thousand riyals.', ['five' => 'six'], 'The website is six thousand riyals.', false],
        'another price as well' => ['The website is [?five] thousand and the app is [?two] thousand.', 'The website is nine thousand and the app is ten thousand.', ['five' => 'six'], 'The website is six thousand and the app is [?two] thousand.', true],
        'both prices, one after the other' => ['The website is [?five] thousand and the app is [?two] thousand.', 'The website is nine thousand and the app is ten thousand.', ['five' => 'six', 'two' => 'three'], 'The website is six thousand and the app is three thousand.', false],
        'a day as well' => ['It is [?five] thousand, and before [?Friday.]', 'It is nine thousand, and before Sunday.', ['five' => 'six'], 'It is six thousand, and before [?Friday.]', true],
        // The first engine wrote no word there, so none can have a mark: the second engine's line says it.
        'a lost "not"' => ['The website is [?five] thousand and we do need the app.', 'The website is nine thousand and we do not need the app.', ['five' => 'six'], 'The website is six thousand and we do need the app.', true],
        'a lost "not", and then it says it' => ['The website is [?five] thousand and we do need the app.', 'The website is nine thousand and we do not need the app.', ['five' => 'six', 'do need' => 'do not need'], 'The website is six thousand and we do not need the app.', false],
        'a lost "not", and then it says something else' => ['The website is [?five] thousand and we do need the app.', 'The website is nine thousand and we do not need the app.', ['five' => 'six', 'do need' => 'really need'], 'The website is six thousand and we really need the app.', true],
        'a lost "not" beside the replaced word' => ['The website is five thousand and we do [?like] it.', 'The website is five thousand and we do not need it.', ['like' => 'need'], 'The website is five thousand and we do need it.', true],
        'a word that both heard' => ['The website is [?five] thousand riyals.', 'The website is nine thousand riyals.', ['website' => 'web site'], 'The web site is [?five] thousand riyals.', true],
        'now it says what the second engine heard' => ['The website is [?five] thousand riyals.', 'The website is nine thousand riyals.', ['five' => 'nine'], 'The website is nine thousand riyals.', false],
        'and so does the lost "not"' => ['The website is five thousand and we [?would] need it.', 'The website is five thousand and we would not need it.', ['would need' => 'would not need'], 'The website is five thousand and we would not need it.', false],
        'a word that is no number, no day and no "not"' => ['The [?colour] of the website costs [?five] thousand riyals.', 'The collar of the website costs nine thousand riyals.', ['five' => 'six'], 'The [?colour] of the website costs six thousand riyals.', true],
        'the engine\'s own doubt beside it' => ['The website is [?five] thousand riyals, [?maybe.]', 'The website is nine thousand riyals, maybe.', ['five' => 'six'], 'The website is six thousand riyals, [?maybe.]', false],
    ]);

    it('leaves a word alone that a third engine has settled', function () {
        $line = swappedChecked(swappedLine('The website is five thousand riyals, before Friday.'), 'The website is nine thousand riyals, before Sunday.', 'The website is five thousand riyals, before Sunday.');
        $transcript = swappedCall([$line], ['short_check' => ['words' => 7]]);
        $before = $transcript->segments;
        expect(swappedShown($transcript))->toBe('The website is five thousand riyals, before [?Friday.]')->and($before[0]['words'][3])->toHaveKeys(['alt', 'tie_by']);

        expect(swappedShown(swapped($transcript, 'website', 'web site')))->toBe('The web site is five thousand riyals, before [?Friday.]')
            ->and($transcript->segments[0]['words'][4])->toBe($before[0]['words'][3])->and(array_last($transcript->segments[0]['words']))->toBe(array_last($before[0]['words']))
            ->and(swappedBack($transcript)->segments)->toBe($before);
    });

    it('stays unsure when an engine doubted all of it, until it says what a second engine heard', function () {
        // Whisper and Azure score no word: such a line has one mark, for all of it.
        $said = 'The website is five thousand riyals and we do not need the app.';
        $all = swapped(swappedCall([swappedLine($said, ['uncertain' => true], sure: null)]), 'five', 'six');
        expect($all->segments[0]['uncertain'])->toBeTrue()->and($all->segments[0]['text'])->toBe('The website is six thousand riyals and we do not need the app.');

        foreach ([swappedLine($said, ['uncertain' => true], sure: null), [...swappedLine($said, ['uncertain' => true]), 'words' => []]] as $line) {
            $line = swappedChecked($line, 'The website is nine thousand riyals and we do not need the app.');
            $six = swapped(swappedCall([$line], ['short_check' => ['words' => 9]]), 'five', 'six')->segments[0];
            $nine = swapped(swappedCall([$line], ['short_check' => ['words' => 9]]), 'five', 'nine')->segments[0];
            expect($line)->toHaveKeys(['check', 'uncertain'])
                ->and($six['uncertain'] ?? false)->toBeTrue()->and($six)->not->toHaveKey('check')
                ->and($nine)->not->toHaveKey('uncertain')->not->toHaveKey('check');
        }
    });

    it('stays unsure when it is more than the replaced word in Hindi letters', function (?float $sure, array $meta, bool $isUnsure) {
        $line = swappedLine('ویب سائٹ [?پانچ] ہزار ریال کی ہے', ['language' => 'ur', 'raw_text' => 'ویب سائٹ पांच ہزار ریال کی ہے', 'uncertain' => true], $sure);
        $new = swapped(swappedCall([$line], $meta), 'پانچ', 'چھ')->segments[0];

        expect($new['text'])->toBe('ویب سائٹ چھ ہزار ریال کی ہے')->and($new['uncertain'] ?? false)->toBe($isUnsure);
    })->with([
        'that word alone' => [0.95, [], false],
        'an engine that can doubt a whole line' => [null, [], true],
        'two engines that heard different things altogether' => [0.95, ['short_check' => ['words' => 7, 'unreliable' => true]], true],
        'one of the two sides' => [0.95, ['short_check' => ['words' => 7, 'unreliable' => [2]]], false],
    ]);

    it('stays unsure for a word of the engine that stands nowhere in its text', function () {
        $line = swappedLine('We need [?five] pages.');
        $line['text'] = 'We need pages.';
        $new = swapped(swappedCall([$line]), 'We', 'They')->segments[0];

        expect($new['uncertain'])->toBeTrue()->and(implode(' ', array_column($new['words'], 'text')))->toBe('They need pages.');
    });
});

describe('what only Madad reads', function () {
    it('keeps what the second engine heard while something else is meant by it', function (string $find, string $replace, bool $isInDoubt) {
        $second = ['provider' => 'groq', 'text' => 'The website is nine thousand riyals and we need the app before Sunday or as soon as you can send it to all of us here.'];
        $transcript = swappedCall([swappedLine('The website is five thousand riyals and we need the app before Friday or as soon as you can send it to all of us here.', [DoubleCheck::SECOND_READING => $second])], ['double_check' => ['checked' => 1]]);
        $before = $transcript->segments;
        expect(swappedInDoubt($transcript))->toBeTrue();
        foreach (array_combine(explode('|', $find), explode('|', $replace)) as $from => $to) {
            swapped($transcript, $from, $to);
        }

        expect(swappedInDoubt($transcript))->toBe($isInDoubt)
            ->and($transcript->segments[0][DoubleCheck::SECOND_READING] ?? null)->toBe($isInDoubt ? $second : null)
            ->and(swappedBack($transcript)->segments)->toBe($before);
    })->with([
        'the price alone' => ['five', 'six', true],
        'the day alone' => ['Friday', 'Monday', true],
        'both' => ['five|Friday', 'six|Monday', false],
        'neither' => ['website', 'web site', true],
    ]);

    it('stays in doubt while the second engine heard another word in what nobody replaced', function (string $said, string $heard, string $other, string $theirs) {
        // Only "tomorow" was unsure, so the line was heard again, and there the second engine wrote something else too.
        $second = ['provider' => 'soniox', 'text' => $heard];
        $transcript = swappedCall([swappedLine($said, [DoubleCheck::SECOND_READING => $second, DoubleCheck::NOT_HEARD => true])], ['double_check' => ['checked' => 1]]);
        $before = $transcript->segments;

        $new = swapped($transcript, 'tomorow', 'tomorrow')->segments[0];
        expect($new[DoubleCheck::SECOND_READING] ?? null)->toBe($second)->and($new[DoubleCheck::NOT_HEARD] ?? false)->toBeTrue()
            ->and(Lines::ofCall($transcript->segments)[0]->clear)->toBeFalse();

        // A person writes that word too: nothing is left to doubt.
        $new = swapped($transcript, $other, $theirs)->segments[0];
        expect($new)->not->toHaveKey(DoubleCheck::SECOND_READING)->not->toHaveKey(DoubleCheck::NOT_HEARD)
            ->and(Lines::ofCall($transcript->segments)[0]->clear)->toBeTrue()
            ->and(swappedBack($transcript)->segments)->toBe($before);
    })->with([
        'a name' => ['Ahmed will bring the signed papers to the office [?tomorow.]', 'Hamad will bring the signed papers to the office tomorrow.', 'Ahmed', 'Hamad'],
        'a name, and the person writes a third one' => ['Ahmed will bring the signed papers to the office [?tomorow.]', 'Hamad will bring the signed papers to the office tomorrow.', 'Ahmed', 'Omar'],
        'a small word' => ['You may bring the signed papers to the office [?tomorow.]', 'You must bring the signed papers to the office tomorrow.', 'may', 'must'],
        'a number' => ['Ahmed will bring five signed papers to the office [?tomorow.]', 'Ahmed will bring nine signed papers to the office tomorrow.', 'five', 'nine'],
    ]);

    it('is settled when the person wrote the only word that the second engine heard otherwise', function (string $heard) {
        $line = swappedLine('Ahmed will bring the signed papers to the office [?tomorow.]', [DoubleCheck::NOT_HEARD => true, DoubleCheck::SECOND_READING => ['provider' => 'soniox', 'text' => $heard]]);
        $new = swapped(swappedCall([$line], ['double_check' => ['checked' => 1]]), 'tomorow', 'tomorrow')->segments[0];

        expect($new)->not->toHaveKey(DoubleCheck::SECOND_READING)->not->toHaveKey(DoubleCheck::NOT_HEARD);
    })->with(['Ahmed will bring the signed papers to the office tomorrow.', 'ahmed will bring the signed papers to the office, today']);

    it('never loses a "not" or a name that the second engine heard beside a replaced word', function (string $said, string $heard, string $from, string $to, string $language, string $key) {
        $line = swappedLine($said, ['language' => $language, DoubleCheck::NOT_HEARD => true, $key => ['provider' => 'soniox', 'label' => 'Soniox', 'text' => $heard]]);
        $transcript = swappedCall([$line], ['double_check' => ['checked' => 1]]);
        $new = swapped($transcript, $from, $to)->segments[0];

        expect($new['text'])->toContain($to)->and($new[$key]['text'] ?? null)->toBe($heard)->and($new[DoubleCheck::NOT_HEARD] ?? false)->toBeTrue()
            ->and(Lines::ofCall($transcript->segments)[0]->clear)->toBeFalse();

        // What people see beside the line stays there while Madad is shut too.
        config(['madad.open' => false]);
        expect(swapped(swappedCall([$line], ['double_check' => ['checked' => 1]]), $from, $to)->segments[0][$key]['text'] ?? null)->toBe($heard);
    })->with([
        'a "not" behind it' => ['They [?dit] pay for the car', 'They did not pay for the car', 'dit', 'did', 'en'],
        'a "not" behind another word of the person' => ['They [?dit] pay for the car', 'They did not pay for the car', 'dit', 'should', 'en'],
        'a "will not"' => ['We [?wil] send the papers to your office', 'We will not send the papers to your office', 'wil', 'will', 'en'],
        'an Arabic one' => ['نحن [?قدد] ندفع ثمن الأوراق غدا', 'نحن قد لا ندفع ثمن الأوراق غدا', 'قدد', 'قد', 'ar'],
        'a "never" beside one word that became two' => ['He [?paidit] today', 'He never paid today', 'paidit', 'paid it', 'en'],
        'a "did not" beside one word that became two' => ['They [?realydid] pay for it', 'They did not pay for it', 'realydid', 'really did', 'en'],
        'an Urdu "not" beside one word that became two' => ['وہ کل پیسے [?دےگا] ہمیں', 'وہ کل پیسے نہیں دے ہمیں', 'دےگا', 'دے گا', 'ur'],
        'an Urdu "not" in Latin letters' => ['Woh paise [?dega] kal', 'Woh paise nahi de kal', 'dega', 'de ga', 'en'],
        'an Urdu "not" in Latin letters, in the place of the word itself' => ['Tum [?abi] paise do kal', 'Tum nahi paise do kal', 'abi', 'abhi', 'en'],
        'an Urdu number in Latin letters' => ['Woh [?panc] kaghaz laaye ga', 'Woh paanch kaghaz laaye ga', 'panc', 'phir', 'en'],
        'an Arabic "not" in a line that is noted as English' => ['نحن [?الن] ندفع ثمن الأوراق', 'نحن لا ندفع ثمن الأوراق', 'الن', 'الآن', 'en'],
        'a number beside one word that became two' => ['We [?payit] tomorrow', 'We nine pay tomorrow', 'payit', 'pay it', 'en'],
        'a "not" in the place of the word itself' => ['They are [?definitly] coming to the office', 'They are not coming to the office', 'definitly', 'definitely', 'en'],
        'a number in the place of the word itself' => ['We need [?sum] papers for the office', 'We need nine papers for the office', 'sum', 'some', 'en'],
        'a name in a short line' => ['Ahmed [?wil] pay tomorrow', 'Hamad will pay tomorrow', 'wil', 'will', 'en'],
        'a number in a short line' => ['Pay five [?dolars] tomorrow', 'Pay nine dollars tomorrow', 'dolars', 'dollars', 'en'],
        'an Urdu name' => ['احمد کل دفتر میں [?آے] گا', 'حامد کل دفتر میں آئے گا', 'آے', 'آئے', 'ur'],
    ])->with(['check', DoubleCheck::SECOND_READING]);

    it('is settled when a person wrote every word that was in dispute', function (string $said, string $heard, string $from, string $to, string $key) {
        $line = swappedLine($said, [DoubleCheck::NOT_HEARD => true, $key => ['provider' => 'soniox', 'label' => 'Soniox', 'text' => $heard]]);

        expect(swapped(swappedCall([$line], ['double_check' => ['checked' => 1]]), $from, $to)->segments[0])
            ->not->toHaveKey($key)->not->toHaveKey(DoubleCheck::NOT_HEARD)->not->toHaveKey('uncertain');
    })->with([
        'one word that became more' => ['I [?wanna] pay for the signed papers', 'I want to pay for the signed papers', 'wanna', 'would like to'],
        'two words that became one' => ['Our [?web] [?sight] is ready for you', 'Our web site is ready for you', 'web sight', 'website'],
        'a "not" for a "not"' => ['They [?cant] pay for the signed papers', 'They didn’t pay for the signed papers', 'cant', 'cannot'],
    ])->with(['check', DoubleCheck::SECOND_READING]);

    it('keeps what the second engine heard while Madad is shut, for then nobody can say what is meant by it', function () {
        config(['madad.open' => false]);
        $second = ['provider' => 'groq', 'text' => 'The website is nine thousand riyals.'];
        $new = swapped(swappedCall([swappedLine('The website is five thousand riyals.', [DoubleCheck::SECOND_READING => $second])]), 'five', 'six')->segments[0];

        expect($new['text'])->toBe('The website is six thousand riyals.')->and($new[DoubleCheck::SECOND_READING])->toBe($second);
    });

    it('stays in doubt while a line that no second engine heard has something unsure', function () {
        // A long call: only what the engine was not sure of is heard again.
        $long = swappedCall([swappedLine('It is [?five] thousand and [?not] nine.', [DoubleCheck::NOT_HEARD => true])], ['double_check' => ['checked' => 0, 'of' => 1]]);
        $before = $long->segments;
        expect(swapped($long, 'five', 'six')->segments[0][DoubleCheck::NOT_HEARD] ?? false)->toBeTrue()
            ->and(swapped($long, 'not', 'only')->segments[0])->not->toHaveKey(DoubleCheck::NOT_HEARD)->and(swappedInDoubt($long))->toBeFalse()
            ->and(swappedBack($long)->segments)->toBe($before);

        // A short one: every line is.
        $short = swappedCall([swappedLine('It is [?five] thousand and not nine.', [DoubleCheck::NOT_HEARD => true])], ['short_check' => ['words' => 6]]);
        expect(swapped($short, 'five', 'six')->segments[0][DoubleCheck::NOT_HEARD] ?? false)->toBeTrue()->and(swappedInDoubt($short))->toBeTrue();
    });
});

describe('there and back again', function () {
    it('makes no word surer in the original than the engine was', function (array $line, array $changes) {
        $transcript = swappedCall([$line], ['short_check' => ['words' => 9, 'at' => now()->subMinute()->toAtomString()]]);
        $before = $transcript->segments[0];
        foreach ($changes as [$find, $replace]) {
            swapped($transcript, $find, $replace);
        }
        $after = swappedBack($transcript)->segments[0];

        // In which order a line knows it says nothing.
        ksort($before);
        ksort($after);
        expect($after)->toBe($before);
    })->with(function () {
        $said = 'The website is five thousand riyals.';
        $nine = 'The website is nine thousand riyals.';
        $doubted = ['uncertain' => true, DoubleCheck::NOT_HEARD => true];
        $lines = [
            'an engine that scores its words' => fn (): array => swappedChecked(swappedLine($said, [DoubleCheck::NOT_HEARD => true]), $nine),
            'one that does not' => fn (): array => swappedChecked(swappedLine($said, $doubted, sure: null), $nine),
            'one that gives none' => fn (): array => swappedChecked([...swappedLine($said, $doubted), 'words' => []], $nine),
            'a word that a third engine settled' => fn (): array => swappedChecked(swappedLine($said), $nine, $said),
            'one that a third engine heard otherwise too' => fn (): array => swappedChecked(swappedLine($said), $nine, $nine),
            'what only Madad reads' => fn (): array => swappedLine($said, [DoubleCheck::SECOND_READING => ['provider' => 'groq', 'text' => $nine]], sure: null),
            'one mark from end to end' => fn (): array => swappedLine("[?{$said}]", ['uncertain' => true, 'raw_text' => 'हिंदी']),
        ];
        $ways = ['the same words again' => [['five', 'six'], ['six', 'five']], 'and once more' => [['five', 'six'], ['six', 'five'], ['five', 'eight']], 'others' => [['five', 'six'], ['website', 'web site']]];
        foreach ($lines as $which => $line) {
            foreach ($ways as $way => $changes) {
                yield "{$which}: {$way}" => [$line, $changes];
            }
        }
    });

    it('knows in the original what a check has heard since', function () {
        $second = ['provider' => 'groq', 'text' => 'It is nine thousand.'];
        $transcript = swappedCall([swappedLine('It is [?five] thousand.', [DoubleCheck::NOT_HEARD => true]), swappedLine('It is five thousand.', [DoubleCheck::SECOND_READING => $second]), swappedLine('And [?six] pages.')]);
        $six = $transcript->segments[2];
        [$one, $two, $seven] = swapped($transcript, 'six', 'seven')->segments;
        // One line is heard now, and what was heard for the other is a dispute that everybody sees.
        unset($one[DoubleCheck::NOT_HEARD], $two[DoubleCheck::SECOND_READING]);
        $two['check'] = [...$second, 'label' => 'Groq'];
        $transcript->update(['segments' => [$one, $two, $seven]]);

        expect(swappedBack($transcript)->segments)->toBe([$one, $two, $six]);
    });

    it('is as unsure as the engine and the check together, when the check came after it', function () {
        $transcript = swappedCall([swappedLine('The website is [?five] thousand riyals, before Friday.')]);
        swapped(swapped($transcript, 'five', 'six'), 'six', 'five');
        // The second engine now hears the words as they were, and disputes the day.
        [$line] = ShortNoteCheck::mark($transcript->segments, [1 => 'The website is five thousand riyals, before Sunday.'], SttProviderKey::Groq)['segments'];
        $transcript->update(['segments' => [$line], 'meta' => ['short_check' => ['words' => 7, 'at' => now()->addMinute()->toAtomString()]]]);

        expect(swappedShown($transcript))->toBe('The website is five thousand riyals, before [?Friday.]')
            ->and(swappedShown(swappedBack($transcript)))->toBe('The website is [?five] thousand riyals, before [?Friday.]')
            ->and($transcript->segments[0]['check']['text'])->toBe('The website is five thousand riyals, before Sunday.');
    });
});

describe('a suggested fix that is accepted', function () {
    it('takes the mark from the words it changes, and every other word keeps its own', function (string $said, string $from, string $to, string $shown) {
        $transcript = swappedCall([swappedLine('Hello.'), swappedLine($said)], ['suggestions' => [['line' => 1, 'from' => $from, 'to' => $to, 'reason' => 'name', 'status' => 'open']]]);
        $before = $transcript->segments;

        $this->postJson("/api/transcripts/{$transcript->id}/suggestions/0", ['accept' => true])->assertOk();

        expect(swappedShown($transcript->refresh(), 1))->toBe($shown)
            ->and($transcript->segments[0])->toBe($before[0])
            ->and($transcript->revisions()->latest('id')->value('source'))->toBe('edit')
            ->and(swappedBack($transcript)->segments)->toBe($before);
    })->with([
        'one word' => [SWAPPED_LINE, 'riyals', 'dollars', 'The website is [?five] thousand dollars, and we do [?not] need the app before [?Friday.]'],
        'one that was not sure' => [SWAPPED_LINE, 'five', 'six', 'The website is six thousand riyals, and we do [?not] need the app before [?Friday.]'],
        'only the first of two' => ['Is it [?five] or [?five] or [?FIVE]', 'five', 'six', 'Is it six or [?five] or [?FIVE]'],
        'with its own capital letters' => ['Not [?friday] but [?Friday] at [?nine]', 'Friday', 'Sunday', 'Not [?friday] but Sunday at [?nine]'],
        'with signs in it' => ['It is [?five] (net.) or [?six] (net.)', '(net.)', '(gross)', 'It is [?five] (gross) or [?six] (net.)'],
        'in Urdu' => ['ویب سائٹ [?پانچ] ہزار ریال کی ہے، ایپ [?نہیں] چاہیے', 'ریال', 'روپے', 'ویب سائٹ [?پانچ] ہزار روپے کی ہے، ایپ [?نہیں] چاہیے'],
    ]);

    it('changes nothing when its words are no longer there', function () {
        $transcript = swappedCall([swappedLine(SWAPPED_LINE)], ['suggestions' => [['line' => 0, 'from' => 'seven', 'to' => 'six', 'reason' => '', 'status' => 'open'], ['line' => 4, 'from' => 'five', 'to' => 'six', 'reason' => '', 'status' => 'open']]]);

        foreach ([0, 1] as $id) {
            $this->postJson("/api/transcripts/{$transcript->id}/suggestions/{$id}", ['accept' => true])->assertOk();
        }

        expect(swappedShown($transcript->refresh()))->toBe(SWAPPED_LINE)->and($transcript->edited_at)->toBeNull();
    });
});

/**
 * A new transcript after the rules of the vocabulary.
 *
 * @param  array<string, string>  $rules
 */
function swappedByRules(array $line, array $rules): Transcript
{
    app(SettingsRepository::class)->set('vocabulary.replacements', array_map(static fn (string $from, string $to): array => ['from' => $from, 'to' => $to], array_keys($rules), $rules));
    $transcript = swappedCall([$line, swappedLine('And [?not] one more.')]);
    app(TranscriptStore::class)->applyVocabulary($transcript);

    return $transcript->refresh();
}

describe('a rule of the vocabulary', function () {
    it('takes the mark from the words it changes, and every other word keeps its own', function (string $said, array $rules, string $shown) {
        $transcript = swappedByRules(swappedLine($said), $rules);

        expect(swappedShown($transcript))->toBe($shown)
            ->and(swappedShown($transcript, 1))->toBe('And [?not] one more.')
            ->and(swappedShown(swappedBack($transcript)))->toBe($said);
    })->with([
        'one word' => [SWAPPED_LINE, ['website' => 'web page'], 'The web page is [?five] thousand riyals, and we do [?not] need the app before [?Friday.]'],
        'one that was not sure' => ['Ask [?Farrah] for the [?five] pages', ['farrah' => 'Farah'], 'Ask Farah for the [?five] pages'],
        'two rules' => ['Ask [?Farrah] at [?eco] [?ledger] for [?five] pages', ['farrah' => 'Farah', 'eco ledger' => 'EchoLedger'], 'Ask Farah at EchoLedger for [?five] pages'],
        'a rule for what another one wrote' => ['Ask [?acme] for [?five] pages', ['acme' => 'Acme Limited', 'limited' => 'Ltd'], 'Ask Acme Ltd for [?five] pages'],
        'nothing in its place' => ['We do [?not] ehm need [?it]', ['ehm' => ''], 'We do [?not] need [?it]'],
    ]);

    it('leaves what a second engine heard with the line, and the line as it was where nothing would be left of it', function () {
        $line = swappedChecked(swappedLine('The website is five thousand riyals'), 'The website is nine thousand riyals');
        $kept = swappedByRules($line, ['website' => 'web page'])->segments[0];
        expect($kept['check'])->toBe($line['check'])->and($kept['uncertain'] ?? null)->toBe($line['uncertain'] ?? null);

        $line = swappedLine('[?ehm] ehm');
        expect(swappedByRules($line, ['ehm' => ''])->segments[0])->toBe($line);
    });

    it('settles nothing that a second engine heard, for nobody looked at the line', function (string $key) {
        $second = ['provider' => 'soniox', 'label' => 'Soniox', 'text' => 'Omar will pay tomorrow'];
        $transcript = swappedByRules(swappedLine('Hamed will pay [?tomorow]', [DoubleCheck::NOT_HEARD => true, $key => $second]), ['Hamed' => 'Ahmed']);
        $transcript->update(['meta' => ['double_check' => ['checked' => 1]]]);
        expect($transcript->segments[0]['text'])->toBe('Ahmed will pay tomorow')->and($transcript->segments[0][$key] ?? null)->toBe($second);

        // A person repairs another word alone: the name is still the rule's.
        $new = swapped($transcript, 'tomorow', 'tomorrow')->segments[0];
        expect($new[$key] ?? null)->toBe($second)->and($new[DoubleCheck::NOT_HEARD] ?? false)->toBeTrue()
            ->and(Lines::ofCall($transcript->segments)[0]->clear)->toBeFalse();

        // Once they write the name themselves it is theirs.
        expect(swapped($transcript, 'Ahmed will', 'Ahmed, will')->segments[0])->not->toHaveKey($key);
    })->with(['check', DoubleCheck::SECOND_READING]);

    it('settles nothing either when a person wrote every other word', function (string $said, array $rules, string $heard, string $from, string $to, string $key) {
        $second = ['provider' => 'soniox', 'label' => 'Soniox', 'text' => $heard];
        $transcript = swappedByRules(swappedLine($said, [DoubleCheck::NOT_HEARD => true, $key => $second]), $rules);
        $transcript->update(['meta' => ['double_check' => ['checked' => 1]]]);

        expect(swapped($transcript, $from, $to)->segments[0][$key] ?? null)->toBe($second)
            ->and(Lines::ofCall($transcript->segments)[0]->clear)->toBeFalse();
    })->with([
        'a number' => ['[?Pey] fife', ['fife' => 'five'], 'Pay nine', 'Pey', 'Pay'],
        'a name' => ['Hamed [?tomorow]', ['Hamed' => 'Ahmed'], 'Omar tomorrow', 'tomorow', 'tomorrow'],
    ])->with(['check', DoubleCheck::SECOND_READING]);

    it('is settled when a person writes the word of the rule anew', function (string $key) {
        $line = swappedLine('Hamed will pay tomorrow', [$key => ['provider' => 'soniox', 'label' => 'Soniox', 'text' => 'Omar will pay tomorrow']]);
        $transcript = swappedByRules($line, ['Hamed' => 'Ahmed']);
        expect($transcript->segments[0]['words'][0])->toMatchArray(['text' => 'Ahmed', 'typed' => true, 'rule' => true])
            ->and(swapped($transcript, 'Ahmed', 'Hamad')->segments[0])->not->toHaveKey($key)
            ->and($transcript->segments[0]['words'][0])->toBe(['text' => 'Hamad', 'start_ms' => 0, 'end_ms' => 400, 'confidence' => null, 'typed' => true]);
    })->with(['check', DoubleCheck::SECOND_READING]);

    it('marks its own word in a line that came in Hindi letters, and leaves each other word its time', function () {
        $line = swappedLine('ویب سائٹ [?پانچ] ہزار ریال کی ہے', ['language' => 'ur', 'raw_text' => 'वेब साइट पांच हज़ार रियाल की है', 'uncertain' => true]);
        $transcript = swappedByRules($line, ['ریال' => 'SAR']);

        expect(swappedShown($transcript))->toBe('ویب سائٹ [?پانچ] ہزار [?SAR] کی ہے')
            ->and(array_column($transcript->segments[0]['words'], 'start_ms'))->toBe(array_column($line['words'], 'start_ms'))
            ->and($transcript->segments[0]['uncertain'])->toBeTrue();
    });
});
