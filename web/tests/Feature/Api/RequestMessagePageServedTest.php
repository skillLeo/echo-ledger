<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use App\Models\RequestLink;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): while request_messages is on for a link's maker, GET /r/{token}
 * shows the page as a message (share/request-message.blade.php) with the link's own limits. Only that page may use
 * the microphone and the screen of this site, and load Turnstile's script and frame while Turnstile is set.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', [
        'message_max_chars' => 5000, 'voice_note_max_minutes' => 3, 'name_required' => true,
    ])->assertCreated()->json('data.url'), PHP_URL_PATH);
    app('auth')->forgetGuards();
});

function servedOpen(object $test): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => ''])->get($test->path)->assertOk();
}

/** The page's settings for its scripts (the root's data-config). */
function servedConfig(TestResponse $page): array
{
    expect(preg_match('/<div class="card[^"]*" id="request" data-config=\'([^\']*)\'/', (string) $page->getContent(), $m))->toBe(1);

    return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
}

function servedMessagesOn(object $test): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$test->device->user_id]);
}

it('shows the page as a message with the link\'s own limits while the flag is on for its maker', function () {
    servedMessagesOn($this);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, '']));

    $page = servedOpen($this)->assertSee('rq-voice-part', false);
    expect(servedConfig($page))->toMatchArray([
        'store' => url($this->path.'/files'), 'messageMaxChars' => 5000, 'voiceMaxSeconds' => 180, 'nameRequired' => true,
        'emailRequired' => false, 'voiceNotes' => true, 'turnstileSiteKey' => null,
    ])->and(servedConfig($page)['documents'])->toContain('pdf', 'docx', 'png');
});

it('hides voice notes while the server cannot read their length', function () {
    servedMessagesOn($this);
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });

    expect(servedConfig(servedOpen($this))['voiceNotes'])->toBeFalse();
});

it('lets only the message page use this site\'s microphone and screen, with the strict script policy', function () {
    $plain = servedOpen($this);
    expect(servedConfig($plain))->not->toHaveKey('messageMaxChars')
        ->and($plain->headers->get('Permissions-Policy'))->toBe(SecurityHeaders::PERMISSIONS_POLICY);

    servedMessagesOn($this);
    $page = servedOpen($this);
    $csp = (string) $page->headers->get('Content-Security-Policy');
    expect($page->headers->get('Permissions-Policy'))->toBe(SecurityHeaders::MESSAGE_PAGE_POLICY)
        ->toContain('microphone=(self)')->toContain('display-capture=(self)')->toContain('camera=()')
        ->and($csp)->toContain("script-src 'self' 'nonce-")->not->toContain('unsafe-inline\' \'unsafe-eval')
        ->not->toContain('challenges.cloudflare.com');

    $this->get('/r/'.str_repeat('A', 43))->assertNotFound()->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS_POLICY);
});

it('loads Turnstile\'s script and frame on the message page only while Turnstile is set', function () {
    app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAA-site');
    app(CredentialVault::class)->put('turnstile', 'secret_key', '0x4AAAA-secret');
    expect((string) servedOpen($this)->headers->get('Content-Security-Policy'))->not->toContain('challenges.cloudflare.com');

    servedMessagesOn($this);
    $page = servedOpen($this);
    $csp = (string) $page->headers->get('Content-Security-Policy');
    expect(servedConfig($page)['turnstileSiteKey'])->toBe('0x4AAAA-site')
        ->and($csp)->toMatch("/script-src 'self' 'nonce-[^']+' https:\\/\\/challenges\\.cloudflare\\.com; frame-src https:\\/\\/challenges\\.cloudflare\\.com;/");

    app(SettingsRepository::class)->set('signup.turnstile', false);
    expect((string) servedOpen($this)->headers->get('Content-Security-Policy'))->not->toContain('challenges.cloudflare.com');
});

/** The page for a browser asking for [$language], as its html tag, its words for the scripts and its text. */
function servedIn(object $test, string $language, ?string $path = null, int $status = 200): array
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', 'Accept-Language' => $language])->get($path ?? $test->path)->assertStatus($status);
    $html = (string) $page->getContent();
    app()->setLocale('en');
    preg_match('/<html lang="([^"]+)" dir="([^"]+)"/', $html, $tag);
    $words = preg_match('/data-words=\'([^\']*)\'/', $html, $m) === 1 ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR) : null;

    return [$tag[1] ?? null, $tag[2] ?? null, $words, html_entity_decode(strip_tags($html))];
}

it('reads the message page and the files page in the visitor\'s language, English browsers as before', function () {
    servedMessagesOn($this);
    [$lang, $dir, $words] = servedIn($this, 'ur-PK,ur;q=0.9');
    expect([$lang, $dir])->toBe(['ur', 'rtl'])->and($words['steps']['alreadySent'])->toBe('یہ پیغام پہلے ہی بھیجا جا چکا ہے۔')
        ->and($words['steps']['gone'])->toBe('یہ لنک اب دستیاب نہیں۔');
    [$lang, $dir, $words] = servedIn($this, 'en-GB,en;q=0.9');
    expect([$lang, $dir])->toBe(['en', 'ltr'])->and($words['steps']['alreadySent'])->toBe('This message was already sent.');

    // The files page (the flag off) reads in the visitor's language too (tests/Feature/Site/PublicPagesLanguageTest.php).
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    expect(array_slice(servedIn($this, 'ur'), 0, 2))->toBe(['ur', 'rtl'])
        ->and(array_slice(servedIn($this, 'en-GB,en;q=0.9'), 0, 2))->toBe(['en', 'ltr']);
});

it('writes the message page\'s closing date and its file types as Urdu reads them', function () {
    // Before the 5 March 2027 on which the link ends below.
    $this->travelTo(Carbon::parse('2027-02-20 10:00:00', 'UTC'));
    servedMessagesOn($this);
    RequestLink::acrossPeople()->sole()->update(['expires_at' => Carbon::parse('2027-03-05 06:00', 'UTC')]);
    expect(servedIn($this, 'ur')[3])->toContain('مارچ 2027')->not->toMatch('/\bMar\b/')
        ->toContain('PDF، ورڈ')->not->toContain('PDF، Word');
    expect(servedIn($this, 'en')[3])->toContain('5 Mar 2027')->toContain('PDF, Word');
});

it('says a link is gone in the visitor\'s language', function () {
    [$lang, $dir, , $text] = servedIn($this, 'ur', '/r/'.str_repeat('x', 40), 404);
    expect([$lang, $dir])->toBe(['ur', 'rtl'])->and($text)->toContain('یہ لنک اب دستیاب نہیں')->not->toContain('no longer available');
    expect(servedIn($this, 'en', '/r/'.str_repeat('x', 40), 404)[3])->toContain('This link is no longer available');
});
