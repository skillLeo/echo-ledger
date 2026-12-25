<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Screens\MeetingPack;
use App\Services\TranscriptExporter;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\SoundCheck;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The Arabic view (Madad): English and Urdu calls get an Arabic translation after the call, in Naskh and right to
 * left, while the flag gt_captions is on for the person whose call it is; off, everything is as before.
 */

/** A converter that writes "ع: " and the line's own words as its Arabic, and records the views it was asked for. */
function converterWithArabic(): object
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

function callForArabic(object $test, string $language = 'en'): Transcript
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
function arabicViewsFor(int $userId): void
{
    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, false, 0, [], [$userId], 'off');
}

function personOfCall(Transcript $transcript): User
{
    return User::query()->findOrFail(CaptureSession::query()->findOrFail($transcript->capture_session_id)->user_id);
}

/** The player of [$session] as its owner's console page has it. */
function arabicPlayer(object $test, CaptureSession $session): string
{
    $test->actingAs(User::query()->findOrFail($session->user_id), 'web');
    $html = Livewire::test(ViewCaptureSession::class, ['record' => $session->id])->html();
    $from = strpos($html, 'el-player');
    expect($from)->toBeInt();

    return substr($html, (int) $from);
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
});

it('changes nothing while the flag is off: the same views, no arabic key filled, and the AI asked exactly as before', function () {
    $fake = converterWithArabic();
    $english = callForArabic($this);
    $urdu = callForArabic($this, 'ur');

    expect(TranscriptViews::available($english))->toBe(['urdu'])
        ->and(TranscriptViews::available($urdu))->toBe(['roman', 'urdu', 'english'])
        ->and(TranscriptViews::choicesFor(personOfCall($english)))->not->toHaveKey('arabic');
    app(TranscriptViews::class)->make($english);
    $state = $this->getJson("/api/transcripts/{$english->id}/views")->assertOk()->json();
    expect($fake->asked)->toBe([['urdu']])->and($state['available'])->toBe(['urdu'])->and($state['arabic'])->toBeNull()
        // The instructions and the answer's shape of every request without the Arabic view are today's.
        ->and(ClaudeTranscriptConverter::system(['roman', 'urdu', 'english']))->not->toContain('"arabic"')
        ->and(ClaudeTranscriptConverter::schema(['urdu'])['properties']['lines']['items']['required'])->toBe(['index', 'roman', 'english', 'urdu', 'misheard'])
        ->and(ClaudeTranscriptConverter::schema(['urdu'])['properties']['lines']['items']['properties'])->not->toHaveKey('arabic');
});

it('offers Arabic last for English and Urdu calls of a person with the flag, and to nobody else', function () {
    $english = callForArabic($this);
    arabicViewsFor(personOfCall($english)->id);

    expect(TranscriptViews::available(callForArabic($this)))->toBe(['urdu', 'arabic'])
        ->and(TranscriptViews::available(callForArabic($this, 'ur')))->toBe(['roman', 'urdu', 'english', 'arabic'])
        // An Arabic call is not translated into Arabic; the other languages keep their English.
        ->and(TranscriptViews::available(callForArabic($this, 'ar')))->toBe(['english', 'urdu'])
        ->and(TranscriptViews::available(callForArabic($this, 'fr')))->toBe(['english'])
        ->and(TranscriptViews::choicesFor(personOfCall($english)))->toHaveKey('arabic');

    // Somebody else's call: no Arabic.
    [$other, $otherToken] = $this->enroll(platform: 'android');
    $this->asToken($otherToken);
    $this->device = $other;
    expect(TranscriptViews::available(callForArabic($this)))->toBe(['urdu']);
});

