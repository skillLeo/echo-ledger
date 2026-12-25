<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\AppRelease;
use App\Services\Accounts\InviteLinks;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use App\Support\DownloadsPage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The site pages a payment provider, Google Play and a shared link look for (PR-H05, QA-H06, QA-H14, QA-M13): Security
 * and security.txt, the sitemap and robots.txt, the help addresses, a link preview on every page, Home's way in (Get
 * started, Pricing, questions), the website phone app's call details in the Privacy Policy, and Home, Downloads and
 * Security in Urdu.
 */

it('serves Security to anyone, throttled with the site, with what protects a recording and how to report a problem', function () {
    $html = (string) $this->get('/security')->assertOk()->getContent();

    expect($html)->toContain('<h1>Security</h1>')->toContain('Encryption')->toContain('TLS')
        ->toContain('Two-step sign-in and passkeys')->toContain('Export my data')->toContain('href="'.route('account.delete').'"')
        ->toContain('We never use your recordings to train AI models.')->toContain('href="'.route('legal.privacy').'"')
        ->toContain('Hostinger')->toContain('mailto:contact@skillleo.com')->toContain('href="'.route('site.security-txt').'"')
        ->not->toMatch('/undetectable|stealth|bypass/i');

    $route = app('router')->getRoutes()->match(request()->create('/security'));
    expect($route->gatherMiddleware())->toContain('throttle:site');
});

it('says on Security that the apps and the website use encrypted connections, and claims no certificate pinning', function (string $url, string $line) {
    $html = (string) $this->get($url)->assertOk()->getContent();

    // The sentence ends its point: nothing about how the apps check the server follows it.
    expect($html)->toContain('<li>'.$line.'</li>')
        ->not->toMatch('/certificate|pinning|really is our server/i')
        ->not->toContain('سرٹیفکیٹ')->not->toContain('پننگ')->not->toContain('سرور واقعی ہمارا ہے');
})->with([
    'English' => ['/security', 'The apps and the website talk to our server only over encrypted connections (TLS).'],
    'Urdu' => ['/security?lang=ur', 'ایپس اور ویب سائٹ ہمارے سرور سے صرف انکرپٹڈ کنکشن (TLS) پر بات کرتی ہیں۔'],
]);

it('publishes security.txt with the support address, a near expiry and the policy page (RFC 9116)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));
    $response = $this->get('/.well-known/security.txt')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->getContent())->toContain('Contact: mailto:contact@skillleo.com')
        ->toContain('Expires: 2027-06-17T00:00:00Z')->toContain('Preferred-Languages: en, ur')
        ->toContain('Canonical: '.route('site.security-txt'))->toContain('Policy: '.route('site.security'));

    config(['echoledger.site.support_email' => 'support@echoledger.app']);
    expect($this->get('/.well-known/security.txt')->getContent())->toContain('Contact: mailto:support@echoledger.app');
});

it('lists the public pages in sitemap.xml and points robots.txt at it', function () {
    $response = $this->get('/sitemap.xml')->assertOk();
    $xml = (string) $response->getContent();

    expect($response->headers->get('Content-Type'))->toStartWith('application/xml');
    $locs = simplexml_load_string($xml);
    expect($locs)->not->toBeFalse();
    foreach (['site.home', 'site.pricing', 'downloads', 'site.about', 'site.security', 'site.contact', 'site.refund', 'legal.terms', 'legal.privacy'] as $route) {
        expect($xml)->toContain('<loc>'.route($route).'</loc>');
    }
    expect($xml)->not->toContain('/app')->not->toContain('/admin');

    config(['echoledger.site.pricing' => false]);
    expect((string) $this->get('/sitemap.xml')->getContent())->not->toContain('<loc>'.route('site.pricing').'</loc>');

    $robots = $this->get('/robots.txt')->assertOk();
    expect($robots->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($robots->getContent())->toStartWith("User-agent: *\n")->toContain('Sitemap: '.route('site.sitemap'))
        ->toContain("Disallow: /app/\n")->toContain("Disallow: /admin/\n")->toContain("Disallow: /api/\n")
        ->toContain("Disallow: /oauth/\n")->toContain("Disallow: /mcp\n")
        // Shared links and the public pages stay open to crawlers.
        ->not->toContain('Disallow: /s/')->not->toMatch('/^Disallow:\s*\/?\s*$/m');
});

it('sends /support and /help to Contact', function (string $url) {
    $this->get($url)->assertStatus(301)->assertRedirect(route('site.contact'));
})->with(['/support', '/help']);

it('gives every site page a canonical address and a link preview with its own title and picture', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    foreach (['/' => 'calls and meetings, written down', '/downloads' => 'Downloads', '/pricing' => 'Pricing', '/security' => 'Security',
        '/contact' => 'Contact us', '/refund' => 'Refund policy', '/about' => 'About', '/terms' => 'Terms', '/privacy' => 'Privacy'] as $url => $title) {
        $html = (string) $this->get($url.'?lang=en&utm_source=x')->assertOk()->getContent();
        $here = rtrim(url($url), '/');
        expect($html)->toContain('<link rel="canonical" href="'.$here.'">')
            ->toContain('<meta property="og:url" content="'.$here.'">')
            ->toContain('<meta property="og:image" content="'.asset('og-image.png').'">')
            ->toContain('<meta name="twitter:card" content="summary_large_image">')
            ->toMatch('/<meta property="og:title" content="[^"]*'.preg_quote($title, '/').'/')
            ->toMatch('/<meta property="og:description" content="[^"]{20,}">/');
        expect(substr_count($html, '<meta name="description"'))->toBe(1, "{$url} has one description");
    }
    expect(file_exists(public_path('og-image.png')))->toBeTrue()
        ->and(getimagesize(public_path('og-image.png')))->toMatchArray([0 => 1200, 1 => 630]);
})->with(['classic site' => false, 'new design' => true]);

