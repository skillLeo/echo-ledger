<?php

declare(strict_types=1);

use App\Mail\StorageAlertMail;
use App\Mail\VerifyEmailMail;
use App\Models\Plan;
use App\Services\InterfaceFlags;
use App\Support\AssistName;

/*
 * The launch polish (2.3) of the website and the classic console: the Call Assistant page in the new site's frame and
 * teal for every visitor, with the card on a call at the top and its steps as rows; no indigo left on a page anyone can
 * reach, the classic site and console included; the logo left to right in Urdu; each language named in its own face.
 * The share pages and every email in the same tokens, and the classic frame in the new one's words.
 */

/** The old accent's values (Radix indigo), light and dark: none of them may be left. */
const LAUNCH_INDIGO = ['3e63dd', '3a5bc7', '9eb1ff', 'edf2fe', '182449', '3358d4', '5472e4', 'c2d0ff'];

function launchIndigoIn(string $text): array
{
    return array_values(array_filter(LAUNCH_INDIGO, fn (string $hex): bool => stripos($text, $hex) !== false));
}

it('shows the Call Assistant page in the new site\'s frame to every visitor, while the rest of the site is classic', function () {
    expect(app(InterfaceFlags::class)->forEveryone('ui_v2.website'))->toBeFalse();

    $page = (string) $this->get('/interview-coach')->assertOk()->getContent();
    expect($page)->toContain('class="s-body"')->toContain('s-btn s-btn-primary')
        ->not->toContain('class="button"')->not->toContain('counter(step)')->not->toContain('<ol class="three">')
        ->and(launchIndigoIn($page))->toBe([]);
    // Its three steps are rows with a glyph, never numbered cards.
    expect(substr_count($page, 'class="s-point"'))->toBe(3)->and($page)->toContain('>Prepare<')->toContain('>Get help live<');

    // The classic home stays classic.
    expect((string) $this->get('/')->getContent())->not->toContain('class="s-body"');
});

it('opens with the card on a call, light and dark as the system is, in the visitor\'s language', function () {
    $en = (string) $this->get('/interview-coach')->getContent();
    expect($en)->toContain('<source media="(prefers-color-scheme: dark)" srcset="'.asset('images/site/call-card-en-dark.webp').'">')
        ->toContain('src="'.asset('images/site/call-card-en-light.webp').'" width="544" height="255"')
        ->toContain(oldNameNow('alt="The Live Assist card on a client call: the question just asked, and a short answer to put in your own words."'));
    // Above the steps.
    expect(strpos($en, 'data-coach-card'))->toBeLessThan(strpos($en, 'class="s-point"'));

    $ur = (string) $this->get('/interview-coach?lang=ur')->getContent();
    expect($ur)->toContain(asset('images/site/call-card-ur-dark.webp'))->toContain(asset('images/site/call-card-ur-light.webp'))
        ->toContain('src="'.asset('images/site/call-card-ur-light.webp').'" width="544" height="284"')
        ->toContain(oldNameNow('alt="کلائنٹ کال پر لائیو اسسٹ کا کارڈ:'))->not->toContain('call-card-en-');

    // Every picture the page shows is there, in either language.
    foreach ([$en, $ur] as $html) {
        preg_match_all('#'.preg_quote(asset('images/'), '#').'([^"\s]+)#', $html, $pictures);
        expect($pictures[1])->not->toBe([]);
        foreach ($pictures[1] as $picture) {
            expect(public_path('images/'.$picture))->toBeFile();
        }
    }

    // The card as tall as its answer (the window follows the card), at twice the size it shows; light and dark alike.
    foreach (['en' => 510, 'ur' => 568] as $language => $height) {
        foreach (['light', 'dark'] as $theme) {
            $size = getimagesize(public_path("images/site/call-card-{$language}-{$theme}.webp"));
            expect($size)->not->toBeFalse()->and($size[0])->toBe(1088)->and($size[1])->toBe($height)->and($size['mime'])->toBe('image/webp');
        }
    }
});