it('asks the AI for the Arabic view with its own instructions and field, and keeps it with the others', function () {
    $fake = converterWithArabic();
    $transcript = callForArabic($this);
    arabicViewsFor(personOfCall($transcript)->id);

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

it('marks an Arabic line whose amount is not what was said, and none whose amount is right', function () {
    $source = 'The budget is fifteen thousand riyals';
    expect(TranscriptViews::failures($source, ['arabic' => 'الميزانية خمسة عشر ألف ريال'], ['arabic'], 'en'))->toBe([])
        ->and(TranscriptViews::failures($source, ['arabic' => 'الميزانية 15,000 ريال'], ['arabic'], 'en'))->toBe([])
        ->and(TranscriptViews::failures($source, ['arabic' => 'الميزانية 50,000 ريال'], ['arabic'], 'en'))->toBe(['arabic'])
        ->and(TranscriptViews::failures('بجٹ پندرہ ہزار روپے ہے', ['arabic' => 'الميزانية 50,000 روبية'], ['arabic'], 'ur'))->toBe(['arabic']);

    // Wrong twice: the translation stays, with what to check beside it.
    [$text, $check] = TranscriptViews::checkedTranslation($source, ['الميزانية 50,000 ريال'], 'arabic', 'en');
    expect($text)->toBe('الميزانية 50,000 ريال')->and($check)->toHaveCount(1)
        ->and($check[0]['kind'])->toBe('amount')->and($check[0]['heard'])->toBe('fifteen thousand riyals');
});

it('shows the mark in the Arabic Word file, HTML file and shared page, the original\'s words in their own letters', function () {
    $transcript = callForArabic($this);
    arabicViewsFor(personOfCall($transcript)->id);
    $check = [['kind' => 'amount', 'heard' => 'fifteen thousand riyals', 'shown' => '50,000 ريال', 'at' => [10, 21]]];
    $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'kept' => [],
        'check' => ['arabic' => ['0' => $check]], 'urdu' => ['بجٹ', 'شکریہ'], 'arabic' => ['الميزانية 50,000 ريال', 'شكرا جزيلا']]]])->save();

    $html = (string) $this->get("/api/transcripts/{$transcript->id}/export?format=html&view=arabic")->assertOk()->getContent();
    expect($html)->toContain('<span class="text" lang="ar">الميزانية <span class="el-doubt">50,000 ريال</span> <bdi class="el-check-mark">[Check amount: <bdi dir="auto" lang="en">fifteen thousand riyals</bdi>]</bdi></span>');
    $link = $this->postJson("/api/sessions/{$transcript->capture_session_id}/shares", ['expires_in' => 3600, 'view' => 'arabic'])->assertCreated();
    expect((string) $this->get($link->json('url'))->assertOk()->getContent())->toContain('[Check amount: <bdi dir="auto" lang="en">fifteen thousand riyals</bdi>]');
    expect((string) $this->get("/api/transcripts/{$transcript->id}/export?format=txt&view=arabic")->assertOk()->getContent())->toContain("[Check amount: \u{2068}fifteen thousand riyals\u{2069}]");
});

it('takes a line for Arabic also with English names first, and never one that kept its Urdu words', function () {
    expect(TranscriptExporter::isArabicViewLine('Microsoft Teams Premium ثم الفاتورة'))->toBeTrue()
        ->and(TranscriptExporter::isArabicViewLine('میں کل انوائس بھیج دوں گا'))->toBeFalse()
        ->and(TranscriptExporter::isArabicViewLine('I will send it'))->toBeFalse();

    $transcript = callForArabic($this, 'ur');
    arabicViewsFor(personOfCall($transcript)->id);
    $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'kept' => ['arabic' => [1]],
        'arabic' => ['Microsoft Teams Premium Enterprise ثم الفاتورة', 'میں ٹھیک ہوں']]]])->save();
    $html = (string) $this->get("/api/transcripts/{$transcript->id}/export?format=html&view=arabic")->assertOk()->getContent();
    expect($html)->toContain('<span class="text" lang="ar">Microsoft Teams Premium Enterprise ثم الفاتورة</span>')->toContain('<span class="text">میں ٹھیک ہوں</span>');
    $pack = $this->get("/api/sessions/{$transcript->capture_session_id}/pack?format=html&view=arabic")->assertOk();
    // Both lines read right to left, also the one where Latin letters are the most.
    expect(substr_count($pack->streamedContent() ?: (string) $pack->getContent(), '<p class="line" dir="rtl">'))->toBe(2);
});

it('looks nobody up while the flag is off or on for everyone', function () {
    $transcript = callForArabic($this);
    $asked = function (callable $what): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $what();
        $n = count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'capture_sessions')));
        DB::disableQueryLog();

        return $n;
    };
    expect($asked(fn () => TranscriptViews::available($transcript)))->toBe(0);
    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, true, 0, [], [], 'everyone');
    expect($asked(fn () => expect(TranscriptViews::available($transcript))->toBe(['urdu', 'arabic'])))->toBe(0);
});

it('says nothing of a made Arabic view once the flag is off again, and keeps the others', function () {
    $transcript = callForArabic($this);
    arabicViewsFor(personOfCall($transcript)->id);
    $check = [['kind' => 'amount', 'heard' => 'fifteen', 'shown' => '50', 'at' => null]];
    $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript),
        'kept' => ['arabic' => [1], 'urdu' => [0]], 'check' => ['arabic' => ['0' => $check]], 'urdu' => ['بجٹ', 'شکریہ'], 'arabic' => ['الميزانية', 'شكرا']]]])->save();
    expect($this->getJson("/api/transcripts/{$transcript->id}/views")->json())->toMatchArray(['available' => ['urdu', 'arabic'], 'kept' => ['arabic' => [1], 'urdu' => [0]]]);

    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, false, 0, [], [], 'off');
    $answer = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk();
    expect($answer->json('available'))->toBe(['urdu'])->and($answer->json('arabic'))->toBeNull()->and($answer->json('urdu'))->toBe(['بجٹ', 'شکریہ'])
        ->and($answer->json('kept'))->toBe(['urdu' => [0]])->and($answer->getContent())->toContain('"check":{}');
});

