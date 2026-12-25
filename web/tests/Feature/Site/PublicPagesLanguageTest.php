<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Http\Middleware\VisitorLanguage;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Views\TranscriptViews;
use App\Support\Brand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The public pages of a link, in the visitor's language (VisitorLanguage: ?lang=, its cookie, else the browser's
 * Accept-Language), or a signed-in person's own (AccountLanguage), as the sign-in page and the request message page:
 * a share link's pages (/s/, /p/: the recording, the project, the password, sign-in, email check and refusal) and a
 * request link's files page (/r/ while request_messages is off). Urdu reads right to left with every word in Urdu;
 * English stays word for word as it was.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->owner = User::query()->findOrFail($this->device->user_id);
    $this->project = Client::factory()->create(['user_id' => $this->owner->id, 'name' => 'قریشی ٹیکسٹائل']);
    $this->call = publicLangRecording($this, 'قیمت پر بات', ['client_id' => $this->project->id, 'started_at' => Carbon::parse('2026-10-24 09:00:00'), 'duration_ms' => 3_725_000]);
    publicLangRecording($this, 'مارچ کی کھیپ', ['client_id' => $this->project->id, 'started_at' => Carbon::parse('2026-10-20 15:30:00')]);
    $final = $this->call->finalTranscript()->firstOrFail();
    $final->update(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($final), 'roman' => ['Qeemat theek hai', 'Theek hai, kal bhej dein']]]]);
    $this->shares = app(ShareLinks::class);
});

/** A finished recording of the owner's, with audio and an Urdu transcript of two named speakers. */
function publicLangRecording(object $test, string $title, array $state = [], bool $transcript = true): CaptureSession
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(3000), ['title' => $title, 'status' => SessionStatus::Completed,
        'speaker_names' => ['Me' => 'علی', 'Client' => 'سارہ'], ...$state]);
    if ($transcript) {
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'قیمت ٹھیک ہے'],
                ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1_000, 'end_ms' => 2_500, 'text' => 'ٹھیک ہے، کل بھیج دیں']]]);
    }

    return $session;
}

/** A link's path, made as the Share dialog makes it. */
function publicLangShare(object $test, CaptureSession|Client $target, array $options = []): string
{
    ['url' => $url] = $test->shares->make($target, ['audience' => 'public', 'include_audio' => false, 'allow_download' => false, 'expires_at' => null, ...$options], 'علی');

    return (string) parse_url($url, PHP_URL_PATH);
}

/** A request from a browser without an account that reads [$language] (or a signed-in person's, with [$as]). */
function publicLangOpen(object $test, string $path, string $language, ?User $as = null, string $method = 'get', array $data = []): TestResponse
{
    app('auth')->forgetGuards();
    if ($as !== null) {
        $test->actingAs($as, 'web');
    }
    $response = $test->withHeaders(['Authorization' => '', 'Accept-Language' => $language])->{$method}($path, $data);
    app()->setLocale('en');

    return $response;
}

/** The page's <html lang> and dir. */
function publicLangTag(TestResponse $page): array
{
    preg_match('/<html lang="([^"]+)" dir="([^"]+)"/', (string) $page->getContent(), $tag);

    return [$tag[1] ?? null, $tag[2] ?? null];
}