it('sets the sign-in page\'s language picker in the same caption pair, so "اردو" reads as large as "English"', function () {
    // Urdu's own face where the page loads it (Urdu pages); the English page names no Urdu face, the system's reads it.
    foreach (['/app/login' => ['English', '~<a [^>]*lang="ur" hreflang="ur" style="font-size:14px;line-height:28px;text-decoration:underline">اردو</a>~'],
        '/app/login?lang=ur' => ['اردو', '~<span lang="ur" aria-current="true" style="font-family:\'EL Nastaliq\',[^"]*;font-size:14px;line-height:28px;font-weight:600;~'],
    ] as $path => [$current, $urdu]) {
        $page = (string) $this->get($path)->assertOk()->getContent();
        $picker = substr($page, (int) strpos($page, '<nav aria-label'), 2000);
        expect($picker)->toContain('data-visitor-language')
            ->toContain('align-items:baseline;gap:16px;padding:16px 0 24px;font-size:12px;line-height:16px;')
            ->toMatch($urdu)
            ->toContain('>'.$current.'</span>');
    }
});

it('marks the questions open or closed with + and − at the line\'s end, not the browser\'s triangle', function () {
    expect((string) $this->get('/interview-coach')->getContent())->toContain('<details class="pr-faq-item">');
    $site = (string) file_get_contents(resource_path('css/v2/site.css'));
    expect($site)->toMatch('/\.pr-faq-item summary \{[^}]*justify-content: space-between;[^}]*list-style: none;/')
        ->toContain(".pr-faq-item summary::-webkit-details-marker {\n    display: none;")
        ->toContain(".pr-faq-item summary::after {\n    content: '+';\n    content: '+' / '';")
        ->toContain(".pr-faq-item[open] summary::after {\n    content: '\\2212';\n    content: '\\2212' / '';");
});

it('links Pricing from the new frame only where the pricing page shows', function () {
    expect((string) $this->get('/interview-coach')->getContent())->toContain('href="'.route('site.pricing').'"');

    config(['echoledger.site.pricing' => false]);
    $page = (string) $this->get('/interview-coach')->getContent();
    expect($page)->not->toContain('href="'.route('site.pricing'))->not->toContain('>See prices<');
    $this->get('/pricing')->assertNotFound();
});

it('keeps the classic site in the brand\'s teal, with the logo left to right in Urdu', function () {
    foreach (['/about', '/about?lang=ur', '/contact', '/refund?lang=ur', route('legal.privacy'), '/'] as $path) {
        $page = (string) $this->get($path)->assertOk()->getContent();
        expect(launchIndigoIn($page))->toBe([], $path)
            ->and($page)->toContain('--brand: #0F6E6A;')->toContain('--brand: #3FB8AF;');
    }
    expect((string) $this->get('/about?lang=ur')->getContent())->toContain('dir="rtl"')
        ->toContain('<a class="brand" href="'.route('site.home').'" dir="ltr"><img');
});

it('sets both frames\' language switch as captions, English in the caption size and Urdu in the Urdu caption\'s face and size, on the copyright\'s baseline', function () {
    // In the body size "اردو" read smaller than "English" next to it; the caption pair sets the two names alike.
    $classic = (string) $this->get('/about')->getContent();
    expect($classic)->toContain('<a href="'.url('/about?lang=ur').'" lang="ur"')
        ->toContain('.footer-end { display: flex; gap: 8px 20px; flex-wrap: wrap; justify-content: space-between; align-items: baseline; margin-top: 16px; }')
        ->toContain('.footer-languages { display: flex; align-items: baseline; gap: 12px; font-size: 12px; line-height: 16px; }')
        ->toContain(".footer-languages a[lang='ur'] { font-family: \"EL Nastaliq\"")->toContain('font-size: 14px; line-height: 28px; }');

    $site = (string) file_get_contents(resource_path('css/v2/site.css'));
    expect($site)->toMatch('/\.s-footer-end \{[^}]*align-items: baseline;/')
        ->toMatch('/\.s-footer-languages \{[^}]*font-size: var\(--el-text-caption-size\);\s*line-height: var\(--el-text-caption-line\);/')
        ->toContain(".s-footer-languages a[lang='ur'] {\n    font-family: var(--el-font-family-urdu);\n    font-size: var(--el-text-urdu-caption-size);\n    line-height: var(--el-text-urdu-caption-line);");
    expect((string) $this->get('/interview-coach')->getContent())->toContain('lang="ur"');
});