it('lists Arabic only once it is made: views made before it was offered keep what they had', function () {
    converterWithArabic();
    $transcript = callForArabic($this);
    app(TranscriptViews::class)->make($transcript);
    arabicViewsFor(personOfCall($transcript)->id);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($state['status'])->toBe('ready')->and($state['available'])->toBe(['urdu'])->and($state['arabic'])->toBeNull();
});

it('exports the Arabic view to Word marked Arabic and right to left, and to HTML in Naskh', function () {
    converterWithArabic();
    $transcript = callForArabic($this);
    arabicViewsFor(personOfCall($transcript)->id);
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
    converterWithArabic();
    $transcript = callForArabic($this);
    arabicViewsFor(personOfCall($transcript)->id);
    app(TranscriptViews::class)->make($transcript);
    $session = CaptureSession::query()->findOrFail($transcript->capture_session_id);

    $link = $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600, 'view' => 'arabic'])->assertCreated();
    $page = (string) $this->get($link->json('url'))->assertOk()->getContent();
    expect($page)->toContain('<div class="card"  lang="ar" >')
        ->toContain('<p class="line" dir="rtl">')
        ->toContain('سأرسل الفاتورة غدا: Thank you very much')
        ->toContain('العربية view, written by AI from the transcript.')
        ->toContain('[lang="ar"] .line { font-family: "Noto Naskh Arabic", system-ui');
    // The same call shared in its own words is not set as Arabic.
    $own = $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600])->assertCreated();
    // (The style sheet names dir="rtl" for the pages in Urdu: what counts is that no element carries it.)
    $ownPage = (string) $this->get($own->json('url'))->assertOk()->getContent();
    expect($ownPage)->toContain('<p class="line" dir="auto">')->not->toContain('lang="ar" >')
        ->and((string) preg_replace('~<style\b.*?</style>~s', '', $ownPage))->toContain('<p class="line" dir="auto">')->not->toContain('dir="rtl"');

    $pack = $this->get("/api/sessions/{$session->id}/pack?format=html&view=arabic")->assertOk();
    $html = $pack->streamedContent() ?: (string) $pack->getContent();
    expect(in_array('arabic', MeetingPack::VIEWS, true))->toBeTrue()
        ->and($html)->toContain('@font-face{font-family:"Noto Naskh Arabic";src:url(data:font/woff2;base64,')
        ->not->toContain('@font-face{font-family:"EL Nastaliq"');

    $player = TranscriptPlayerEntry::payload($session);
    expect($player['views']['available'])->toBe(['urdu', 'arabic'])->and($player['views']['arabic'][0])->toStartWith('سأرسل الفاتورة غدا');
    $html = arabicPlayer($this, $session);
    expect($html)->toContain('<button type="button" lang="ar" x-show="viewOffered(\'arabic\')"')
        ->toContain(":lang=\"view === 'original' ? d.language_code : (view === 'urdu' ? 'ur' : view === 'arabic' ? 'ar' : null)\"")
        ->toContain("urdu: 'اردو', arabic: 'العربية'}[view]")
        ->not->toContain('", inherit;');

    // Off again, nothing of it is on the page.
    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, false, 0, [], [], 'off');
    expect(arabicPlayer($this, $session))->not->toContain("'arabic'")->not->toContain('arabic\u0022')->not->toContain('العربية')->not->toContain('<button type="button" lang="ar"')
        ->toContain(":lang=\"view === 'original' ? d.language_code : (view === 'urdu' ? 'ur' : null)\"");
});

it('asks the database nothing more for a page of the Library, and shows how far an Arabic view is while it is made', function () {
    // A request writes when its sign-in was last used, once a second: the clock stands still, so that no page has that write more.
    $this->freezeSecond();
    $transcript = callForArabic($this);
    $questions = function (): array {
        app()->forgetInstance(InterfaceFlags::class);
        $this->asToken($this->token);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/library?limit=30')->assertOk();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $questions(); // the first page of a process asks more
    $off = $questions();
    arabicViewsFor(personOfCall($transcript)->id);
    $questions(); // the first page after a flag was changed reads the flags again
    expect($questions())->toBe($off);

    $transcript->forceFill(['meta' => ['views' => ['status' => 'making', 'started_at' => now()->toAtomString(), 'touched_at' => now()->toAtomString(), 'lines_done' => 1, 'lines_total' => 2]]])->save();
    $progress = ['done' => 1, 'total' => 2];
    expect(TranscriptViews::rowSummary($transcript->fresh())['progress'])->toBe(['urdu' => $progress, 'arabic' => $progress]);
    app(InterfaceFlags::class)->set(TranscriptViews::ARABIC_FLAG, false, 0, [], [], 'off');
    expect(TranscriptViews::rowSummary($transcript->fresh())['progress'])->toBe(['urdu' => $progress]);
});
