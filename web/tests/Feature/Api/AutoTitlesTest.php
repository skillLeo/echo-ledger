<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Mail\TranscriptFailedMail;
use App\Mail\TranscriptReadyMail;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\TitleWriter;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Support\WebAddresses;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/* Automatic titles (since v1.5, Phase 1C): an untitled recording is named from what was said; a person's title wins. */

/** A title writer that answers [$title] and counts its calls. */
function fakeTitleWriter(string $title = '"Laptop — 16 vs 32 GB."'): object
{
    $fake = new class($title) implements TitleWriter
    {
        public int $calls = 0;

        public ?string $language = null;

        public ?bool $roman = null;

        public ?string $input = null;

        public function __construct(private readonly string $answer) {}

        public function title(string $transcript, string $language, bool $roman = false): array
        {
            $this->calls++;
            $this->language = $language;
            $this->roman = $roman;
            $this->input = $transcript;

            return ['title' => $this->answer, 'input_tokens' => 300, 'output_tokens' => 20, 'model' => 'claude-haiku-5-5'];
        }
    };
    app()->instance(TitleWriter::class, $fake);

    return $fake;
}

function finishVoiceNote(object $test, array $session = [], string $text = 'Mujhe laptop chahiye solah GB wala ya battees GB wala, kal tak bata dena'): CaptureSession
{
    $model = $test->makeReadySession($test->device, Fixtures::audio(4000), ['source_app' => 'voice_note', 'language' => 'ur', ...$session]);
    $transcript = $model->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'ur']);
    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('Me: '.$text, [new Segment(1, 'Me', 0, 4000, $text)], 'ur'));

    return $model->refresh();
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
});

it('names an untitled recording with Claude Haiku once its transcript is ready, and says the title is automatic', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $writer = fakeTitleWriter();

    $session = finishVoiceNote($this);

    expect($session->title)->toBe('Laptop — 16 vs 32 GB')->and($session->title_auto)->toBeTrue()
        ->and($writer->calls)->toBe(1)->and($writer->language)->toBe('ur')
        ->and(UsageLedgerEntry::query()->where('use_case', 'auto_title')->where('capture_session_id', $session->id)->count())->toBe(1);
    $this->getJson("/api/sessions/{$session->id}")->assertOk()->assertJsonPath('title', 'Laptop — 16 vs 32 GB')->assertJsonPath('title_auto', true);
    $item = collect($this->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $session->id);
    expect($item['title_auto'])->toBeTrue();
});

it('falls back to the first words without a key', function () {
    $writer = fakeTitleWriter();

    $session = finishVoiceNote($this);

    expect($session->title)->toBe('Mujhe laptop chahiye solah GB wala ya battees')->and($session->title_auto)->toBeTrue()
        ->and($writer->calls)->toBe(0);
});

it('never replaces a title a person set, at upload or later, and clearing it asks for the automatic one again', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $writer = fakeTitleWriter();

    $named = finishVoiceNote($this, ['title' => 'Groceries']);
    expect($named->title)->toBe('Groceries')->and($named->title_auto)->toBeFalse()->and($writer->calls)->toBe(0);
    $this->getJson("/api/sessions/{$named->id}")->assertOk()->assertJsonPath('title_auto', false);

    $auto = finishVoiceNote($this);
    $this->patchJson("/api/sessions/{$auto->id}", ['title' => 'My laptop'])->assertOk()->assertJsonPath('data.title', 'My laptop')->assertJsonPath('data.title_auto', false);
    // The transcript made again (a re-transcription) does not touch it.
    app(AutoTitles::class)->make($auto->refresh());
    expect($auto->refresh()->title)->toBe('My laptop');

    $this->patchJson("/api/sessions/{$auto->id}", ['title' => null])->assertOk()->assertJsonPath('data.title', 'Laptop — 16 vs 32 GB')->assertJsonPath('data.title_auto', true);
    expect($writer->calls)->toBe(2);
});

it('keeps the caller\'s name as the title of a call with a known person', function () {
    $writer = fakeTitleWriter();
    $session = finishVoiceNote($this, ['source_app' => 'whatsapp', 'caller_name' => 'Omar Khan']);

    expect($session->title)->toBeNull()->and($session->displayTitle())->toBe('Call with Omar Khan')->and($writer->calls)->toBe(0);
});

it('keeps titles short, on one line, without quotes or a full stop', function () {
    expect(AutoTitles::clean("  \"Invoice for March.\"\n"))->toBe('Invoice for March')
        ->and(mb_strlen(AutoTitles::clean(str_repeat('word ', 30))))->toBeLessThanOrEqual(60)
        ->and(AutoTitles::firstWords('[unclear] hello'))->toBe('[unclear] hello')
        ->and(AutoTitles::plainText(new Transcript(['segments' => [['text' => '[unclear] kal [?meeting] hai']]])))->toBe('kal meeting hai');
});

