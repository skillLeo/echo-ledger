<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Screens\MeetingPack;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\SoundCheck;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The Arabic view (Madad GT-15): English and Urdu calls get an Arabic translation after the call, in Naskh and right to
 * left, while the flag gt_captions is on for the person whose call it is; off, everything is as before.
 */

/** A converter that writes "ع: " and the line's own words as its Arabic, and records the views it was asked for. */
function arabicConverter(): object
{
    $fake = new class implements TranscriptConverter
    {
        /** @var list<list<string>> */
        public array $asked = [];

        public function convert(array $lines, string $language, array $views): array
        {
            $this->asked[] = $views;

            return [
                'lines' => array_map(fn (string $t): array => array_intersect_key([
                    'roman' => implode(' ', array_map(SoundCheck::plainRoman(...), SoundCheck::words($t))),
                    'english' => 'E: '.$t, 'urdu' => 'U: '.$t, 'arabic' => 'سأرسل الفاتورة غدا: '.$t,
                ], array_flip($views)), $lines),
                'input_tokens' => 100, 'output_tokens' => 200, 'model' => 'claude-sonnet-5-5',
            ];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);

    return $fake;
}

function arabicCall(object $test, string $language = 'en'): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'status' => 'completed']);
    $words = $language === 'ur' ? ['آپ کیسے ہیں', 'میں ٹھیک ہوں'] : ['I will send the invoice tomorrow', 'Thank you very much'];

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => $language,
        'text' => "Me: {$words[0]}\nClient: {$words[1]}", 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => $words[0]],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => $words[1]],
        ]]);
}

/** The flag on for [$userId] only (the admin's list). */
function arabicFlagFor(int $userId): void
{
    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, false, 0, [], [$userId], 'off');
}

function ownerOf(Transcript $transcript): User
{
    return User::query()->findOrFail(CaptureSession::query()->findOrFail($transcript->capture_session_id)->user_id);
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
});

it('changes nothing while the flag is off: the same views, no arabic key filled, and the AI asked exactly as before', function () {
    $fake = arabicConverter();
    $english = arabicCall($this);
    $urdu = arabicCall($this, 'ur');

    expect(TranscriptViews::available($english))->toBe(['urdu'])
        ->and(TranscriptViews::available($urdu))->toBe(['roman', 'urdu', 'english'])
        ->and(TranscriptViews::choicesFor(ownerOf($english)))->not->toHaveKey('arabic');
    app(TranscriptViews::class)->make($english);
    $state = $this->getJson("/api/transcripts/{$english->id}/views")->assertOk()->json();
    expect($fake->asked)->toBe([['urdu']])->and($state['available'])->toBe(['urdu'])->and($state['arabic'])->toBeNull()
        // The instructions and the answer's shape of every request without the Arabic view are today's.
        ->and(ClaudeTranscriptConverter::system(['roman', 'urdu', 'english']))->not->toContain('"arabic"')
        ->and(ClaudeTranscriptConverter::schema(['urdu'])['properties']['lines']['items']['required'])->toBe(['index', 'roman', 'english', 'urdu', 'misheard'])
        ->and(ClaudeTranscriptConverter::schema(['urdu'])['properties']['lines']['items']['properties'])->not->toHaveKey('arabic');
});

it('offers Arabic last for English and Urdu calls of a person with the flag, and to nobody else', function () {
    $english = arabicCall($this);
    arabicFlagFor(ownerOf($english)->id);

    expect(TranscriptViews::available(arabicCall($this)))->toBe(['urdu', 'arabic'])
        ->and(TranscriptViews::available(arabicCall($this, 'ur')))->toBe(['roman', 'urdu', 'english', 'arabic'])
        // An Arabic call is not translated into Arabic; the other languages keep their English.
        ->and(TranscriptViews::available(arabicCall($this, 'ar')))->toBe(['english', 'urdu'])
        ->and(TranscriptViews::available(arabicCall($this, 'fr')))->toBe(['english'])
        ->and(TranscriptViews::choicesFor(ownerOf($english)))->toHaveKey('arabic');

    // Somebody else's call: no Arabic.
    [$other, $otherToken] = $this->enroll(platform: 'android');
    $this->asToken($otherToken);
    $this->device = $other;
    expect(TranscriptViews::available(arabicCall($this)))->toBe(['urdu']);
});

it('asks the AI for the Arabic view with its own instructions and field, and keeps it with the others', function () {
    $fake = arabicConverter();
    $transcript = arabicCall($this);
    arabicFlagFor(ownerOf($transcript)->id);

    app(TranscriptViews::class)->make($transcript);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($fake->asked)->toBe([['urdu', 'arabic']])
        ->and($state['available'])->toBe(['urdu', 'arabic'])
        ->and($state['arabic'])->toBe(['سأرسل الفاتورة غدا: I will send the invoice tomorrow', 'سأرسل الفاتورة غدا: Thank you very much'])
        ->and($state['urdu'][0])->toBe('U: I will send the invoice tomorrow')
        ->and(ClaudeTranscriptConverter::system(['urdu', 'arabic']))->toContain('"arabic": a faithful translation into Modern Standard Arabic')
        ->and(ClaudeTranscriptConverter::schema(['urdu', 'arabic'])['properties']['lines']['items']['required'])->toBe(['index', 'roman', 'english', 'urdu', 'arabic', 'misheard']);
    // Its words find the call.
    $this->getJson('/api/search?q='.urlencode('الفاتورة'))->assertOk()->assertJsonPath('data.0.session.id', $transcript->capture_session_id);
});

