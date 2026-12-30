<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Support\V2RecordingRow;
use App\Jobs\MakeTranscriptViewsJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\SettingsRepository;
use App\Services\Titles\AutoTitles;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Services\Views\SureWords;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\HindiLines;
use App\Stt\LanguageChoice;
use App\Stt\TranscriptNormalizer;
use App\Stt\UrduExpected;
use App\Support\UnsureMarkers;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * An engine that takes Urdu for Hindi writes Urdu speech in Hindi letters. No customer ever reads one of them: every finished
 * transcript goes through one door (App\Services\TranscriptStore), which writes them in Urdu letters and marks the line and
 * each such word as unsure. What the engine wrote stays in `raw_text`, for us. The lines have the shapes of what engines
 * answered to public test sentences.
 */

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox-test-key-123456');
    $this->configureAssemblyAi();
    app(SettingsRepository::class)->set('routing.final', array_fill_keys(['en', 'ur', 'ar', 'other', 'auto'], ['soniox', 'assemblyai']));
});

/** [what the engine wrote, the line as it is stored, the line with its marks]. From half of its letters on, the line is one mark. */
const HINDI_LINES = [
    'every letter' => ['रात का काम हो तो सत्तर फ़ीसद ज़्यादा लगेगा।', 'رات کا کام ہو تو ستر فیصد زیادا لگیگا۔', '[?رات کا کام ہو تو ستر فیصد زیادا لگیگا۔]'],
    'half of them, English between' => ['parking सत्तर हज़ार दिरहम per year है, visitors की अलग है।', 'parking ستر ہزار درہم per year ہے, visitors کی الگ ہے۔', '[?parking ستر ہزار درہم per year ہے, visitors کی الگ ہے۔]'],
    'Hindi digits alone' => ['१२३', '123', '[?123]'],
    'the first word' => ['ठीक تو یہ ٹھیک ہے، میں آپ کو قیمت بتا دیتا ہوں', 'ٹھیک تو یہ ٹھیک ہے، میں آپ کو قیمت بتا دیتا ہوں', '[?ٹھیک] تو یہ ٹھیک ہے، میں آپ کو قیمت بتا دیتا ہوں'],
    'a number in the middle' => ['آپ کا کرایہ सत्तर हज़ार ریال ہے، کل تک دے دیں', 'آپ کا کرایہ ستر ہزار ریال ہے، کل تک دے دیں', 'آپ کا کرایہ [?ستر] [?ہزار] ریال ہے، کل تک دے دیں'],
    'digits in the middle' => ['یہ قیمت १५,००० ریال ہے اور کل تک ہے', 'یہ قیمت 15,000 ریال ہے اور کل تک ہے', 'یہ قیمت [?15,000] ریال ہے اور کل تک ہے'],
    'a "not" in the middle' => ['یہ کل ہو گا۔ नहीं، پرسوں ہو گا اور وہ بھی شام کو', 'یہ کل ہو گا۔ نہیں، پرسوں ہو گا اور وہ بھی شام کو', 'یہ کل ہو گا۔ [?نہیں،] پرسوں ہو گا اور وہ بھی شام کو'],
    'signs inside an Urdu word' => ['جی ٹھीک ہے، آپ کل آ جائیں', 'جی ٹھیک ہے، آپ کل آ جائیں', 'جی [?ٹھیک] ہے، آپ کل آ جائیں'],
    'a few words in an English line' => ['Opening January में है', 'Opening January میں ہے', 'Opening January [?میں] [?ہے]'],
    'only the full stop' => ['یہ کل نہیں ہو گا।', 'یہ کل نہیں ہو گا۔', 'یہ کل نہیں ہو گا۔'],
    // Words that Hindi letters spell like another one: told by those beside them, and marked whichever they are.
    'the English "no"' => ['جی नो, میں کل نہیں آ سکتا اور پرسوں بھی نہیں', 'جی no, میں کل نہیں آ سکتا اور پرسوں بھی نہیں', 'جی [?no,] میں کل نہیں آ سکتا اور پرسوں بھی نہیں'],
    'the letters of nine, before an hour' => ['کل صبح नो बजे ملتے ہیں، پھر بات کرتے ہیں', 'کل صبح نو بجے ملتے ہیں، پھر بات کرتے ہیں', 'کل صبح [?نو] [?بجے] ملتے ہیں، پھر بات کرتے ہیں'],
    'the letters of nine, before a word that was not in Hindi letters' => ['اس کام کے नो ہزار ریال لگیں گے', 'اس کام کے نو ہزار ریال لگیں گے', 'اس کام کے [?نو] ہزار ریال لگیں گے'],
    'the letters of nine, where nobody can know' => ['وہ رات کے नो تک گھر پر ہے', 'وہ رات کے نو تک گھر پر ہے', 'وہ رات کے [?نو] تک گھر پر ہے'],
    'the English "so"' => ['ٹھیک ہے، थैंक यू सो मच، کل پھر بات کرتے ہیں آپ سے', 'ٹھیک ہے، تھینک یو so مچ، کل پھر بات کرتے ہیں آپ سے', 'ٹھیک ہے، [?تھینک] [?یو] [?so] [?مچ،] کل پھر بات کرتے ہیں آپ سے'],
    'a hundred, spelled like it' => ['اس کی قیمت पाँच सो ریال ہے اور کل تک ہے', 'اس کی قیمت پانچ سو ریال ہے اور کل تک ہے', 'اس کی قیمت [?پانچ] [?سو] ریال ہے اور کل تک ہے'],
    'rupees, written short' => ['اس کی قیمت 500 रु. ہے، اس سے کم نہیں ہو گی', 'اس کی قیمت 500 روپے. ہے، اس سے کم نہیں ہو گی', 'اس کی قیمت 500 [?روپے.] ہے، اس سے کم نہیں ہو گی'],
    'an hour with the colon of Hindi' => ['گاڑی 6ः30 پر آئے گی، اس سے پہلے نہیں', 'گاڑی 6:30 پر آئے گی، اس سے پہلے نہیں', 'گاڑی [?6:30] پر آئے گی، اس سے پہلے نہیں'],
    '77 and 99' => ['نمبر सतहत्तर اور निन्यानबे ہیں، لکھ لیں جلدی سے آپ بھی', 'نمبر ستتر اور ننانوے ہیں، لکھ لیں جلدی سے آپ بھی', 'نمبر [?ستتر] اور [?ننانوے] ہیں، لکھ لیں جلدی سے آپ بھی'],
];

