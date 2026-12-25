<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Mail\LoginAlertMail;
use App\Models\KnownBrowser;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\WebSessions;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/account_helpers.php';

/*
 * A browser's name in the reader's language (BW-74): "Edge on Windows" and "A browser" were English sentences on the
 * Urdu Security page and in the Urdu sign-in and security emails. The browser and system names stay as they are; "on"
 * and "A browser" are the reader's. What is kept (known_browsers.label) and what the apps read from the API stay
 * English, as all API answers do.
 */

const URDU_NAMES_EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0';
const URDU_NAMES_SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/18.0 Safari/605.1.15';

function urduNamesUser(string $language): User
{
    $user = Fx::user();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();

    return $user->fresh();
}

function urduNamesSession(User $user, string $id, string $agent): void
{
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '203.0.113.5', 'user_agent' => $agent, 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);
}

it('names a browser in English as before', function (string $agent, string $name) {
    expect(WebSessions::describe($agent))->toBe($name)
        ->and(WebSessions::describe($agent, 'en'))->toBe($name);
})->with([
    'Edge on Windows' => [URDU_NAMES_EDGE, 'Edge on Windows'],
    'Safari on macOS' => [URDU_NAMES_SAFARI, 'Safari on macOS'],
    'a browser it does not know, on Linux' => ['Mozilla/5.0 (X11; Linux x86_64) Lynx', 'A browser on Linux'],
    'no system either' => ['curl/8.4', 'A browser'],
]);

it('names a browser in Urdu: "on" and "A browser" in Urdu, the names as they are', function () {
    $edge = WebSessions::describe(URDU_NAMES_EDGE, 'ur');
    $unknown = WebSessions::describe('Mozilla/5.0 (X11; Linux x86_64) Lynx', 'ur');

    expect($edge)->toBe(__(':browser on :os', ['browser' => 'Edge', 'os' => 'Windows'], 'ur'))
        ->toContain('Edge')->toContain('Windows')->toContain('پر')->not->toContain(' on ')
        ->and(WebSessions::describe('curl/8.4', 'ur'))->toBe(__('A browser', [], 'ur'))->not->toBe('A browser')
        ->and($unknown)->toContain(__('A browser', [], 'ur'))->toContain('Linux')->not->toContain('A browser');
});

it('names each browser on the Urdu Security page in Urdu, and on the English one in English', function (string $language) {
    config(['session.driver' => 'database']);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) { // the console reads Urdu in its v2 shell
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $user = urduNamesUser($language);
    urduNamesSession($user, str_repeat('u', 40), URDU_NAMES_EDGE);
    $this->actingAs($user, 'web');

    $html = html_entity_decode($this->get(EditProfile::settingsUrl('security'))->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);

    $language === 'ur'
        ? expect($html)->toContain(WebSessions::describe(URDU_NAMES_EDGE, 'ur'))->not->toContain('Edge on Windows')
        : expect($html)->toContain('Edge on Windows');
})->with(['ur', 'en']);

it('keeps the API\'s browser names in English for an Urdu account, as every API answer', function () {
    config(['session.driver' => 'database']);
    $user = urduNamesUser('ur');
    [, $token] = $this->enroll($user);
    urduNamesSession($user, str_repeat('a', 40), URDU_NAMES_SAFARI);

    $json = $this->asToken($token)->getJson('/api/account/security')->assertOk()->json();

    expect(collect($json['browsers'])->pluck('agent')->all())->toContain('Safari on macOS');
});

it('writes the new-browser email\'s browser in the person\'s language, and keeps the English name', function (string $language) {
    Mail::fake();
    Filament::setCurrentPanel('app');
    $user = urduNamesUser($language);
    $user->forceFill(['google_id' => 'google-sub-ur'])->save();
    fakeGoogle('google-sub-ur');
    KnownBrowser::query()->create(['user_id' => $user->id, 'token_hash' => str_repeat('e', 64), 'label' => 'Chrome on Windows', 'ip' => '203.0.113.5', 'country' => null, 'last_used_at' => now()]);

    $this->withHeader('User-Agent', URDU_NAMES_SAFARI)->get('/auth/google/callback')->assertRedirect();

    $name = WebSessions::describe(URDU_NAMES_SAFARI, $language);
    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->locale === $language && $mail->what === $name);
    expect(KnownBrowser::query()->where('user_id', $user->id)->latest('id')->value('label'))->toBe('Safari on macOS');
})->with(['ur', 'en']);

it('writes the security emails\' browser in the person\'s language, not the page\'s', function () {
    Mail::fake();
    $user = urduNamesUser('ur');
    app()->setLocale('en'); // the page that made the change, in English
    request()->headers->set('User-Agent', URDU_NAMES_EDGE);

    expect(WebSessions::thisBrowserFor($user))->toBe(WebSessions::describe(URDU_NAMES_EDGE, 'ur'))
        ->and(WebSessions::thisBrowserFor(urduNamesUser('en')))->toBe('Edge on Windows');
});

it('builds every email\'s browser name in the person\'s language', function () {
    // A name built from this request without a language would be in the page's, not the reader's.
    $found = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (str_contains($file->getContents(), 'WebSessions::describe((string) request()->userAgent())')) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect($found)->toBe([]);
});