it('asks again for an Arabic line written in Urdu letters or not translated, and lets a short name or number stay', function () {
    $source = 'I will send the invoice tomorrow';
    expect(TranscriptViews::failures($source, ['arabic' => 'سأرسل الفاتورة غدا'], ['arabic'], 'en'))->toBe([])
        // Urdu letters (ی ک ہ ے): the line was written in Urdu, not Arabic.
        ->and(TranscriptViews::failures($source, ['arabic' => 'میں کل انوائس بھیج دوں گا'], ['arabic'], 'en'))->toBe(['arabic'])
        ->and(TranscriptViews::failures($source, ['arabic' => 'سأرسل الفاتورة غدی'], ['arabic'], 'en'))->toBe(['arabic'])
        // The English copied.
        ->and(TranscriptViews::failures($source, ['arabic' => $source], ['arabic'], 'en'))->toBe(['arabic'])
        // A name, or two words, may stay in Latin letters.
        ->and(TranscriptViews::failures('Omar Khan', ['arabic' => 'Omar Khan'], ['arabic'], 'en'))->toBe([])
        // Markers stay as in every view.
        ->and(TranscriptViews::failures('send the [?invoice] tomorrow', ['arabic' => 'أرسل الفاتورة غدا'], ['arabic'], 'en'))->toBe(['arabic']);
});

it('lists Arabic only once it is made: views made before it was offered keep what they had', function () {
    arabicConverter();
    $transcript = arabicCall($this);
    app(TranscriptViews::class)->make($transcript);
    arabicFlagFor(ownerOf($transcript)->id);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($state['status'])->toBe('ready')->and($state['available'])->toBe(['urdu'])->and($state['arabic'])->toBeNull();
});

it('exports the Arabic view to Word marked Arabic and right to left, and to HTML in Naskh', function () {
    arabicConverter();
    $transcript = arabicCall($this);
    arabicFlagFor(ownerOf($transcript)->id);
    app(TranscriptViews::class)->make($transcript);

    $docx = (string) $this->get("/api/transcripts/{$transcript->id}/export?format=docx&view=arabic")->assertOk()->getContent();
    $path = tempnam(sys_get_temp_dir(), 'el-test-docx');
    file_put_contents($path, $docx);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($path);
    expect($xml)->toContain('<w:pPr><w:bidi/></w:pPr>')
        ->toContain('<w:rPr><w:szCs w:val="24"/><w:rtl/><w:lang w:bidi="ar-SA"/></w:rPr><w:t xml:space="preserve">سأرسل الفاتورة غدا: I will send the invoice tomorrow</w:t>');

    $html = (string) $this->get("/api/transcripts/{$transcript->id}/export?format=html&view=arabic")->assertOk()->getContent();
    expect($html)->toContain('<p dir="rtl">')->toContain('<span class="text" lang="ar">سأرسل الفاتورة غدا: Thank you very much</span>')
        ->toContain('.text:lang(ar){font-family:"Noto Naskh Arabic"');
    // The original words stay as they were.
    $plain = (string) $this->get("/api/transcripts/{$transcript->id}/export?format=html")->assertOk()->getContent();
    expect($plain)->not->toContain('lang="ar"')->not->toContain('Noto Naskh Arabic');
});

it('shares the Arabic view in Naskh, its lines right to left, and puts it in the meeting pack and the console player', function () {
    arabicConverter();
    $transcript = arabicCall($this);
    arabicFlagFor(ownerOf($transcript)->id);
    app(TranscriptViews::class)->make($transcript);
    $session = CaptureSession::query()->findOrFail($transcript->capture_session_id);

    $link = $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600, 'view' => 'arabic'])->assertCreated();
    $page = (string) $this->get($link->json('url'))->assertOk()->getContent();
    expect($page)->toContain('<div class="card"  lang="ar" >')
        ->toContain('<p class="line" dir="rtl">')
        ->toContain('سأرسل الفاتورة غدا: Thank you very much')
        ->toContain('العربية view, written by AI from the transcript.')
        // A font list with `inherit` in it is dropped whole: Naskh comes first, then real faces.
        ->toContain('[lang="ar"] .line { font-family: "Noto Naskh Arabic", system-ui')
        ->not->toContain(', inherit;');

    $pack = $this->get("/api/sessions/{$session->id}/pack?format=html&view=arabic")->assertOk();
    $html = $pack->streamedContent() ?: (string) $pack->getContent();
    expect(in_array('arabic', MeetingPack::VIEWS, true))->toBeTrue()
        ->and($html)->toContain('@font-face{font-family:"Noto Naskh Arabic";src:url(data:font/woff2;base64,')
        ->not->toContain('@font-face{font-family:"Noto Nastaliq Urdu"');

    $player = TranscriptPlayerEntry::payload($session);
    expect($player['views']['available'])->toBe(['urdu', 'arabic'])->and($player['views']['arabic'][0])->toStartWith('سأرسل الفاتورة غدا');
    $blade = (string) file_get_contents(resource_path('views/filament/infolists/transcript-player.blade.php'));
    expect($blade)->toContain('<button type="button" lang="ar" x-show="viewOffered(\'arabic\')"')
        ->toContain(":lang=\"view === 'original' ? d.language_code : ({urdu: 'ur', arabic: 'ar'}[view] || null)\"")
        ->not->toContain('", inherit;');
});