/** A line as an engine answers it, each word 300 ms after the one before; [$words] false: an engine that times no word. */
function hindiHeard(string $text, bool $words = true, int $startMs = 0, int $channel = 1, float $confidence = 0.95): Segment
{
    $said = array_map(static fn (string $word, int $at): Word => new Word($word, $startMs + 300 * $at, $startMs + 300 * $at + 250, $confidence), $list = explode(' ', $text), array_keys($list));

    return new Segment($channel, $channel === 1 ? 'Me' : 'Client', $startMs, $startMs + 300 * count($said), $text, $words ? $said : []);
}

/** [$lines] stored as the finished transcript of a recording in Urdu, after the run that was forced to Urdu. */
function hindiStored(object $test, NormalizedTranscript|Segment ...$lines): Transcript
{
    $answer = $lines[0] instanceof NormalizedTranscript ? $lines[0]
        : new NormalizedTranscript(implode("\n", array_map(static fn (Segment $line): string => "{$line->speaker}: {$line->text}", $lines)), $lines, 'hi', []);
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'soniox', 'duration_ms' => 60_000], ['channels' => 1, 'duration_ms' => 60_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted, 'language' => 'ur',
        'meta' => ['forced_language' => 'ur', 'forced_reason' => 'devanagari']]);
    app(TranscriptStore::class)->complete($transcript, $answer);

    return Transcript::query()->findOrFail($transcript->id);
}

/** [$text] as the words of an engine's answer: [$word] makes each from what it says and its start and end in milliseconds. */
function hindiWords(string $text, int $startMs, Closure $word): array
{
    $said = explode(' ', $text);

    return array_map(static fn (string $one, int $at): array => $word($one, $startMs + 300 * $at, $startMs + 300 * $at + 250), $said, array_keys($said));
}

/** One side of a recording as Soniox answers it, its words in [$language]. */
function hindiAtSoniox(string $text, int $startMs, string $language = 'hi'): array
{
    return ['tokens' => hindiWords($text, $startMs, static fn (string $word, int $from, int $to): array => ['text' => " {$word}", 'start_ms' => $from, 'end_ms' => $to, 'confidence' => 0.95, 'language' => $language])];
}

/**
 * The views of [$kept] and what the model was asked for them. [$answers]: what it writes to each request, line => view => text;
 * the last one to every request after it.
 *
 * @return array{0: array<string, mixed>, 1: list<array<int, string>>}
 */