it('escapes a page title once in its preview', function () {
    $html = (string) $this->get('/')->getContent();

    expect($html)->toContain('<meta property="og:title" content="EchoLedger · calls and meetings, written down">')
        ->not->toContain('&amp;#039;')->not->toContain('&amp;amp;');
});

it('opens Home with Get started, Pricing and questions about price, privacy, refunds and consent', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    $html = (string) $this->get('/')->assertOk()->getContent();
    preg_match('/<main[^>]*>.*?<\/main>/s', $html, $main);

    expect($main[0])->toContain('href="'.route('sign-up').'"')->toContain('Get started free')
        ->toContain('href="'.route('site.pricing').'"')->toContain('See pricing')
        ->toContain('Questions')->toContain('Is it free?')->toContain('Who can see my recordings?')
        ->toContain('Can I get my money back?')->toContain('within 14 days of your first payment')
        ->toContain('href="'.route('site.refund').'"')->toContain('href="'.route('site.security').'"')
        ->toContain('Can I record other people?')->toContain('href="'.route('site.contact').'"');
})->with(['classic site' => false, 'new design' => true]);

it('links Security from the footer of every site page', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    foreach (['/', '/downloads', '/pricing', '/refund', '/contact', '/about', '/security', '/terms', '/privacy', '/account/delete'] as $url) {
        preg_match('/<footer[^>]*>.*?<\/footer>/s', (string) $this->get($url)->assertOk()->getContent(), $footer);
        expect($footer[0] ?? '')->toContain('href="'.route('site.security').'"');
    }
})->with(['classic site' => false, 'new design' => true]);

it('names what the website phone app reads to label a call in the Privacy Policy, and that the Play version asks for none', function () {
    $html = (string) $this->get('/privacy')->getContent();

    expect($html)->toContain('Calls on the Android app from our website')->toContain('call log')
        ->toContain('their number, and how long the call lasted')->toContain('your contacts')->toContain('notification')
        ->toContain('own call app made')->toContain('The Google Play version asks for none of these permissions.')
        ->toContain('Device checks:')->toContain('Last changed December 24, 2026');
});

it('reads Home, Downloads and Security in Urdu, right to left, with a way back to English', function (string $url, array $words) {
    $html = (string) $this->get($url.'?lang=ur')->assertOk()->getContent();

    expect($html)->toContain('lang="ur"')->toContain('dir="rtl"')->toContain('lang="en"')
        ->toContain('<meta property="og:locale" content="ur_PK">');
    foreach ($words as $word) {
        expect($html)->toContain($word);
    }
})->with([
    'home' => ['/', ['آپ کی کالز اور میٹنگز، لفظ بہ لفظ لکھی ہوئی۔', 'مفت شروع کریں', 'کیا یہ مفت ہے؟', 'رقم کی واپسی کی پالیسی پڑھیں']],
    'downloads' => ['/downloads', ['ایپس حاصل کریں', 'شروع کیسے کریں', 'ریڈی چیک چلائیں', 'کیا کہاں چلتا ہے']],
    'security' => ['/security', ['سیکیورٹی', 'شروع سے نجی', 'انکرپشن', 'کوئی سیکیورٹی مسئلہ ملا؟']],
]);