it('keeps web and email addresses out of a title, which mail apps would turn into links (SW-17)', function () {
    expect(AutoTitles::clean('Pay the invoice at evil.example/pay today'))->toBe('Pay the invoice at today')
        ->and(AutoTitles::clean('Call about https://x.test/a and the budget'))->toBe('Call about and the budget')
        ->and(AutoTitles::clean('Meeting with the pay.com team.'))->toBe('Meeting with the team')
        ->and(AutoTitles::clean('Write to ali@example.com'))->toBe('Write to')
        // Fewer than 2 words left: no title from the writer, so the recording's first words are used.
        ->and(AutoTitles::clean('Open www.example.org'))->toBe('')
        // Joined to other text, an IP address, or an ending no list holds: still left out.
        ->and(AutoTitles::clean('Pay now via:evil.com and 10.0.0.1/pay today'))->toBe('Pay now and today')
        ->and(AutoTitles::clean('Meeting about pay.museum prices'))->toBe('Meeting about prices')
        // Words that only look a little like one stay.
        ->and(AutoTitles::clean('Node.js setup, v1.2 plan and 3.5 lakh'))->toBe('Node.js setup, v1.2 plan and 3.5 lakh')
        ->and(AutoTitles::clean('میٹنگ کا خلاصہ، کل۔'))->toBe('میٹنگ کا خلاصہ، کل')
        ->and(AutoTitles::firstWords('kal evil.com/pay par paise bhej dena'))->toBe('kal par paise bhej dena');

    $writer = fakeTitleWriter('Open www.example.org');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $session = finishVoiceNote($this);

    expect($writer->calls)->toBe(1)->and($session->title)->toBe('Mujhe laptop chahiye solah GB wala ya battees');
});

it('makes a web address in a title unlinkable in the transcript emails, a caller\'s or file\'s name too (SW-17)', function () {
    $ready = new TranscriptReadyMail('Call with pay.com/now', 'https://example.test/app/sessions/1');
    $failed = new TranscriptFailedMail('Notes from ali@example.com', 'https://example.test/app/sessions/1');

    expect($ready->envelope()->subject)->toBe('Transcript ready: Call with pay․com/now')
        ->and($ready->render())->toContain('Call with pay․com/now')->not->toContain('pay.com')
        ->and($failed->envelope()->subject)->toContain('ali＠example․com')
        ->and($failed->render())->not->toContain('ali@example.com')
        ->and(WebAddresses::unlinked('Node.js call, v1.2'))->toBe('Node.js call, v1.2')
        ->and(WebAddresses::unlinked('see https://evil.example/pay'))->toBe('see https：//evil․example/pay');
});

it('finds an address with an international ending, marks in its name, or invisible characters by a dot (SW-34)', function (string $text) {
    expect(WebAddresses::in($text))->toBeTrue()
        ->and(WebAddresses::unlinked('Pay at '.$text))->toStartWith('Pay at ')->not->toContain('.')->not->toContain('@');
})->with([
    'an xn-- ending' => 'evil.xn--p1ai/pay',
    'an ending with marks' => 'evil.भारत/pay',
    'a name with marks' => 'पेमेंट.com/pay',
    'a zero-width space before the dot' => "evil\u{200B}.example/pay",
    'a soft hyphen after the dot' => "evil.\u{00AD}example/pay",
    'word joiners in an email address' => "ali\u{2060}@evil\u{2060}.com",
    'an invisible character inside the ending' => "evil.c\u{200B}om/pay",
    'an invisible character in an IP address' => "10.0.0\u{200B}.1/pay",
    'an ideographic dot' => 'evil。com/pay',
    'full-width dots' => 'pay．evil．com',
    'a half-width ideographic dot after www' => 'www｡evil.com',
    'an email address with an ideographic dot' => 'ali@evil。com',
    'an IP address with full-width dots' => '10．0．0．1/pay',
]);

it('makes the dot look-alikes unlinkable too', function () {
    expect(WebAddresses::unlinked('Pay at evil。com now'))->toBe('Pay at evil․com now')
        ->and(WebAddresses::unlinked('pay．evil．com'))->toBe('pay․evil․com');
});

it('still leaves words that only look a little like an address (SW-34)', function () {
    expect(WebAddresses::unlinked('e.g. v1.2, 3.5 lakh, i.e. Node.js'))->toBe('e.g. v1.2, 3.5 lakh, i.e. Node.js')
        ->and(WebAddresses::unlinked('میٹنگ کا خلاصہ، کل۔'))->toBe('میٹنگ کا خلاصہ، کل۔')
        // A full stop in Chinese or Japanese prose is no dot of an address.
        ->and(WebAddresses::unlinked('会議は明日です。次の議題'))->toBe('会議は明日です。次の議題')
        ->and(WebAddresses::in('会議は明日です。次の議題'))->toBeFalse();
});
