<?php

declare(strict_types=1);

use App\Filament\Auth\Register;
use App\Http\Middleware\EnsureNotSuspended;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use App\Support\DownloadsPage;
use Livewire\Livewire;

/*
 * PR-M10: what people read speaks of the service, not of a server someone runs for them. No "your server", "this
 * server", "whoever runs it" or "the operator" on the website, the legal pages, sign-in and sign-up, or in Help; the
 * server's address stays under Advanced in the apps. Staff-only pages (the admin panel) may still say server.
 */

/** The words of a self-hosted install. */
const SELF_HOSTED_WORDS = '/\b(?:this|your|your own) server\b|\bwhoever runs\b|\bwho runs it\b|\bserver\'s (?:operator|owner|administrator)\b|\bthe operator\b|\bself-hosted\b|\bowner of this server\b/i';

/** [$html]'s readable text: no tags, no comments, entities read. */
function saasText(string $html): string
{
    $html = (string) preg_replace(['/<!--.*?-->/s', '/<(script|style)\b.*?<\/\1>/s'], ' ', $html);

    return html_entity_decode(strip_tags($html), ENT_QUOTES);
}

it('says nothing of a self-hosted server on any site page, legal page or the sign-in and sign-up pages, in English and Urdu', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::INVITED);
    $pages = ['/', '/downloads', '/pricing', '/interview-coach', '/about', '/security', '/contact', '/refund', '/privacy', '/terms',
        '/app/login', '/app/register'];

    foreach ($pages as $page) {
        foreach (['en', 'ur'] as $language) {
            $text = saasText((string) $this->get($page.'?lang='.$language)->getContent());
            expect($text)->not->toMatch(SELF_HOSTED_WORDS, "{$page} in {$language}");
        }
    }
});

it('says nothing of a self-hosted server in Help, the user guide every app links', function () {
    foreach ([resource_path('help/user-guide.md'), base_path('../docs/USER_GUIDE.md')] as $guide) {
        preg_match_all('/^.*(?:'.trim(SELF_HOSTED_WORDS, '/i').').*$/mi', (string) file_get_contents($guide), $lines);
        expect($lines[0])->toBe([], $guide);
    }
});

it('keeps no Urdu line for a self-hosted server but the admin panel\'s own', function () {
    $lines = array_values(array_filter(array_keys((array) json_decode((string) file_get_contents(lang_path('ur.json')), true)),
        fn (string $english): bool => preg_match(SELF_HOSTED_WORDS, $english) === 1));

    // The admin panel's first-run checklist (staff only).
    expect($lines)->toBe(['Lets phones and computers check that they talk to this server.']);
});

it('tells how to start on the Downloads page with an account of the service, in English and Urdu', function () {
    expect(strip_tags(DownloadsPage::steps()[1]))->toBe('Sign in with your email and password or with Google. No account yet? Choose Create account.');

    app()->setLocale('ur');
    // The bold words in their own direction, as the Urdu lines isolate what is put into them.
    expect(strip_tags(DownloadsPage::steps()[1]))->toBe("اپنی ای میل اور پاس ورڈ یا Google سے \u{2068}سائن اِن\u{2069} کریں۔ ابھی اکاؤنٹ نہیں؟ اکاؤنٹ بنائیں چنیں۔");
});

it('sends a suspended account to our support address, and a closed sign-up to a workspace owner', function () {
    expect(EnsureNotSuspended::message())->toBe('This account is suspended. To ask why, write to us at '.config('echoledger.site.support_email').'.');

    app(SettingsRepository::class)->set('signup.mode', SignUp::INVITED);
    Livewire::test(Register::class)->assertSee('Sign-up is by invitation only. Ask a workspace owner to invite you, then open the link they send you.')
        ->assertDontSee('this server');
});