function hindiInViews(Transcript $kept, array ...$answers): array
{
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(TranscriptConverter::class, $model = new class($answers) implements TranscriptConverter
    {
        /** @var list<array<int, string>> */
        public array $asked = [];

        /** @param list<array<int, array<string, string>>> $answers */
        public function __construct(private readonly array $answers) {}

        public function convert(array $lines, string $language, array $views): array
        {
            $this->asked[] = $lines;
            $written = $this->answers[min(count($this->asked), count($this->answers)) - 1];

            return ['lines' => array_intersect_key($written, $lines), 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    });
    (new MakeTranscriptViewsJob($kept->id))->handle(app(TranscriptViews::class));

    return [$kept->refresh()->meta['views'], $model->asked];
}

/** Every Hindi sign in [$value], the two old blocks and the full stops too. */
function hindiSigns(mixed $value): array
{
    preg_match_all('/[\x{0900}-\x{097F}\x{1CD0}-\x{1CFF}\x{A8E0}-\x{A8FF}]+/u', is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE), $found);

    return $found[0];
}

describe('a finished transcript', function () {
    it('has no Hindi letter, and marks each word that had one', function (string $heard, string $shown, string $marked, bool $timed) {
        $kept = hindiStored($this, hindiHeard($heard, $timed), hindiHeard('جی بالکل', startMs: 30_000, channel: 2));

        expect($kept->status)->toBe(TranscriptStatus::Completed)
            ->and($kept->segments[0]['text'])->toBe($shown)
            ->and(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe($marked)
            ->and($kept->segments[0]['uncertain'])->toBeTrue()
            ->and($kept->segments[0]['raw_text'])->toBe($heard)
            ->and($kept->text)->toBe("Me: {$marked}\nClient: جی بالکل")
            ->and($kept->search_text)->not->toContain('[?')
            ->and(hindiSigns(array_map(static fn (array $line): array => array_diff_key($line, ['raw_text' => 1]), $kept->segments)))->toBe([])
            ->and($kept->segments[1])->toBe(hindiHeard('جی بالکل', startMs: 30_000, channel: 2)->toArray())
            ->and($kept->meta['script_warning'])->toBe('devanagari');
        // The phone draws a line from its words: they are the whole line, in its order and inside its time.
        $words = $kept->segments[0]['words'];
        expect(implode(' ', array_column($words, 'text')))->toBe($shown)
            ->and(min(array_column($words, 'start_ms')))->toBe(0)
            ->and(max(array_column($words, 'end_ms')))->toBeLessThanOrEqual($kept->segments[0]['end_ms']);
    })->with(HINDI_LINES)->with(['with the time of each word' => [true], 'without' => [false]]);

    it('keeps what the engine doubted, and how sure it was of its other words', function () {
        $line = hindiHeard('قیمت सत्तर ہزار ریال ہے اور کل تک ہے');
        $words = $line->words;
        $words[1] = new Word($words[1]->text, 300, 550, 0.05);
        $words[2] = new Word($words[2]->text, 600, 850, 0.3);
        $kept = hindiStored($this, new Segment(1, 'Me', 0, 2700, $line->text, $words));

        expect(array_column($kept->segments[0]['words'], 'confidence', 'text'))->toBe(['قیمت' => 0.95, 'ستر' => 0.05, 'ہزار' => 0.3, 'ریال' => 0.95, 'ہے' => 0.95, 'اور' => 0.95, 'کل' => 0.95, 'تک' => 0.95]);
    });

    it('keeps the mark of a number the engine doubted when its words do not stand in the line as it wrote them', function () {
        $kept = hindiStored($this, new Segment(1, 'Me', 0, 2000, 'یہ قیمت 15000 ریال ہے जी', [new Word('15000', 300, 550, 0.2), new Word('हाँ', 1500, 1750, 0.9)]));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('یہ قیمت [?15000] ریال ہے [?جی]');
    });

    it('keeps the time of each word, also of one that the words beside it explain', function () {
        $kept = hindiStored($this, hindiHeard('کل صبح नो बजे ملتے ہیں، نہیں تو नो प्रॉब्लम ہم پرسوں ملیں گے'));

        $words = $kept->segments[0]['words'];
        expect(array_column($words, 'text'))->toBe(['کل', 'صبح', 'نو', 'بجے', 'ملتے', 'ہیں،', 'نہیں', 'تو', 'no', 'پروبلم', 'ہم', 'پرسوں', 'ملیں', 'گے'])
            ->and(array_column($words, 'start_ms'))->toBe(array_map(static fn (int $at): int => 300 * $at, range(0, 13)))
            ->and(array_column($words, 'confidence'))->toBe([0.95, 0.95, 0.2, 0.2, 0.95, 0.95, 0.95, 0.95, 0.2, 0.2, 0.95, 0.95, 0.95, 0.95]);
    });

    it('spells the words of a line as its text, whatever stands beside what, and gives each its own time', function () {
        $pieces = ['नो', 'नो,', 'नो।', 'सो', 'सो,', 'रु', 'रु.', 'रू', 'ब', '-', 'पाँच', 'हज़ार,', 'बजे', 'या', 'और', 'से', 'यू', 'मच', 'आई', 'थिंक', 'प्रॉब्लम', '500', '6ः30', 'ہزار', 'نہیں،', 'کل', 'ok'];
        $chance = new Randomizer(new Mt19937(77));
        for ($round = 0; $round < 1500; $round++) {
            $said = array_map(static fn (): string => $pieces[$chance->getInt(0, count($pieces) - 1)], range(0, $chance->getInt(0, 9)));
            $line = HindiLines::inUrdu(hindiHeard(implode(' ', $said))->toArray(), false);

            expect(implode(' ', array_column($line['words'], 'text')))->toBe($line['text'])
                ->and(array_column($line['words'], 'start_ms'))->toBe(array_map(static fn (int $at): int => 300 * $at, array_keys($said)), implode(' ', $said));
        }
    });

    it('marks a word that the words of the engine, which leave out the commas, would read as another', function () {
        $words = array_map(static fn (string $word, int $at): Word => new Word($word, 300 * $at, 300 * $at + 250, 0.95), $list = ['قیمت', 'پانچ', 'ہزار', 'नो', 'دس', 'ہزار', 'ہے'], array_keys($list));
        $kept = hindiStored($this, new Segment(1, 'Me', 0, 2100, 'قیمت پانچ ہزار، नो، دس ہزار ہے', $words));

        // "پانچ ہزار نو", five thousand and nine, was never said.
        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('قیمت پانچ ہزار، [?no،] دس ہزار ہے')
            ->and(implode(' ', array_column($kept->segments[0]['words'], 'text')))->toBe($kept->segments[0]['text']);
    });

    it('moves no mark to the word beside it when an engine writes two words as one, on two lines', function () {
        $words = array_map(static fn (string $word, int $at): Word => new Word($word, 300 * $at, 300 * $at + 250, 0.95), $list = ['یہ', 'قیمت', "पाँच\nहज़ार", 'ریال', 'ہے'], array_keys($list));
        $kept = hindiStored($this, new Segment(1, 'Me', 0, 1500, 'یہ قیمت पाँच हज़ार ریال ہے', $words));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('یہ قیمت [?پانچ ہزار] ریال ہے')
            ->and(array_column($kept->segments[0]['words'], 'start_ms', 'text'))->toBe(['یہ' => 0, 'قیمت' => 300, 'پانچ ہزار' => 600, 'ریال' => 900, 'ہے' => 1200]);
    });

    it('writes the words of a line in Urdu letters too when only they have Hindi ones', function () {
        $kept = hindiStored($this, new Segment(1, 'Me', 0, 900, 'جی ٹھیک ہے', [new Word('جی', 0, 250, 0.9), new Word('ठीक', 300, 550, 0.9), new Word('ہے', 600, 850, 0.9)]));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('جی [?ٹھیک] ہے')
            ->and(hindiSigns($kept->segments))->toBe([]);
    });

    it('says that nothing could be read when only a full stop is left of a line', function () {
        $kept = hindiStored($this, hindiHeard('।'), hindiHeard('جی بالکل', startMs: 30_000));

        expect($kept->segments[0]['text'])->toBe(TranscriptStore::WRONG_SCRIPT_TEXT)
            ->and($kept->segments[0]['words'])->toBe([])
            ->and(hindiSigns($kept->text))->toBe([]);
    });

    it('never puts a mark into a mark', function () {
        $kept = hindiStored($this, hindiHeard('यह कीमत [unclear] हज़ार है | कल'));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('[?یہ کیمت] [unclear] [?ہزار ہے] | [?کل]');
    });

    it('leaves no word outside that a sign of a mark is glued to', function () {
        $kept = hindiStored($this, hindiHeard('कीमत पाँच हज़ार| [unclear: दो लाख]، नहीं'));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('[?کیمت پانچ ہزار]| [unclear: دو لاکھ]، [?نہیں]');
    });

    it('gives no price that counts out of such a line, however sure the engine was', function (string $heard, array $prices, array $dropped) {
        $kept = hindiStored($this, hindiHeard($heard), hindiHeard('جی بالکل', startMs: 30_000, channel: 2));
        $passed = Gates::run('call', Lines::ofCall($kept->segments), [new Claim('L1', 'سات ہزار ریال', 'price', 'said')]);

        expect(array_map(static fn (Found $fact): string => $fact->quote->text(), $passed->facts))->toBe($prices)
            ->and($passed->dropped)->toBe($dropped);
    })->with([
        'in Hindi letters' => ['इस काम के सात हज़ार रियाल लगेंगे', [], ['unclear' => 1]],
        'one word of it' => ['اس کام کے सात ہزار ریال لگیں گے', [], ['unclear' => 1]],
        'the same in Urdu letters' => ['اس کام کے سات ہزار ریال لگیں گے', ['اس کام کے سات ہزار ریال لگیں گے'], []],
    ]);

    it('leaves a transcript without Hindi letters byte for byte as it was', function () {
        $lines = [hindiHeard('یہ قیمت 15,000 ریال ہے', confidence: 0.4), hindiHeard('That is 5% of it.', startMs: 9000, channel: 2)];

        expect(hindiStored($this, ...$lines)->segments)->toBe(array_map(static fn (Segment $line): array => $line->toArray(), $lines));
    });
});

/** The two sides of a call, as every engine below answers them: one line all in Hindi letters, one with two words in them. */
const HINDI_ME = 'यह मीटिंग १५ तारीख को नहीं है';
const HINDI_CLIENT = 'یہ قیمت पाँच हज़ार ریال ہے';

describe('every way into a transcript', function () {
    it('has no Hindi letter from any engine', function (NormalizedTranscript $answer) {
        expect(hindiSigns($answer->text))->not->toBe([]);

        $kept = hindiStored($this, $answer);

        expect(array_map(static fn (array $line): string => UnsureMarkers::mark($line, 0.5), $kept->segments))
            ->toBe(['[?یہ میٹنگ 15 تاریخ کو نہیں ہے]', 'یہ قیمت [?پانچ] [?ہزار] ریال ہے'])
            ->and($kept->text)->toBe("Me: [?یہ میٹنگ 15 تاریخ کو نہیں ہے]\nClient: یہ قیمت [?پانچ] [?ہزار] ریال ہے")
            ->and(array_column($kept->segments, 'raw_text'))->toBe([HINDI_ME, HINDI_CLIENT])
            ->and(hindiSigns(array_map(static fn (array $line): array => array_diff_key($line, ['raw_text' => 1]), $kept->segments)))->toBe([]);
    })->with([
        'Soniox' => [fn (): NormalizedTranscript => app(SonioxDriver::class)->normalize([hindiAtSoniox(HINDI_ME, 0), hindiAtSoniox(HINDI_CLIENT, 9000, 'ur')], 'ur')],
        'AssemblyAI, in turns' => [fn (): NormalizedTranscript => app(AssemblyAiDriver::class)->normalize(['audio_channels' => 2, 'language_code' => 'ur', 'utterances' => array_map(
            static fn (string $said, int $i): array => ['channel' => (string) ($i + 1), 'start' => 9000 * $i, 'end' => 9000 * $i + 2400, 'text' => $said,
                'words' => hindiWords($said, 9000 * $i, static fn (string $word, int $from, int $to): array => ['text' => $word, 'start' => $from, 'end' => $to, 'confidence' => 0.95])],
            [HINDI_ME, HINDI_CLIENT], [0, 1])])],
        'AssemblyAI, in words' => [fn (): NormalizedTranscript => app(AssemblyAiDriver::class)->normalize(['audio_channels' => 2, 'language_code' => 'ur', 'words' => array_merge(...array_map(
            static fn (string $said, int $i): array => hindiWords($said, 9000 * $i, static fn (string $word, int $from, int $to): array => ['text' => $word, 'start' => $from, 'end' => $to, 'confidence' => 0.95, 'channel' => (string) ($i + 1)]),
            [HINDI_ME, HINDI_CLIENT], [0, 1]))])],
        'ElevenLabs' => [fn (): NormalizedTranscript => app(ElevenLabsDriver::class)->normalize(['transcripts' => array_map(
            static fn (string $said, int $i): array => ['channel_index' => $i, 'language_code' => 'urd',
                'words' => hindiWords($said, 9000 * $i, static fn (string $word, int $from, int $to): array => ['type' => 'word', 'text' => $word, 'start' => $from / 1000, 'end' => $to / 1000, 'logprob' => -0.05])],
            [HINDI_ME, HINDI_CLIENT], [0, 1])])],
        'Gemini, which times no word' => [function (): NormalizedTranscript {
            $lines = array_merge(...array_map(static fn (string $said, int $i): array => GeminiDriver::toSegments([['text' => $said, 'start_s' => 9 * $i, 'end_s' => 9 * $i + 2]], ['start' => 0.0, 'end' => 60.0], $i + 1, 2, 'ur'),
                [HINDI_ME, HINDI_CLIENT], [0, 1]));

            return new NormalizedTranscript(TranscriptNormalizer::plainText($lines), $lines, 'ur', []);
        }],
    ]);

    it('makes a line of an answer that is one text, so that its marks have a place', function () {
        $kept = hindiStored($this, app(AssemblyAiDriver::class)->normalize(['audio_channels' => 1, 'language_code' => 'ur', 'text' => HINDI_CLIENT]));

        expect($kept->segments)->toHaveCount(1)
            ->and($kept->segments[0])->toMatchArray(['channel' => 1, 'speaker' => 'Speaker', 'start_ms' => 0, 'end_ms' => 60_000, 'raw_text' => HINDI_CLIENT])
            ->and(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe('یہ قیمت [?پانچ] [?ہزار] ریال ہے')
            ->and($kept->text)->toBe('Speaker: یہ قیمت [?پانچ] [?ہزار] ریال ہے');
    });

    it('leaves the English side of a call in two languages as the engine wrote it', function () {
        $answer = app(SonioxDriver::class)->normalize([hindiAtSoniox('The invoice of 15,000 riyals is due on Monday, not Friday.', 0, 'en'), hindiAtSoniox(HINDI_ME, 9000)]);
        $kept = hindiStored($this, $answer);

        expect($kept->segments[0])->toBe($answer->segments[0]->toArray())
            ->and($kept->segments[0]['language'])->toBe('en')
            ->and($kept->segments[1]['language'])->toBe('ur')
            ->and($kept->text)->toBe("Me: The invoice of 15,000 riyals is due on Monday, not Friday.\nClient: [?یہ میٹنگ 15 تاریخ کو نہیں ہے]");
    });

    it('hears a recording as Urdu that an older app asked for in Hindi, a language nobody can choose', function () {
        expect(array_keys(LanguageChoice::OFFERED))->not->toContain('hi')->and(LanguageChoice::normalize('hi'))->toBe('ur');
        $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'hi', 'final_provider' => 'soniox', 'duration_ms' => 60_000]);
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted, 'language' => 'hi', 'meta' => []]);
        $answer = app(SonioxDriver::class)->normalize([hindiAtSoniox(HINDI_ME.' '.HINDI_ME, 0)], 'hi');

        // First it is heard once more, as Urdu. Only when that comes in Hindi letters again are they changed.
        app(TranscriptStore::class)->complete($transcript, $answer);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->language)->toBe('ur')->and($transcript->text)->toBeNull();

        app(TranscriptStore::class)->complete($transcript, $answer);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
            ->and($transcript->language)->toBe('ur')
            ->and(UnsureMarkers::mark($transcript->segments[0], 0.5))->toBe('[?یہ میٹنگ 15 تاریخ کو نہیں ہے یہ میٹنگ 15 تاریخ کو نہیں ہے]');
    });

    it('has none in what an app sends: captions, or the transcript of an engine on the device', function (string $kind, string $engine, int $times) {
        [$device, $token] = $this->enroll(platform: 'macos');
        $session = CaptureSession::factory()->create(['user_id' => $device->user_id, 'device_id' => $device->id, 'final_provider' => 'parakeet_local', 'duration_ms' => 60_000]);
        $lines = array_map(static fn (Segment $line): array => $line->toArray(), [hindiHeard(HINDI_ME), hindiHeard(HINDI_CLIENT, words: false, startMs: 9000, channel: 2)]);

        for ($sent = null; $times > 0; $times--) {
            $sent = $this->asToken($token)->postJson("/api/sessions/{$session->id}/transcripts", ['kind' => $kind, 'provider' => $engine, 'language' => 'ur', 'segments' => $lines])->assertCreated();
        }

        $kept = $session->transcripts()->sole();
        expect(array_map(static fn (array $line): string => UnsureMarkers::mark($line, 0.5), $kept->segments))->toBe(['[?یہ میٹنگ 15 تاریخ کو نہیں ہے]', 'یہ قیمت [?پانچ] [?ہزار] ریال ہے'])
            ->and(array_column($sent->json('segments'), 'text'))->toBe(array_column($kept->segments, 'text'))
            ->and(array_column($sent->json('segments'), 'uncertain'))->toBe([true, true])
            ->and(hindiSigns($sent->json()))->toBe([])
            // What the engine wrote is ours alone.
            ->and($sent->json('segments.0'))->not->toHaveKey('raw_text');
    })->with(['captions' => ['live', 'soniox', 1], 'an engine on the device, which is asked once more first' => ['final', 'parakeet_local', 2]]);

    it('still tells from the captions that Urdu is spoken, before the recording is heard', function () {
        $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null]);
        $live = $session->transcripts()->create(['kind' => TranscriptKind::Live, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing]);
        expect(UrduExpected::in($session->fresh()))->toBeFalse();

        app(TranscriptStore::class)->complete($live, app(SonioxDriver::class)->normalize([hindiAtSoniox(HINDI_ME.' '.HINDI_ME, 0)]));

        expect($live->refresh()->text)->toBe('Speaker: [?یہ میٹنگ 15 تاریخ کو نہیں ہے یہ میٹنگ 15 تاریخ کو نہیں ہے]')
            ->and(UrduExpected::in($session->fresh()))->toBeTrue();
    });
});

