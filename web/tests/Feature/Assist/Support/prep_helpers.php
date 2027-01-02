<?php

declare(strict_types=1);

use App\Services\Assist\AssistPrepAi;
use App\Services\Assist\AssistPrepFailed;
use App\Services\Assist\PrepVoice;
use Illuminate\Http\UploadedFile;

require_once __DIR__.'/assist_helpers.php';
require_once __DIR__.'/../../../Support/pdf_fixture.php';

/*
 * Get ready's fakes (V23-14): a model that reads files and builds preparations from scripted answers, and a voice-note
 * engine. Nothing leaves the process.
 */

/** A fake preparation model; what it was asked is in ->calls. */
final class FakePrepAi implements AssistPrepAi
{
    /** @var list<array{call: string, model: string, input: mixed}> */
    public array $calls = [];

    /** @var list<array<string, mixed>> */
    public array $builds = [];

    public string $pageText = "=== Page 1 ===\nAyesha Khan. Sales executive, 2 years at Qureshi Textiles, Faisalabad. About 40 shops on one route.";

    public string $imageText = 'Ayesha Khan. Sales, 2 years at Qureshi Textiles. Route sales up 25% in 2025.';

    public int $pages = 1;

    /** Seconds each build takes (the clock moves). */
    public int $buildSeconds = 0;

    public bool $fail = false;

    /** Runs while a build waits on the model (a test's way to change things meanwhile). */
    public ?Closure $duringBuild = null;

    /** What the model makes of a preparation when it is corrected, besides the summary. */
    public ?Closure $corrected = null;

    /** Seconds each PDF read takes (the clock moves): a slow reader. */
    public int $readSeconds = 0;

    /** The PDF read (1-based, counted over the fake's life) that fails. */
    public ?int $failRead = null;

    public function pdfText(string $pdf, string $name): array
    {
        $this->calls[] = ['call' => 'pdf', 'model' => 'claude-haiku-5-5', 'input' => $name];
        if ($this->readSeconds > 0) {
            test()->travel($this->readSeconds)->seconds();
        }
        if ($this->failRead !== null && count(array_filter($this->calls, fn (array $c): bool => $c['call'] === 'pdf')) === $this->failRead) {
            throw new RuntimeException('The reading model is unavailable.');
        }

        return ['text' => $this->pageText, 'pages' => $this->pages, 'model' => 'claude-haiku-5-5', 'tokens' => self::tokens(2000, 300)];
    }

    public function imageText(string $bytes, string $mime, string $name): array
    {
        $this->calls[] = ['call' => 'image', 'model' => 'claude-haiku-5-5', 'input' => [$mime, strlen($bytes)]];

        return ['text' => $this->imageText, 'model' => 'claude-haiku-5-5', 'tokens' => self::tokens(1600, 200)];
    }

    public function digest(string $text): array
    {
        $this->calls[] = ['call' => 'digest', 'model' => 'claude-haiku-5-5', 'input' => mb_strlen($text)];

        return ['text' => 'Digest: '.mb_substr($text, 0, 200), 'model' => 'claude-haiku-5-5', 'tokens' => self::tokens(9000, 600)];
    }

    public function build(array $input, string $model): array
    {
        $this->calls[] = ['call' => 'build', 'model' => $model, 'input' => $input];
        $this->duringBuild?->__invoke();
        if ($this->buildSeconds > 0) {
            test()->travel($this->buildSeconds)->seconds();
        }
        if ($this->fail) {
            throw new AssistPrepFailed('unavailable', ['model' => $model, 'tokens' => self::tokens(100, 0)]);
        }
        $data = array_shift($this->builds) ?? ($input['meeting'] === 'interview' ? prepInterviewResult() : prepClientResult());

        return ['data' => $data, 'model' => $model, 'tokens' => self::tokens(10000, 2500)];
    }

    public function correct(array $result, string $correction, array $input, string $model): array
    {
        $this->calls[] = ['call' => 'correct', 'model' => $model, 'input' => $correction];
        $result = $this->corrected === null ? $result : ($this->corrected)($result);
        $result['summary'] = 'Corrected: '.$correction;

        return ['data' => $result, 'model' => $model, 'tokens' => self::tokens(6000, 1000)];
    }

    /** @return array{input: int, cached: int, written: int, output: int} */
    public static function tokens(int $in, int $out): array
    {
        return ['input' => $in, 'cached' => 0, 'written' => 0, 'output' => $out];
    }
}

/** A fake voice-note engine: the words it "hears", and the temp paths it was given. */
final class FakePrepVoice extends PrepVoice
{
    public string $heard = 'Main ne Qureshi Textiles mein 2 saal sales ki. Notice period ek mahina hai.';

    public string $language = 'roman_ur';

    /** @var list<string> */
    public array $paths = [];

    public function __construct() {}

    /** Called before each note is heard (a test's way to add another note "at the same time"). */
    public ?Closure $whileHearing = null;

    /** Whether the server could hear a note (ffmpeg and an engine set up). */
    public bool $works = true;