it('leaves no indigo in the classic console: its theme, the settings, the player, a client\'s colour and the panel\'s accent', function () {
    $files = [
        resource_path('css/filament/admin/theme.css'),
        resource_path('css/filament/admin/settings.css'),
        resource_path('views/filament/infolists/transcript-player.blade.php'),
        resource_path('views/filament/clients/card.blade.php'),
        resource_path('views/filament/clients/row.blade.php'),
        // Home's chart and a meeting's printable pack (its Print button and part links).
        app_path('Filament/Widgets/SessionsChart.php'),
        app_path('Services/Screens/MeetingPack.php'),
        ...glob(resource_path('views/site/*.blade.php')) ?: [],
        ...glob(resource_path('views/legal/*.blade.php')) ?: [],
    ];
    foreach ($files as $file) {
        expect(launchIndigoIn((string) file_get_contents($file)))->toBe([], $file);
    }

    $login = (string) $this->get('/app/login')->assertOk()->getContent();
    expect(launchIndigoIn($login))->toBe([])
        // The console's logo never mirrors either.
        ->and($login)->toContain('<span dir="ltr" style="display: inline-flex;');
});

it('draws Activity calm: no colour per kind in its tiles, and titles that wrap rather than cut', function () {
    $theme = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($theme)->toContain(".el-activity .el-tile {\n    color: var(--text-muted);\n    background-color: var(--surface-2);\n}")
        ->toContain(".el-activity .el-row-title {\n    overflow: visible;\n    white-space: normal;")
        ->toContain(".el-activity .el-row-static > .el-text-btn {\n        margin-inline-start:");
});

it('draws the share pages and every email in the brand\'s teal tokens, with the mark and favicon as they are', function () {
    $layout = (string) file_get_contents(resource_path('views/share/layout.blade.php'));
    // tokens.css: light and dark accent, speakers as the console (me in the accent, the other side in the text colour).
    expect(launchIndigoIn($layout))->toBe([])
        ->and($layout)->toContain('--brand: #0F6E6A;')->toContain('--brand: #3FB8AF;')
        ->toContain('--me: #0F6E6A; --client: #1A1A1A;')->toContain('--me: #3FB8AF; --client: #EDEDED;')
        ->toContain('--on-accent: #FFFFFF;')->toContain('--on-accent: #0B1F1E;')
        ->toContain("asset('mark.svg')")->toContain("asset('favicon.svg')");
    expect(str_contains($layout, 'color: #fff'))->toBeFalse('a button\'s words follow --on-accent');
    $gone = (string) $this->get('/s/no-such-link')->assertNotFound()->getContent();
    expect(launchIndigoIn($gone))->toBe([])->and($gone)->toContain('mark.svg');
    expect((string) file_get_contents(resource_path('views/share/request.blade.php')))->not->toContain('#15803d')->toContain('color: var(--success)');

    $theme = (string) file_get_contents(resource_path('views/vendor/mail/html/themes/echoledger.css'));
    expect(launchIndigoIn($theme))->toBe([])
        ->and($theme)->toMatch('/\.button-primary \{\s*background-color: #0F6E6A;/')
        ->toMatch('/\.button-success \{\s*background-color: #0E7654;/')
        ->toMatch('/\.button-error \{\s*background-color: #B42318;/')
        ->toMatch('/\.panel \{\s*border-left: #0F6E6A solid 4px;/')
        ->toMatch('/^a \{\s*color: #0F6E6A;/m')
        ->not->toContain('#16a34a')->not->toContain('#dc2626');

    $verify = (new VerifyEmailMail('https://ledger.test/verify/1'))->render();
    expect(launchIndigoIn($verify))->toBe([])->and($verify)->toContain('#0F6E6A')->toContain('mail-mark.png');

    // The storage bar: the accent at the first level, warning, then danger; the track in the border colour.
    expect(StorageAlertMail::COLORS)->toBe(['notice' => '#0F6E6A', 'warning' => '#B54708', 'urgent' => '#B42318', 'full' => '#B42318']);
    $storage = (new StorageAlertMail('warning', 'en', 'Storage at 92%', 'You have used 92 MB of 100 MB.', 'Free up space now.', '92 MB of 100 MB used', 92.0, 'https://ledger.test/a', 'https://ledger.test/b', 'Get more storage'))->render();
    expect(launchIndigoIn($storage))->toBe([])->and($storage)->toContain('background: #E4E4E0')->toContain('background: #B54708')
        ->not->toContain('#e5e7eb')->not->toContain('#2563eb');
    // Its second way is the soft secondary, not a second green next to the teal (as the retention warning's).
    expect($storage)->toMatch('/class="button button-secondary"[^>]*background-color: #E6F2F1;[^>]*color: #0F6E6A;/')
        ->not->toContain('button-success')
        ->and((string) file_get_contents(resource_path('views/mail/retention-warning.blade.php')))->toContain('color="secondary"')->not->toContain('color="success"');
});