describe('a line that was changed later', function () {
    it('keeps its marks when a rule of the vocabulary changes a word in it', function (string $heard, string $marked) {
        app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => 'ریال', 'to' => 'SAR'], ['from' => 'riyals', 'to' => 'SAR']]);

        $kept = hindiStored($this, hindiHeard($heard), hindiHeard('That is 900 riyals.', startMs: 9000, channel: 2));

        expect(UnsureMarkers::mark($kept->segments[0], 0.5))->toBe($marked)
            ->and($kept->segments[0]['uncertain'])->toBeTrue()
            // A line that never had a Hindi letter is as after every rule: its words, and none of them unsure.
            ->and($kept->segments[1])->not->toHaveKey('uncertain')
            ->and(implode(' ', array_column($kept->segments[1]['words'], 'text')))->toBe('That is 900 SAR.')
            ->and(UnsureMarkers::mark($kept->segments[1], 0.5))->toBe('That is 900 SAR.')
            ->and($kept->segments[1]['text'])->toBe('That is 900 SAR.');
    })->with([
        'some words' => [HINDI_CLIENT, 'یہ قیمت [?پانچ] [?ہزار] [?SAR] ہے'],
        'the whole line' => ['कीमत सत्तर हज़ार रियाल है', '[?کیمت ستر ہزار SAR ہے]'],
    ]);

    it('is a sure line once a person has written it, and gets its marks back with "Restore original"', function () {
        $kept = hindiStored($this, hindiHeard(HINDI_CLIENT), hindiHeard('جی بالکل', startMs: 9000, channel: 2));
        $editor = app(TranscriptEditor::class);

        $editor->edit($kept, [0 => 'یہ قیمت چھ ہزار ریال ہے'], 'Omar');
        expect(UnsureMarkers::mark($kept->refresh()->segments[0], 0.5))->toBe('یہ قیمت چھ ہزار ریال ہے')
            ->and($kept->text)->toBe("Me: یہ قیمت چھ ہزار ریال ہے\nClient: جی بالکل")
            ->and(HindiLines::isUnsure($kept->segments[0]))->toBeFalse();

        $editor->restoreOriginal($kept);
        expect(UnsureMarkers::mark($kept->refresh()->segments[0], 0.5))->toBe('یہ قیمت [?پانچ] [?ہزار] ریال ہے')
            ->and($kept->text)->toBe("Me: یہ قیمت [?پانچ] [?ہزار] ریال ہے\nClient: جی بالکل")
            ->and(HindiLines::isUnsure($kept->segments[0]))->toBeTrue();
    });
});