    public function available(): bool
    {
        return $this->works;
    }

    protected function hear(string $wav, float $seconds, ?string $language): array
    {
        $this->paths[] = $wav;
        $this->whileHearing?->__invoke();

        return ['text' => $this->heard, 'language' => $this->language, 'billed_ms' => 42_000, 'engine' => 'soniox'];
    }

    protected function decode(string $path, string $wav, int $maxSeconds): float
    {
        file_put_contents($wav, 'decoded');

        return str_contains((string) file_get_contents($path), 'LONG') ? (float) $maxSeconds : 60.0;
    }
}

function fakePrepAi(): FakePrepAi
{
    $fake = new FakePrepAi;
    app()->instance(AssistPrepAi::class, $fake);

    return $fake;
}

function fakePrepVoice(): FakePrepVoice
{
    $fake = new FakePrepVoice;
    app()->instance(PrepVoice::class, $fake);

    return $fake;
}

/** A small valid PDF of [$pages] pages (its pages are counted by qpdf; the test is skipped without it). */
function prepPdf(int $pages = 1): UploadedFile
{
    requireQpdf();

    return UploadedFile::fake()->createWithContent('cv.pdf', pdfFixture($pages));
}

/** A voice note's upload: an m4a's first bytes, then [$rest] (`LONG` makes the fake engine hear a note too long). */
function prepAudio(string $name = 'note.m4a', string $rest = 'audio'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "\x00\x00\x00\x18ftypM4A \x00\x00\x00\x00".$rest);
}

/** A small photo (a real PNG). */
function prepPhoto(): UploadedFile
{
    return UploadedFile::fake()->image('cv-photo.png', 2000, 1200);
}

/** @return array<string, mixed> what the fake model builds for an interview */
function prepInterviewResult(): array
{
    return [
        'summary' => 'Interview for Sales Executive at Mehran Foods. You have 2 years of route sales.',
        'summary_en' => 'Interview for Sales Executive at Mehran Foods.',
        'title' => 'Sales Executive at Mehran Foods', 'counterpart' => '', 'company' => 'Mehran Foods',
        'role' => 'Sales Executive at Mehran Foods, Faisalabad', 'project' => '',
        'scope' => ['field sales to shops', 'monthly targets'], 'out_of_scope' => ['accounting'],
        'strengths' => [['text' => 'Route sales', 'evidence' => 'About 40 shops on one route']],
        'gaps' => ['No FMCG experience'],
        'questions' => [
            ['q' => 'Tell me about yourself.', 'why' => 'The opener.', 'answer' => "I'm Ayesha. For two years I've sold textiles to about 40 shops in Faisalabad.", 'type' => 'intro'],
            ['q' => 'How big was your route?', 'why' => 'Scale.', 'answer' => 'About 40 shops on one route.', 'type' => 'duty'],
            ['q' => 'What did you sell last year?', 'why' => 'Results.', 'answer' => 'I sold 900 cartons a month.', 'type' => 'duty'],
            ['q' => 'Have you used SAP?', 'why' => 'Outside the role.', 'answer' => "That's a bit outside this role, but here's how I'd approach it. I haven't used SAP yet.", 'type' => 'out_of_scope'],
        ],
        'stories' => [['title' => 'Route growth', 'situation' => 'A slow route.', 'action' => 'I visited every shop weekly.', 'result' => 'Sales went up 25% in 2025.']],
        'intro' => "I'm Ayesha. I've sold textiles to about 40 shops for two years.",
        'opening' => '', 'asked' => [], 'done' => [], 'not_done' => [],
        'ask_them' => ['Which areas would I cover?'],
        'missing_info' => [['key' => 'notice', 'question' => 'What is your notice period?'], ['key' => 'salary', 'question' => 'What salary do you expect?'], ['key' => 'x', 'question' => 'A third?'], ['key' => 'y', 'question' => 'A fourth?']],
    ];
}

/** @return array<string, mixed> what the fake model builds for a client meeting with nothing left */
function prepClientResult(): array
{
    return [
        'summary' => 'Weekly call about the order portal.', 'summary_en' => 'Weekly call about the order portal.',
        'title' => 'Order portal weekly', 'counterpart' => 'Nadia', 'company' => 'Mehran Foods', 'role' => '', 'project' => 'The order portal',
        'scope' => [], 'out_of_scope' => [], 'strengths' => [], 'gaps' => [],
        'questions' => [['q' => 'When is payments live?', 'why' => 'They wait for it.', 'answer' => "It's done and live now.", 'type' => 'status']],
        'stories' => [], 'intro' => '',
        'opening' => "Hi everyone, I'm Hassam. Quick update on the order portal: everything we agreed is done, login, the product list and payments. Call me on 0300 1234567 or hassam@example.com.",
        'asked' => ['Login', 'Product list', 'Payments'], 'done' => ['Login', 'Product list', 'Payments'], 'not_done' => [],
        'ask_them' => ['Can we demo payments today?'], 'missing_info' => [],
    ];
}