it('reads the new design\'s Home and Downloads in Urdu too', function () {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);

    expect((string) $this->get('/?lang=ur')->assertOk()->getContent())->toContain('dir="rtl"')->toContain('آپ کی کالز اور میٹنگز، لکھی ہوئی۔')
        ->toContain('اردو اور رومن اردو')
        ->and((string) $this->get('/downloads?lang=ur')->assertOk()->getContent())->toContain('dir="rtl"')->toContain('کیا کہاں چلتا ہے');
});

it('tells Mac users the Open Anyway steps that work on macOS 15 and later, not Control-click', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    Storage::fake('downloads');
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-launch-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents($dir.DIRECTORY_SEPARATOR.'build.dmg', 'mac build');
    expect(Artisan::call('echoledger:publish-release', ['file' => $dir.DIRECTORY_SEPARATOR.'build.dmg', '--platform' => AppRelease::MAC_ARM,
        '--app-version' => '2.1.0', '--code' => 210]))->toBe(0, Artisan::output());

    expect((string) $this->get('/downloads')->assertOk()->getContent())->toContain('Privacy &amp; Security')->toContain('Open Anyway')
        ->not->toContain('Control-click');
})->with(['classic site' => false, 'new design' => true]);

it('calls the Privacy Policy and Settings by one Urdu name on every page, the one on the menu and in the full name', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    foreach (['/', '/downloads', '/pricing', '/interview-coach', '/refund', '/contact', '/about', '/security'] as $url) {
        $html = (string) $this->get($url.'?lang=ur')->assertOk()->getContent();
        expect($html)->toMatch('#<a href="'.preg_quote(route('legal.privacy'), '#').'"[^>]*>پرائیویسی</a>#u', "{$url}: the footer's link to the Privacy Policy")
            ->not->toContain('رازداری کی پالیسی')->not->toContain('سیٹنگز');
    }
    expect(__('Privacy Policy', [], 'ur'))->toBe('پرائیویسی پالیسی')->and(__('Settings', [], 'ur'))->toBe('ترتیبات')
        ->and((string) $this->get('/pricing?lang=ur')->getContent())->toContain('ترتیبات › ')->toContain('پرائیویسی پالیسی پڑھیں');
})->with(['classic site' => false, 'new design' => true]);

it('has an Urdu line for every word of the site pages', function () {
    $files = ['resources/views/site/home.blade.php', 'resources/views/site/v2/home.blade.php', 'resources/views/site/partials/home-faq.blade.php',
        'resources/views/site/partials/meta.blade.php', 'resources/views/site/security.blade.php', 'resources/views/site/downloads.blade.php',
        'resources/views/site/v2/downloads.blade.php', 'resources/views/site/layout.blade.php', 'resources/views/site/v2/layout.blade.php'];
    // Names that read the same in Urdu text.
    $same = ['Windows:', 'Mac:', 'Mac', 'Windows 11:', 'Windows 10:', 'Android:'];
    $missing = [];
    foreach ($files as $file) {
        preg_match_all("/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents(base_path($file)), $m);
        foreach ($m[1] as $key) {
            $key = str_replace("\\'", "'", $key);
            if (! in_array($key, $same, true) && __($key, [], 'ur') === $key) {
                $missing[] = $key;
            }
        }
    }
    foreach ([...DownloadsPage::steps(), ...DownloadsPage::installing(), ...DownloadsPage::works()] as $line) {
        expect($line)->not->toBe('');
    }
    app()->setLocale('ur');
    foreach (DownloadsPage::works() as $line) {
        // Each line's text after its bold name reads Urdu.
        expect(preg_match('/\p{Arabic}/u', $line))->toBe(1, $line);
    }

    expect(array_values(array_unique($missing)))->toBe([]);
});

it('gives an invite link\'s page no canonical address, no preview and noindex, even once the site is indexable', function () {
    config(['echoledger.site_indexable' => true]);
    $owner = Fx::user(['name' => 'Omar Owner']);
    $team = app(Workspaces::class)->createFor($owner, 'Secret Team');
    ['url' => $url] = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, 2);
    $token = basename((string) parse_url($url, PHP_URL_PATH));

    $html = (string) $this->get($url)->assertOk()->getContent();
    expect($html)->toContain('Join Secret Team on')->toContain('<meta name="robots" content="noindex, nofollow">')
        ->not->toContain('rel="canonical"')->not->toContain('og:')->not->toContain('twitter:')
        ->and(substr_count($html, $token))->toBe(0, 'the secret token is nowhere in the page');

    foreach (['/', '/security', '/terms'] as $public) {
        expect((string) $this->get($public)->getContent())->toContain('<meta name="robots" content="index, follow">')->toContain('rel="canonical"');
    }
    expect((string) $this->get('/account/delete')->getContent())->toContain('noindex, nofollow')->not->toContain('rel="canonical"');
});