describe('a place that has only text', function () {
    it('has the marks in a row of the Library, in the apps and in the console', function (TranscriptKind $kind, bool $inConsole) {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $kept = hindiStored($this, hindiHeard(HINDI_CLIENT), hindiHeard('जी बिल्कुल', startMs: 9000, channel: 2));
        // While there is no finished transcript the apps show the captions there, and the console nothing.
        Transcript::query()->whereKey($kept->id)->update(['kind' => $kind]);
        $this->actingAs($this->device->user);
        Filament::setCurrentPanel('app');
        $row = CaptureSessionsTable::withRowData(CaptureSession::query())->findOrFail($kept->capture_session_id);
        $item = collect($this->withToken($this->token)->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $kept->capture_session_id);

        $shown = "Me: یہ قیمت [?پانچ] [?ہزار] ریال ہے\nClient: [?جی بلکل]";
        expect([$item['transcript']['preview'], V2RecordingRow::snippet($row)])->toBe([$shown, $inConsole ? $shown : null]);
        // Its sign stands in front of each word, so a row that is cut never shows one without.
        foreach (range(1, mb_strlen($shown)) as $length) {
            expect($kept->preview($length))->not->toMatch('/(?<!\[\?)(?:پانچ|ہزار|جی)/u');
        }
    })->with(['the finished transcript' => [TranscriptKind::Final, true], 'the captions' => [TranscriptKind::Live, false]]);

    it('keeps the end of a mark that is longer than a row of the Library', function (bool $inView, string $said) {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $kept = hindiStored($this, hindiHeard(trim(str_repeat('यह कीमत पाँच हज़ार रियाल है ', 12))));
        $said = trim(str_repeat("{$said} ", 12));
        if ($inView) {
            hindiInViews($kept, [['roman' => $said, 'english' => $said]]);
        }
        $this->actingAs($this->device->user);
        Filament::setCurrentPanel('app');
        $row = CaptureSessionsTable::withRowData(CaptureSession::query())->findOrFail($kept->capture_session_id);
        $item = collect($this->withToken($this->token)->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $kept->capture_session_id);

        // 160 characters for the apps, 140 for the console, with "…" and the end of the mark in them.
        expect($item['transcript']['preview_view'])->toBe($inView ? 'roman' : 'original')
            ->and($item['transcript']['preview'])->toBe('[?'.mb_substr($said, 0, 156).'…]')
            ->and(V2RecordingRow::snippet($row))->toBe('[?'.mb_substr($said, 0, 136).'…]');
    })->with(['in its own words' => [false, 'یہ کیمت پانچ ہزار ریال ہے'], 'in the view it opens in' => [true, 'Yeh keemat paanch hazaar riyal hai']]);

    it('finds the words of such a line, and shows it as one mark', function (string $asked, string $found, bool $long) {
        $line = $long ? str_repeat('اور یہ بات ', 20).HINDI_CLIENT.str_repeat(' اور وہ بات', 20) : HINDI_CLIENT;
        $kept = hindiStored($this, hindiHeard($line), hindiHeard('جی بالکل', startMs: 40_000, channel: 2));

        $result = $this->withToken($this->token)->getJson('/api/search?q='.rawurlencode($asked))->assertOk()->json('data');
        expect($result)->toHaveCount(1)->and($result[0]['session']['id'])->toBe($kept->capture_session_id)->and($result[0]['hits'])->toHaveCount(1);
        ['snippet' => $snippet, 'highlights' => $at] = $result[0]['hits'][0];
        // A long line is cut around what was found, the sign in front of it and the end of the mark are not.
        expect($snippet)->toMatch($long ? '/^\[\?….+یہ قیمت پانچ ہزار ریال ہے.+…\]$/u' : '/^\[\?یہ قیمت پانچ ہزار ریال ہے\]$/u')
            ->and(array_map(static fn (array $range): string => mb_substr($snippet, ...$range), $at))->toBe([$found]);
    })->with([
        'a word that has a mark' => ['ہزار', 'ہزار'],
        'one that has none' => ['قیمت', 'قیمت'],
        'a phrase of both' => ['"ہزار ریال ہے"', 'ہزار ریال ہے'],
    ])->with(['in a short line' => [false], 'in a long one' => [true]]);

    it('makes no title of such a line until a person has corrected it: a title has no room for a mark', function () {
        $kept = hindiStored($this, hindiHeard('अहमद कल नहीं आएगा'), hindiHeard('ٹھیک ہے تو कल بات کرتے ہیں', startMs: 9000), hindiHeard('ویبسائٹ کا کام دیکھ لیں', startMs: 30_000, channel: 2));
        $kept->forceFill(['meta' => [...$kept->meta, 'views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($kept), 'made_at' => now()->toAtomString(), 'model' => 'x',
            'roman' => ['Ahmed kal nahi aye ga', 'Theek hai to kal baat karte hain', 'Website ka kaam dekh lein']]]])->save();

        expect(SureWords::of($kept, 'roman'))->toBe(['Website ka kaam dekh lein'])
            ->and(SureWords::of($kept))->toBe(['ویبسائٹ کا کام دیکھ لیں'])
            // Nothing that was said is sure: no title, and the recording shows its date and its app.
            ->and(AutoTitles::plainText(hindiStored($this, hindiHeard('अहमद कल नहीं आएगा'))))->toBe('');

        app(TranscriptEditor::class)->edit($kept, [0 => 'احمد کل نہیں آئے گا'], 'Omar');
        expect(SureWords::of($kept->refresh()))->toBe(['احمد کل نہیں آئے گا', 'ویبسائٹ کا کام دیکھ لیں']);
    });
});