it('says the same words in the classic and the new site\'s header and footer: Download, and Get started', function () {
    $header = fn (string $page): string => (string) preg_replace('/^.*?(<header\b.*?<\/header>).*$/s', '$1', $page);
    $classic = (string) $this->get('/about')->assertOk()->getContent();
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $v2 = (string) $this->get('/')->assertOk()->getContent();

    foreach (['classic' => $classic, 'new' => $v2] as $frame => $page) {
        expect($header($page))->toContain('>Download</a>')->not->toContain('>Downloads<')
            ->toContain('href="'.route('sign-up').'">Get started</a>');
        preg_match('/<footer\b.*?<\/footer>/s', $page, $footer);
        expect($footer[0])->toContain('>Download</a>')->not->toContain('>Downloads<');
    }
    // On a phone the page's own action is enough, as in the new frame.
    expect($classic)->toContain('<a class="button header-action" href="'.route('sign-up').'">Get started</a>')
        ->toMatch('/@media \(max-width: 720px\) \{[^}]*header\.site \.header-action \{ display: none; \}/');

    app(InterfaceFlags::class)->set('ui_v2.website', false, 0, [], []);
    expect((string) $this->get('/about?lang=ur')->getContent())->toContain('>ڈاؤن لوڈ کریں</a>')->toContain('>شروع کریں</a>');
});

it('hides the questions\' + and − from screen readers, on the new site and the classic one', function () {
    // A plain sign comes first: a browser without alternative text for generated content (Safari before 17.4, Firefox
    // before 128) drops the second line and keeps the first, so the sign still shows.
    $site = (string) file_get_contents(resource_path('css/v2/site.css'));
    expect($site)->toContain(".pr-faq-item summary::after {\n    content: '+';\n    content: '+' / '';")
        ->toContain(".pr-faq-item[open] summary::after {\n    content: '\\2212';\n    content: '\\2212' / '';");
    foreach (['home', 'pricing'] as $view) {
        $page = (string) file_get_contents(resource_path("views/site/{$view}.blade.php"));
        expect($page)->toContain(".pr-faq-item summary::after { content: '+'; content: '+' / '';")
            ->toContain(".pr-faq-item[open] summary::after { content: '\\2212'; content: '\\2212' / ''; }");
    }
});

it('names the coach table\'s column as pricing does, and says free in Urdu', function () {
    $en = (string) $this->get('/interview-coach')->getContent();
    expect($en)->toContain('<th scope="col">'.AssistName::site('Call Assistant during calls').'</th>')
        ->not->toContain('Live during calls');

    $ur = (string) $this->get('/interview-coach?lang=ur')->getContent();
    preg_match('/<tr data-coach-plan="free">(.*?)<\/tr>/s', $ur, $free);
    expect($ur)->toContain('<th scope="col">'.oldNameNow('کالز کے دوران لائیو اسسٹ').'</th>')
        ->and($free[1])->toContain('<td>مفت</td>');
});

it('shows the classic Library\'s failed uploads in the warning tone, not the accent', function () {
    $theme = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($theme)->toContain(".el-waiting-chip.el-failed-chip {\n    background-color: var(--warning-soft);\n    color: var(--warning);\n}")
        ->toContain(".el-failed-chip .el-waiting-chip-action {\n    color: var(--warning);\n}");
    // The warning's ground, light and dark, is the settings' (a meter near its limit), which the theme loads first.
    $settings = (string) file_get_contents(resource_path('css/filament/admin/settings.css'));
    expect($theme)->toContain("@import './settings.css';")->not->toContain('--warning-soft:')
        ->and($settings)->toMatch('/:root \{[^}]*--warning-soft: #fff7e0;/')->toMatch('/\.dark \{[^}]*--warning-soft: #302008;/');
    // FailedUploadsTest: the chip carries both classes. Beside "1 call waiting", through the wrapper Filament 5 gives
    // each widget.
    expect($theme)->toContain(".fi-sc:has(> .fi-sc-liberated > .fi-wi-widget > .el-waiting-chip) {\n    display: flex;")
        ->toContain('.fi-sc:has(> .fi-sc-liberated > .fi-wi-widget > .el-waiting-chip) > .fi-sc-liberated > .fi-wi-widget {');
});