/** The words a person reads on the page, one space apart: its text without the scripts, the styles and the transcript's lines. */
function publicLangText(TestResponse $page): string
{
    $html = (string) preg_replace(['#<script\b.*?</script>#s', '#<style\b.*?</style>#s', '#<p class="line".*?</p>#s'], ' ', (string) $page->getContent());

    return trim((string) preg_replace('/[ \t\r\n]+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
}

/**
 * The Latin-letter words left in Urdu once the names that stay in Latin letters are taken out: the product, the
 * file types, AI, MB, JavaScript, the time zone and [$names] (an email). Nothing else should be left.
 *
 * @param  list<string>  $names
 * @return list<string>
 */
function publicLangEnglish(string $text, array $names = []): array
{
    $zone = Carbon::now(app(SettingsRepository::class)->displayTimezone())->format('T');
    $kept = [Brand::name(), 'JavaScript', 'Opus', 'Ogg', 'MP3', 'M4A', 'AAC', 'WAV', 'MP4', 'WebM', 'PDF', 'PNG', 'JPG', 'WebP', 'AI', 'MB', $zone, ...$names];
    $left = (string) preg_replace('/:[a-z]+/', ' ', str_replace($kept, ' ', $text));
    preg_match_all('/[A-Za-z]{2,}/', $left, $m);

    return array_values(array_unique($m[0]));
}

/** The words the request page's script shows (its data-words), as they reach the browser. */
function publicLangWords(TestResponse $page): array
{
    expect(preg_match('/id="request" data-config=\'[^\']*\' data-words=\'([^\']*)\'/', (string) $page->getContent(), $m))->toBe(1);

    return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
}

function publicLangRequestPath(object $test, array $body = []): string
{
    // The files page: the link's page while request_messages is off for its maker (today's live page).
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    $url = $test->asToken($test->token)->postJson('/api/request-links', ['title' => 'اپنی فائلیں بھیجیں', 'max_files' => 3, 'max_mb' => 10, ...$body])
        ->assertCreated()->json('data.url');

    return (string) parse_url($url, PHP_URL_PATH);
}

const PUBLIC_LANG_FSI = "\u{2068}";
const PUBLIC_LANG_PDI = "\u{2069}";

describe('a request link\'s files page', function () {
    it('reads in Urdu, right to left, with every word of the page and of its script in Urdu', function () {
        $path = publicLangRequestPath($this, ['client_id' => $this->project->id, 'expires_at' => '2027-01-03T12:00:00Z']);

        $page = publicLangOpen($this, $path, 'ur-PK,ur;q=0.9,en;q=0.5')->assertOk();
        $text = publicLangText($page);
        $brand = PUBLIC_LANG_FSI.Brand::name().PUBLIC_LANG_PDI;
        expect(publicLangTag($page))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('زیادہ سے زیادہ '.PUBLIC_LANG_FSI.'3'.PUBLIC_LANG_PDI.' فائلیں، ہر ایک '.PUBLIC_LANG_FSI.'10 MB'.PUBLIC_LANG_PDI.' تک۔')
            ->toContain('3 جنوری 2027')->toContain('تک کھلا ہے۔')
            ->toContain('آواز اور ویڈیو کی فائلیں (Opus, Ogg, MP3, M4A, AAC, WAV, MP4, WebM)، PDF، ورڈ، متن اور تصویریں (PNG, JPG, WebP)۔')
            ->toContain('یہ سیدھی اُسی شخص کو جاتی ہیں جس نے آپ کو یہ لنک بھیجا ہے۔')
            ->toContain('فائلیں چنیں')->toContain('یا انہیں یہاں چھوڑیں')->toContain('فائلیں بھیجنے کے لیے JavaScript ضروری ہے۔')
            ->toContain($brand.' میں کھولیں')->toContain($brand.' کے ذریعے بھیجا گیا')
            ->not->toContain('Up to')->not->toContain('Choose files')->not->toContain('drop them')->not->toContain('Open in')->not->toContain('Sent with')
            ->and(publicLangEnglish($text))->toBe([])
            ->and($page->headers->get('Vary'))->toContain('Accept-Language');

        // What the script says while it sends, and when a file is refused, comes from the page: in Urdu too.
        $words = publicLangWords($page);
        expect($words)->toMatchArray([
            'preparing' => 'تیاری ہو رہی ہے…', 'sending' => 'بھیجا جا رہا ہے… :percent', 'finishing' => 'مکمل ہو رہا ہے…', 'waiting' => 'انتظار میں…',
            'sent' => 'بھیجا گیا', 'offline' => 'کنکشن ٹوٹ گیا۔ دوبارہ کوشش کریں۔', 'failed' => 'فائل نہیں لی گئی۔',
            'tooMany' => 'یہ لنک زیادہ سے زیادہ '.PUBLIC_LANG_FSI.'3'.PUBLIC_LANG_PDI.' فائلیں لیتا ہے۔',
        ]);
        foreach ($words as $key => $word) {
            expect(publicLangEnglish($word))->toBe([], "the script's {$key} words")->and($word)->toMatch('/\p{Arabic}/u');
        }

        // A refused file is said in these words, never in the server's English (the Node test below).
        expect((string) $page->getContent())->toContain('root.ElRequestFilesCore = core;')->toContain('window.ElRequestFilesCore.refusal(res, w,')
            ->not->toContain('json.message');

        // Without a project it takes sound and video only, and says so in Urdu.
        $plain = publicLangText(publicLangOpen($this, publicLangRequestPath($this), 'ur')->assertOk());
        expect($plain)->toContain('آواز اور ویڈیو کی فائلیں (Opus, Ogg, MP3, M4A, AAC, WAV, MP4, WebM)۔')->not->toContain('PDF')
            ->and(publicLangEnglish($plain))->toBe([]);
    });

    it('stays word for word in English for an English browser', function () {
        $path = publicLangRequestPath($this, ['client_id' => $this->project->id, 'expires_at' => '2027-01-03T12:00:00Z']);

        $page = publicLangOpen($this, $path, 'en-GB,en;q=0.9')->assertOk();
        $html = (string) $page->getContent();
        expect(publicLangTag($page))->toBe(['en', 'ltr'])
            ->and(publicLangText($page))->toContain('Up to 3 files, 10 MB each.')->toContain('Open until 3 Jan 2027, 12:00 UTC.')
            ->toContain('Sound and video files (Opus, Ogg, MP3, M4A, AAC, WAV, MP4, WebM), PDF, Word, text and images (PNG, JPG, WebP).')
            ->toContain('They go straight to the person who sent you this link.')
            ->toContain('Choose files')->toContain('or drop them here')->toContain('Sending files needs JavaScript.')
            ->toContain('Open in '.Brand::name())->toContain('Sent with '.Brand::name())
            ->and($html)->not->toContain('فائلیں چنیں')->not->toContain('یا انہیں یہاں چھوڑیں')->not->toContain('کے ذریعے بھیجا گیا')
            ->not->toContain(PUBLIC_LANG_FSI)->not->toContain(PUBLIC_LANG_PDI);
        expect(publicLangWords($page))->toBe([
            'notTaken' => 'This type of file is not taken here.', 'onlySound' => 'Only sound and video files are taken here.',
            'empty' => 'This file is empty.', 'tooLarge' => 'Larger than :size.', 'documentTooLarge' => 'Documents and images can be at most :size.',
            'tooMany' => 'This link takes at most 3 files.', 'waiting' => 'Waiting…', 'preparing' => 'Preparing…', 'sending' => 'Sending… :percent',
            'finishing' => 'Finishing…', 'sent' => 'Sent', 'offline' => 'The connection was lost. Try again.',
            'storageFull' => 'This link cannot take more files right now.',
            'serverTrouble' => 'The server could not finish this file now. Choose it again in a while to go on.',
            'rateLimited' => 'Too many files from here for now. Try again in a while.', 'gone' => 'This link is no longer available.',
            'alreadySent' => 'This file was already sent.', 'damaged' => 'The file did not arrive intact. Choose it again.',
            'failed' => 'The file was not taken.',
        ]);
        // A browser that asks for no language reads English too.
        expect(publicLangTag(publicLangOpen($this, $path, '')->assertOk()))->toBe(['en', 'ltr']);
    });

    it('says a refused file in the page\'s own words, as the Node test checks', function () {
        $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/request-files-core.test.mjs']);
        expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
    })->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');
});

describe('a share link\'s pages', function () {
    it('read a shared recording in Urdu: its day, length, expiry, download, view, back link and footer', function () {
        $path = publicLangShare($this, $this->call, ['include_audio' => true, 'allow_download' => true, 'expires_at' => Carbon::parse('2026-12-31 18:00:00'), 'view' => 'roman']);
        $this->travelTo(Carbon::parse('2026-12-25 10:00:00'));

        $page = publicLangOpen($this, $path, 'ur')->assertOk();
        $text = publicLangText($page);
        $brand = PUBLIC_LANG_FSI.Brand::name().PUBLIC_LANG_PDI;
        expect(publicLangTag($page))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('24 اکتوبر 2026، 09:00 UTC')->toContain('1:02:05')
            ->toContain('لنک کی میعاد '.PUBLIC_LANG_FSI.'31 دسمبر 2026، 18:00 UTC'.PUBLIC_LANG_PDI.' تک ہے')
            ->toContain('آڈیو اور ٹرانسکرپٹ ڈاؤن لوڈ کریں')
            ->toContain(PUBLIC_LANG_FSI.'رومن اردو'.PUBLIC_LANG_PDI.' ویو، جسے AI نے ٹرانسکرپٹ سے لکھا ہے۔ اصل ٹرانسکرپٹ میں کوئی تبدیلی نہیں ہوئی۔')
            ->toContain($brand.' میں کھولیں')->toContain($brand.' کے ذریعے شیئر کیا گیا · صرف دیکھنے کے لیے')
            ->not->toContain('Oct')->not->toContain('link expires')->not->toContain('Download')->not->toContain('view only')
            ->and(publicLangEnglish($text))->toBe([])
            // Each fact is isolated, so the time zone stays with its time and not with the length after it.
            ->and((string) $page->getContent())->toContain('<bdi>24 اکتوبر 2026، 09:00 UTC</bdi>')->toContain('<bdi>1:02:05</bdi>')
            ->toContain('<audio controls')->toContain('Qeemat theek hai')
            // The time, the name and the words stand apart: Urdu letters that touch join, and a copied line needs its spaces.
            ->toMatch('#</span> <span class="who [^"]+">[^<]+</span> <span>Qeemat theek hai#')
            ->and($page->headers->get('Vary'))->toContain('Accept-Language');
        // The preview a chat app shows reads in the visitor's language too.
        expect((string) $page->getContent())->toContain('<meta property="og:title" content="'.$brand.' پر شیئر کیا گیا">')
            ->toContain('<meta name="description" content="کسی نے '.$brand.' پر یہ لنک آپ کے ساتھ شیئر کیا ہے۔">');

        // A recording opened from a project's link points back to it, the way Urdu reads.
        $project = publicLangShare($this, $this->project);
        $opened = publicLangText(publicLangOpen($this, $project.'/'.$this->call->id, 'ur')->assertOk());
        expect($opened)->toContain('→ تمام ریکارڈنگز')->not->toContain('←')->not->toContain('All recordings')
            ->and(publicLangEnglish($opened))->toBe([]);

        // ?lang= picks Urdu for a browser that asks for English, and keeps it for the visitor's next pages.
        $picked = publicLangOpen($this, $path.'?lang=ur', 'en')->assertOk()->assertCookie(VisitorLanguage::COOKIE, 'ur');
        expect(publicLangTag($picked))->toBe(['ur', 'rtl']);
    });

    it('say in Urdu that a transcript is not ready yet, or that nothing was said', function () {
        $waiting = publicLangRecording($this, 'انٹرویو', transcript: false);
        $silent = publicLangRecording($this, 'خاموش کال', transcript: false);
        $silent->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => '', 'segments' => []]);

        $notReady = publicLangText(publicLangOpen($this, publicLangShare($this, $waiting), 'ur')->assertOk());
        expect($notReady)->toContain('ٹرانسکرپٹ ابھی تیار نہیں ہے۔ یہ لنک بعد میں دوبارہ کھولیں۔')->and(publicLangEnglish($notReady))->toBe([]);
        $nothing = publicLangText(publicLangOpen($this, publicLangShare($this, $silent), 'ur')->assertOk());
        expect($nothing)->toContain('اس ریکارڈنگ میں کوئی بولی گئی بات نہیں ملی۔')->and(publicLangEnglish($nothing))->toBe([]);
    });

    it('say in Urdu that a link is no longer there, for a recording\'s link and a project\'s alike', function () {
        foreach (['/s/', '/p/'] as $kind) {
            $gone = publicLangOpen($this, $kind.str_repeat('x', 43), 'ur')->assertNotFound();
            $text = publicLangText($gone);
            expect(publicLangTag($gone))->toBe(['ur', 'rtl'])
                ->and($text)->toContain('یہ لنک اب دستیاب نہیں')->toContain('کے ذریعے شیئر کیا گیا · صرف دیکھنے کے لیے')
                ->and(publicLangEnglish($text))->toBe([]);
        }
        expect(publicLangText(publicLangOpen($this, '/p/'.str_repeat('x', 43), 'en')->assertNotFound()))
            ->toContain('This link is no longer available')->toContain('Shared with '.Brand::name().' · view only');
    });

    it('read a shared project in Urdu: how many recordings, the expiry, each one\'s day, and an empty project', function () {
        $path = publicLangShare($this, $this->project, ['expires_at' => Carbon::parse('2026-12-31 18:00:00')]);
        $this->travelTo(Carbon::parse('2026-12-25 10:00:00'));

        $page = publicLangOpen($this, $path, 'ur')->assertOk();
        $text = publicLangText($page);
        expect(publicLangTag($page))->toBe(['ur', 'rtl'])
            ->and($text)->toContain(PUBLIC_LANG_FSI.'2'.PUBLIC_LANG_PDI.' ریکارڈنگز')->toContain('لنک کی میعاد '.PUBLIC_LANG_FSI.'31 دسمبر 2026، 18:00 UTC'.PUBLIC_LANG_PDI.' تک ہے')
            ->toContain('24 اکتوبر 2026، 09:00')->toContain('20 اکتوبر 2026، 15:30')
            ->not->toContain('recordings')->not->toContain('Oct')
            ->and(publicLangEnglish($text))->toBe([])
            ->and($page->headers->get('Vary'))->toContain('Accept-Language');

        $empty = publicLangText(publicLangOpen($this, publicLangShare($this, Client::factory()->create(['user_id' => $this->owner->id, 'name' => 'نیا پروجیکٹ'])), 'ur')->assertOk());
        expect($empty)->toContain('اس پروجیکٹ میں ابھی کوئی ریکارڈنگ نہیں ہے۔')->toContain(PUBLIC_LANG_FSI.'0'.PUBLIC_LANG_PDI.' ریکارڈنگز')
            ->and(publicLangEnglish($empty))->toBe([]);
    });

    it('start a name where the page starts, whatever letters it is in', function () {
        $page = (string) publicLangOpen($this, publicLangShare($this, $this->project), 'ur')->assertOk()->getContent();
        expect($page)->toContain('<h1 dir="auto">')
            ->toMatch('#<a href="[^"]+" dir="auto">#')
            ->toContain('[dir="rtl"] h1[dir="auto"], [dir="rtl"] .list a[dir="auto"] { text-align: right; }')
            ->toContain('h1[dir="auto"], .list a[dir="auto"] { display: block; text-align: left; }');
    });

    it('ask for a password in Urdu, and say in Urdu that one is wrong', function () {
        $recording = publicLangShare($this, $this->call, ['audience' => 'password', 'password' => 'kholo-123']);
        $project = publicLangShare($this, $this->project, ['audience' => 'password', 'password' => 'kholo-123']);

        $page = publicLangOpen($this, $recording, 'ur')->assertOk();
        $text = publicLangText($page);
        expect(publicLangTag($page))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('پاس ورڈ درکار ہے')->toContain('یہ ٹرانسکرپٹ پاس ورڈ سے محفوظ ہے')
            ->toContain('اسے پڑھنے کے لیے وہ پاس ورڈ لکھیں جو آپ کو دیا گیا ہے۔')->toContain('پاس ورڈ')->toContain('ٹرانسکرپٹ کھولیں')
            ->not->toContain('قیمت پر بات')
            ->and(publicLangEnglish($text))->toBe([]);

        $wrong = publicLangText(publicLangOpen($this, $recording, 'ur', method: 'post', data: ['password' => 'galat'])->assertStatus(422));
        expect($wrong)->toContain('یہ پاس ورڈ درست نہیں ہے۔')->and(publicLangEnglish($wrong))->toBe([]);

        $projectText = publicLangText(publicLangOpen($this, $project, 'ur')->assertOk());
        expect($projectText)->toContain('یہ ریکارڈنگز پاس ورڈ سے محفوظ ہیں')->toContain('انہیں دیکھنے کے لیے وہ پاس ورڈ لکھیں جو آپ کو دیا گیا ہے۔')
            ->toContain('ریکارڈنگز کھولیں')->and(publicLangEnglish($projectText))->toBe([]);
    });

    it('ask a visitor to sign in in Urdu, and tell a signed-in person in their own language', function () {
        $path = publicLangShare($this, $this->call, ['audience' => 'people', 'people' => ['ana@example.com']]);
        $brand = PUBLIC_LANG_FSI.Brand::name().PUBLIC_LANG_PDI;

        $signIn = publicLangOpen($this, $path, 'ur')->assertOk();
        $text = publicLangText($signIn);
        expect(publicLangTag($signIn))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('یہ لنک کھولنے کے لیے سائن اِن کریں')
            ->toContain('یہ مخصوص لوگوں کے ساتھ شیئر کیا گیا ہے۔ جس ای میل کے ساتھ یہ شیئر ہوا، اسی سے '.$brand.' میں سائن اِن کریں، تو یہ کھل جائے گا۔')
            ->toContain('سائن اِن')
            ->and(publicLangEnglish($text))->toBe([]);

        // Signed in, the account's language decides, whatever the browser asks for.
        $omar = User::factory()->create(['email' => 'omar@example.com']);
        $omar->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $refused = publicLangOpen($this, $path, 'en', $omar)->assertForbidden();
        $text = publicLangText($refused);
        expect(publicLangTag($refused))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('آپ کے ساتھ شیئر نہیں کیا گیا')->toContain('یہ لنک آپ کے ساتھ شیئر نہیں کیا گیا')
            ->toContain('آپ '.PUBLIC_LANG_FSI.'omar@example.com'.PUBLIC_LANG_PDI.' سے سائن اِن ہیں، جو اُن لوگوں میں شامل نہیں جن کے ساتھ یہ شیئر کیا گیا۔')
            ->and(publicLangEnglish($text, ['omar@example.com']))->toBe([]);

        $ana = User::factory()->unverified()->create(['email' => 'ana@example.com']);
        $ana->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $confirm = publicLangOpen($this, $path, 'en', $ana)->assertForbidden();
        $text = publicLangText($confirm);
        expect(publicLangTag($confirm))->toBe(['ur', 'rtl'])
            ->and($text)->toContain('یہ لنک کھولنے کے لیے اپنی ای میل کی تصدیق کریں')
            ->toContain('یہ '.PUBLIC_LANG_FSI.'ana@example.com'.PUBLIC_LANG_PDI.' کے ساتھ شیئر کیا گیا ہے۔ کھلنے سے پہلے تصدیق کریں کہ یہ ایڈریس آپ کا ہے: '.$brand.' اس پر ایک لنک بھیجتا ہے')
            ->toContain('مجھے لنک بھیجیں')
            ->and(publicLangEnglish($text, ['ana@example.com']))->toBe([]);

        // An English account reads English even from an Urdu browser.
        $sara = User::factory()->create(['email' => 'sara@example.com']);
        expect(publicLangTag(publicLangOpen($this, $path, 'ur', $sara)->assertForbidden()))->toBe(['en', 'ltr']);
    });

    it('stay word for word in English for an English browser', function () {
        $zone = app(SettingsRepository::class)->displayTimezone();
        $expires = Carbon::parse('2026-12-31 18:00:00');
        $recording = publicLangShare($this, $this->call, ['include_audio' => true, 'allow_download' => true, 'expires_at' => $expires, 'view' => 'roman']);
        $project = publicLangShare($this, $this->project, ['expires_at' => $expires]);
        $locked = publicLangShare($this, $this->call, ['audience' => 'password', 'password' => 'kholo-123']);
        $people = publicLangShare($this, $this->call, ['audience' => 'people', 'people' => ['ana@example.com']]);
        $this->travelTo(Carbon::parse('2026-12-25 10:00:00'));
        $urdu = ['ڈاؤن لوڈ کریں', 'لنک کی میعاد', 'ریکارڈنگز', 'میں کھولیں', 'شیئر کیا گیا', 'صرف دیکھنے کے لیے', 'ویو، جسے', 'پاس ورڈ', 'سائن اِن', 'اکتوبر', 'دسمبر'];
        $english = function (TestResponse $page) use ($urdu): string {
            $html = (string) $page->getContent();
            expect(publicLangTag($page))->toBe(['en', 'ltr'])->and($html)->not->toContain(PUBLIC_LANG_FSI)->not->toContain(PUBLIC_LANG_PDI);
            foreach ($urdu as $words) {
                expect($html)->not->toContain($words);
            }

            return publicLangText($page);
        };

        expect($english(publicLangOpen($this, $recording, 'en')->assertOk()))
            ->toContain($this->call->started_at->copy()->setTimezone($zone)->format('j M Y, H:i T').' · 1:02:05 · link expires '.$expires->copy()->setTimezone($zone)->format('j M Y, H:i T'))
            ->toContain('Download audio and transcript')->toContain('Roman Urdu view, written by AI from the transcript. The transcript itself is unchanged.')
            ->toContain('Open in '.Brand::name())->toContain('Shared with '.Brand::name().' · view only');
        expect($english(publicLangOpen($this, $project.'/'.$this->call->id, 'en')->assertOk()))->toContain('← All recordings');
        expect($english(publicLangOpen($this, $project, 'en')->assertOk()))
            ->toContain('2 recordings')->toContain('link expires '.$expires->copy()->setTimezone($zone)->format('j M Y, H:i T'))
            ->toContain($this->call->started_at->copy()->setTimezone($zone)->format('j M Y, H:i'));
        expect($english(publicLangOpen($this, $locked, 'en')->assertOk()))
            ->toContain('Password needed')->toContain('This transcript is protected')->toContain('Enter the password you were given to read it.')
            ->toContain('Password')->toContain('Open transcript');
        expect($english(publicLangOpen($this, $locked, 'en', method: 'post', data: ['password' => 'galat'])->assertStatus(422)))->toContain('That password is not right.');
        expect($english(publicLangOpen($this, $people, 'en')->assertOk()))
            ->toContain('Sign in to open this link')
            ->toContain('It was shared with named people. Sign in to '.Brand::name().' with the email it was shared with, and it opens.');
        expect($english(publicLangOpen($this, $people, 'ur', User::factory()->create(['email' => 'omar@example.com']))->assertForbidden()))
            ->toContain('This link was not shared with you')
            ->toContain('You are signed in as omar@example.com, which is not one of the people it was shared with. Ask the person who shared it to add this email, or sign in with the one they used.');
        expect($english(publicLangOpen($this, $people, 'ur', User::factory()->unverified()->create(['email' => 'ana@example.com']))->assertForbidden()))
            ->toContain('Confirm your email to open this link')
            ->toContain('It was shared with ana@example.com. Before it opens, show that this address is yours: '.Brand::name().' sends a link to it, and opening that link brings you back here.')
            ->toContain('Send me the link');
    });
});