describe('a view of such a line', function () {
    it('has the marks of the line, whether the model writes a number in letters or in digits', function (string $heard, string $asked, array $written, array $shown) {
        app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, true, 0, [], [], 'everyone');
        $beside = ['roman' => '[?Kal] baat karein ge', 'urdu' => '[?کل] بات کریں گے', 'english' => 'We will talk [?tomorrow]', 'arabic' => 'سنتحدث [?غدا]'];
        $kept = hindiStored($this, hindiHeard($heard), new Segment(2, 'Client', 30_000, 31_000, 'کل بات کریں گے', [new Word('کل', 30_000, 30_250, 0.2)]));

        [$views, $requests] = hindiInViews($kept, [$written, $beside]);

        expect($views['status'])->toBe('ready')
            ->and(array_map(static fn (string $view): string => $views[$view][0], array_combine(array_keys($shown), array_keys($shown))))->toBe($shown)
            ->and($views['check'])->toBe([])
            // The model reads the words alone, so that each of them is checked. One request is enough.
            ->and($requests)->toBe([[$asked, '[?کل] بات کریں گے']])
            // A line that never had a Hindi letter keeps the marks that the model gave it.
            ->and(array_map(static fn (string $view): string => $views[$view][1], array_combine(array_keys($beside), array_keys($beside))))->toBe($beside);
    })->with([
        'all of it' => ['अहमद मंगल को पाँच हज़ार रियाल नहीं देगा', 'اہمد منگل کو پانچ ہزار ریال نہیں دیگا',
            ['roman' => 'Ahmad mangal ko paanch hazar riyal nahi dega', 'urdu' => 'احمد منگل کو پانچ ہزار ریال نہیں دے گا', 'english' => 'Ahmad will not give five thousand riyals on Tuesday', 'arabic' => 'أحمد لن يعطي خمسة آلاف ريال يوم الثلاثاء'],
            ['roman' => '[?Ahmad mangal ko paanch hazar riyal nahi dega]', 'urdu' => '[?احمد منگل کو پانچ ہزار ریال نہیں دے گا]', 'english' => '[?Ahmad will not give five thousand riyals on Tuesday]', 'arabic' => '[?أحمد لن يعطي خمسة آلاف ريال يوم الثلاثاء]']],
        'all of it, digits' => ['अहमद मंगल को पाँच हज़ार रियाल नहीं देगा', 'اہمد منگل کو پانچ ہزار ریال نہیں دیگا',
            ['roman' => 'Ahmad mangal ko 5,000 riyal nahi dega', 'urdu' => 'احمد منگل کو 5,000 ریال نہیں دے گا', 'english' => 'Ahmad will not give 5,000 riyals on Tuesday', 'arabic' => 'أحمد لن يعطي 5,000 ريال يوم الثلاثاء'],
            ['roman' => '[?Ahmad mangal ko 5,000 riyal nahi dega]', 'urdu' => '[?احمد منگل کو 5,000 ریال نہیں دے گا]', 'english' => '[?Ahmad will not give 5,000 riyals on Tuesday]', 'arabic' => '[?أحمد لن يعطي 5,000 ريال يوم الثلاثاء]']],
        'some words of it' => [HINDI_CLIENT, 'یہ قیمت پانچ ہزار ریال ہے',
            ['roman' => 'Yeh qeemat paanch hazar riyal hai', 'urdu' => 'یہ قیمت پانچ ہزار ریال ہے', 'english' => 'This price is five thousand riyals', 'arabic' => 'هذا السعر خمسة آلاف ريال'],
            ['roman' => 'Yeh qeemat [?paanch] [?hazar] riyal hai', 'urdu' => 'یہ قیمت [?پانچ] [?ہزار] ریال ہے', 'english' => '[?This price is five thousand riyals]', 'arabic' => '[?هذا السعر خمسة آلاف ريال]']],
        'some words of it, digits' => [HINDI_CLIENT, 'یہ قیمت پانچ ہزار ریال ہے',
            ['roman' => 'Yeh qeemat 5,000 riyal hai', 'urdu' => 'یہ قیمت 5,000 ریال ہے', 'english' => 'This price is 5,000 riyals', 'arabic' => 'هذا السعر 5,000 ريال'],
            ['roman' => 'Yeh qeemat [?5,000] riyal hai', 'urdu' => 'یہ قیمت [?5,000] ریال ہے', 'english' => '[?This price is 5,000 riyals]', 'arabic' => '[?هذا السعر 5,000 ريال]']],
        'one word of a number, the money in front of it' => ['دو हज़ार پانچ سو روپے کا بل ہے', 'دو ہزار پانچ سو روپے کا بل ہے',
            ['roman' => 'Rs 2,500 ka bill hai', 'urdu' => 'Rs 2,500 کا bill ہے', 'english' => 'The bill is Rs 2,500', 'arabic' => 'الفاتورة 2,500 روبية'],
            ['roman' => '[?Rs] [?2,500] ka bill hai', 'urdu' => '[?Rs] [?2,500] کا bill ہے', 'english' => '[?The bill is Rs 2,500]', 'arabic' => '[?الفاتورة 2,500 روبية]']],
        'a "not" in it, and what could not be heard' => ['ہم کل [unclear] नहीं آئیں گے اور پرسوں بھی', 'ہم کل [unclear] نہیں آئیں گے اور پرسوں بھی',
            ['roman' => 'Hum kal [unclear] nahi aayein ge aur parson bhi', 'urdu' => 'ہم کل [unclear] نہیں آئیں گے اور پرسوں بھی', 'english' => 'We [unclear] will not come tomorrow or the day after', 'arabic' => 'لن نأتي غدا [unclear] ولا بعد غد'],
            ['roman' => 'Hum kal [unclear] [?nahi] aayein ge aur parson bhi', 'urdu' => 'ہم کل [unclear] [?نہیں] آئیں گے اور پرسوں بھی', 'english' => '[?We] [unclear] [?will not come tomorrow or the day after]', 'arabic' => '[?لن نأتي غدا] [unclear] [?ولا بعد غد]']],
        'only the full stop' => ['یہ کل نہیں ہو گا।', 'یہ کل نہیں ہو گا۔',
            ['roman' => 'Yeh kal nahi ho ga.', 'urdu' => 'یہ کل نہیں ہو گا۔', 'english' => 'This will not happen tomorrow.', 'arabic' => 'لن يحدث هذا غدا.'],
            ['roman' => 'Yeh kal nahi ho ga.', 'urdu' => 'یہ کل نہیں ہو گا۔', 'english' => 'This will not happen tomorrow.', 'arabic' => 'لن يحدث هذا غدا.']],
    ]);

    it('gets a "not" or a number back that the model left out, with its mark', function (string $heard, string $written, string $shown) {
        $kept = hindiStored($this, hindiHeard($heard));

        [$views, $requests] = hindiInViews($kept, [['roman' => $written, 'urdu' => $kept->segments[0]['text'], 'english' => 'One line in English.']]);

        // It was asked once more and left it out again: the word of the line stands there, as it sounds.
        expect($requests)->toHaveCount(2)
            ->and($views['roman'][0])->toBe($shown)
            ->and($views['mended']['roman'])->toBe([0]);
    })->with([
        'a "not" in Hindi letters' => ['अहमद मंगल को पाँच हज़ार रियाल नहीं देगा', 'Ahmad mangal ko 5,000 riyal dega', '[?Ahmad mangal ko 5,000 riyal nhen dega]'],
        'a number in Hindi letters' => ['अहमद मंगल को पाँच हज़ार रियाल नहीं देगा', 'Ahmad mangal ko riyal nahi dega', '[?Ahmad mangal ko panch hzar riyal nahi dega]'],
        'a "not" in a line with a few' => ['ہم کل नहीं آئیں گے اور پرسوں بھی', 'Hum kal aayein ge aur parson bhi', 'Hum kal [?nhen] aayein ge aur parson bhi'],
    ]);

    it('keeps the words of the line with their marks where the model gives none that can be kept', function (array $written) {
        $kept = hindiStored($this, hindiHeard('अहमद कल नहीं आएगा'), hindiHeard(HINDI_CLIENT, startMs: 9000, channel: 2));

        [$views] = hindiInViews($kept, $written);

        expect($views['status'])->toBe('ready')
            ->and([$views['roman'], $views['urdu'], $views['english']])->toBe(array_fill(0, 3, ['[?اہمد کل نہیں آئےگا]', 'یہ قیمت [?پانچ] [?ہزار] ریال ہے']));
    })->with([
        'it left the lines out' => [[]],
        'it wrote Hindi letters' => [array_fill(0, 2, array_fill_keys(['roman', 'urdu', 'english'], HINDI_ME))],
        'it put marks of its own there' => [[['roman' => 'Ahmad kal [?nahi] aayega', 'urdu' => 'احمد کل [?نہیں] آئے گا', 'english' => 'Ahmad will [?not] come tomorrow'],
            ['roman' => 'Yeh qeemat [?paanch] hazar riyal hai', 'urdu' => 'یہ قیمت [?پانچ] ہزار ریال ہے', 'english' => 'This price is [?five] thousand riyals']]],
    ]);

    it('says "Check amount" at the marked place where a number differs', function (bool $facts) {
        app(InterfaceFlags::class)->set(InterfaceFlags::GT_NUMBERS, $facts, 0, [], [], 'everyone');
        $kept = hindiStored($this, hindiHeard('यह कीमत पाँच हज़ार रियाल है'), hindiHeard(HINDI_CLIENT, startMs: 9000, channel: 2));
        $written = ['roman' => 'Yeh qeemat 50,000 riyal hai', 'urdu' => 'یہ قیمت پانچ ہزار ریال ہے', 'english' => 'This price is 50,000 riyals'];

        [$views] = hindiInViews($kept, [$written, $written]);

        expect([$views['english'], $views['urdu']])->toBe([['[?This price is 50,000 riyals]', '[?This price is 50,000 riyals]'], ['[?یہ قیمت پانچ ہزار ریال ہے]', 'یہ قیمت [?پانچ] [?ہزار] ریال ہے']])
            ->and($views['check'])->not->toHaveKey('urdu');
        foreach ($views['english'] as $line => $text) {
            [$check] = $views['check']['english'][$line];
            expect(mb_substr($text, $check['at'][0], $check['at'][1] - $check['at'][0]))->toBe($text);
        }
    })->with(['the number checks off' => [false], 'the number checks on' => [true]]);
});