it('gives the Urdu sign-in room under the logo and a taller Continue, for Nastaliq\'s height', function () {
    $theme = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($theme)->toContain("html[lang='ur'] .fi-simple-main .fi-logo {\n    margin-bottom: var(--space-6);\n}")
        ->toContain("html[lang='ur'] .fi-simple-main .fi-simple-header-heading {\n    line-height: 44px;\n}")
        ->toContain("html[lang='ur'] .fi-simple-main .fi-simple-header-subheading {\n    line-height: 28px;\n}")
        ->toContain("html[lang='ur'] .fi-simple-main .fi-btn,\nhtml[lang='ur'] .el-auth-btn {\n    min-height: 48px;\n}");

    $page = (string) $this->get('/app/login?lang=ur')->assertOk()->getContent();
    expect($page)->toContain('lang="ur"')->toContain('fi-logo');
});

it('reads the plan comparison a feature at a time on a phone in the new frame, nothing cut or scrolled sideways, still a table', function () {
    // At 390 the table was wider than the screen and cut Pro's numbers mid-digit, with nothing saying it scrolls. On a
    // narrow screen each feature's name now runs across the table and the plans' values sit under their names.
    $site = (string) file_get_contents(resource_path('css/v2/site.css'));
    expect($site)->toContain("@media (max-width: 720px) {\n    .pr-compare-plans {\n        min-width: 0;\n    }")
        // As many columns as plans on offer (the page sets --pr-plans from its cards), three when it says nothing.
        ->toContain(".pr-compare-plans tr {\n        display: grid;\n        grid-template-columns: repeat(var(--pr-plans, 3), minmax(0, 1fr));")
        ->toContain(".pr-compare-plans tbody th {\n        grid-column: 1 / -1;")
        // 28 rows down the plans' names are off the screen: each value carries its plan's name, small, on a phone only,
        // and silent (a screen reader has the column's header already; a browser that can't keep it silent says it).
        ->toContain(".pr-compare-plans tbody td::before {\n        content: attr(data-plan-name);\n        content: attr(data-plan-name) / \"\";\n        display: block;")
        // So the row of names above them is for screen readers only there: hidden from sight, never display: none.
        ->toContain(".pr-compare-plans thead tr {\n        position: absolute;\n        width: var(--el-border-hairline);\n        height: var(--el-border-hairline);\n        overflow: hidden;\n        clip-path: inset(50%);")
        ->not->toMatch('/\.pr-compare-plans thead(?: tr)?\s*\{\s*display:\s*none/');

    premiumEngineOn();
    // The table's 23 rows, and Call Assistant's counts once ca_tiers is on for everyone (launch, and the flags-on run):
    // Get ready, Go deeper and Best model, with Screen help and the project folder while their own flags are on for
    // everyone too (SitePricing::callAssistantRows).
    $assistRows = rowsNow(InterfaceFlags::CA_TIERS, ['Get ready', 'Go deeper', ...rowsNow(InterfaceFlags::CA_SCREEN_HELP, ['Screen help (looks a month)']),
        'Best model', ...rowsNow('ca_project_folder', ['Project folder'])]);
    $count = 23 + count($assistRows);

    // A row shown as a grid loses its table role in some browsers: the roles are written out, in both frames.
    foreach ([true, false] as $v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);
        $html = (string) $this->get('/pricing')->assertOk()->getContent();
        expect($html)->toContain('<table class="pr-compare pr-compare-plans" role="table">')
            ->toMatch('/<tr role="row">\s*<th scope="row" role="rowheader">/')
            ->toMatch('/<th scope="col" role="columnheader">Pro<\/th>/')
            ->toContain('style="--pr-plans: 3"');
        // Every value names its plan, in the columns' order.
        preg_match_all('/<tr role="row">\s*<th scope="row" role="rowheader">.*?<\/tr>/s', $html, $rows);
        expect($rows[0])->toHaveCount($count);
        foreach ($assistRows as $label) {
            expect($html)->toMatch('/<th scope="row" role="rowheader">\s*'.preg_quote(e($label), '/').'/');
        }
        foreach ($rows[0] as $row) {
            preg_match_all('/<td role="cell" data-plan-name="([^"]*)">/', $row, $names);
            expect($names[1])->toBe(['Free', 'Pro', 'Business']);
        }
    }

    // One plan fewer on offer: two columns, each value still under its own plan's name.
    Plan::query()->where('key', 'business')->update(['on_offer' => false]);
    $html = (string) $this->get('/pricing')->assertOk()->getContent();
    expect($html)->toContain('style="--pr-plans: 2"')
        ->and(substr_count($html, 'data-plan-name="Free"'))->toBe($count)
        ->and(substr_count($html, 'data-plan-name="Pro"'))->toBe($count)
        ->and($html)->not->toContain('data-plan-name="Business"');
    app(InterfaceFlags::class)->set('ui_v2.website', false, 0, [], []);
});
