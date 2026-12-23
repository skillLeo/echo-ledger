<?php

declare(strict_types=1);

use App\Services\InterfaceFlags;
use App\Support\AssistName;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * V23-04 and CA-A7 (docs/PLAN_CALL_ASSISTANT.md D1, D9, D10): the assistant's new name, "Call Assistant", behind the
 * ca_names interface flag (contract 2.0.0-av: off, or everyone). The console says it to the people the flag is on for
 * and "Live Assist" to everyone else (App\Support\AssistName; the console's own pages in AssistConsoleTest); the website
 * and the legal pages say it only once the flag is on for everyone. Whatever the flag: the interview reminder ("Some
 * interviews don't allow AI help. Check the rules.") is gone from the home pages, the pricing card and
 * /interview-coach, whose FAQ alone answers it (D9); the Terms carry the one responsibility line; and the website says
 * screen shares in D10's words only.
 */

/** Turns ca_names on for everyone, or off with [$people] (user ids) on its list. */
function caNames(bool $everyone, array $people = []): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, $everyone, 0, [], $people);
}

/** [$path]'s page as text, entities decoded. */
function caPage(string $path): string
{
    return html_entity_decode((string) test()->get($path)->assertOk()->getContent(), ENT_QUOTES);
}

/**
 * Every string the app and the views hand AssistName, written with the new name, with the old one it falls back to.
 *
 * @return array<string, array{string, string}> [new, old], by both
 */
function caNamedStrings(): array
{
    $files = [...File::allFiles(app_path()), ...File::allFiles(resource_path('views'))];
    $quoted = "'((?:[^'\\\\]|\\\\.)*)'|\"([^\"]*)\"";
    $strings = [];
    foreach ($files as $file) {
        $source = (string) file_get_contents($file->getPathname());
        // AssistName::t/key/site('…'), and the meters' $name('…'), which call AssistName::t.
        preg_match_all('/(?:AssistName::(?:t|key|site)|\$name)\(\s*(?:'.$quoted.')(?:\s*,\s*(?:'.$quoted.'))?/', $source, $found, PREG_SET_ORDER);
        foreach ($found as $match) {
            $new = stripslashes(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''));
            $old = stripslashes(($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''));
            if (str_contains($new, AssistName::NEW)) {
                $old = $old !== '' ? $old : AssistName::old($new);
                $strings[$new.' | '.$old] = [$new, $old];
            }
        }
    }

    return $strings;
}

it('gives each person the name the flag says, and the website the new one only once it is on for everyone', function () {
    // From off, as the owner finds it (the flags-on run turns it on for everyone first).
    caNames(false);
    $listed = Fx::user();
    $other = Fx::user();
    expect(InterfaceFlags::names())->toContain('ca_names')->and(InterfaceFlags::hasOptIn('ca_names'))->toBeFalse()
        ->and(AssistName::key('Call Assistant sessions', $listed))->toBe('Live Assist sessions')
        ->and(AssistName::t('Call Assistant: :time left', ['time' => '5 min'], $listed))->toBe('Live Assist: 5 min left')
        ->and(AssistName::onSite())->toBeFalse();

    caNames(false, [$listed->id]);
    expect(AssistName::key('Call Assistant sessions', $listed))->toBe('Call Assistant sessions')
        ->and(AssistName::key('Call Assistant sessions', $other))->toBe('Live Assist sessions')
        // Nobody signed in (the website): the old name, and the website follows only "everyone".
        ->and(AssistName::isNew())->toBeFalse()
        ->and(AssistName::onSite())->toBeFalse()
        ->and(AssistName::site('Call Assistant', 'Interview coach'))->toBe('Interview coach');

    caNames(true);
    expect(AssistName::key('Call Assistant sessions', $other))->toBe('Call Assistant sessions')
        ->and(AssistName::onSite())->toBeTrue()
        ->and(AssistName::site('Call Assistant', 'Interview coach'))->toBe('Call Assistant');
});

it('has both names of every string it picks between in Urdu, each in its own name', function () {
    $ur = json_decode((string) file_get_contents(lang_path('ur.json')), true);
    $strings = caNamedStrings();
    // The console's pages, the meters (Plan & billing › This month), the website and the pricing rows at least.
    expect(count($strings))->toBeGreaterThanOrEqual(30)
        ->and($strings)->toHaveKeys(['Call Assistant | Live Assist', 'Call Assistant | Interview coach', 'Call Assistant in calls, :value | Live Assist in calls, :value']);

    $missing = [];
    foreach ($strings as [$new, $old]) {
        foreach ([$new, $old] as $key) {
            if (! array_key_exists($key, $ur)) {
                $missing[] = $key;
            }
        }
        if (array_key_exists($new, $ur) && array_key_exists($old, $ur) && $old !== 'Interview coach') {
            expect($ur[$new])->toContain('کال اسسٹنٹ')->not->toContain('لائیو اسسٹ')
                ->and($ur[$old])->toContain('لائیو اسسٹ')->not->toContain('کال اسسٹنٹ');
        }
    }
    expect($missing)->toBe([]);
});

it('writes every name the new way in the views, the help and the language files: the old one comes only from AssistName', function () {
    $found = [];
    foreach ([...File::allFiles(resource_path('views')), ...File::allFiles(lang_path())] as $file) {
        if (! str_ends_with($file->getPathname(), 'ur.json') && str_contains((string) file_get_contents($file->getPathname()), 'Live Assist')) {
            $found[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }
    // The legal pages pick the name once, at the top, as AssistName::onSite() says.
    expect($found)->toBe(['resources/views/legal/privacy.blade.php', 'resources/views/legal/terms.blade.php']);
    foreach ($found as $file) {
        expect(substr_count((string) file_get_contents(base_path($file)), 'Live Assist'))->toBe(1)
            ->and((string) file_get_contents(base_path($file)))->toContain("\$assist = \\App\\Support\\AssistName::onSite() ? 'Call Assistant' : 'Live Assist';");
    }

    // The help names the old one once, until the flag is on for everyone.
    $help = (string) file_get_contents(resource_path('help/user-guide.md'));
    expect(substr_count($help, 'Live Assist'))->toBe(1)->and($help)->toContain('(Live Assist until the new name reaches your');
});

describe('the website while ca_names is off (or on only for the admin\'s lists)', function () {
    beforeEach(fn () => caNames(false));

    it('keeps the old name and the Interview coach link, with D9\'s changes all the same', function () {
        // A person on the list, signed in, still sees the website as everyone does.
        $listed = Fx::user();
        caNames(false, [$listed->id]);
        $this->actingAs($listed, 'web');

        $coach = caPage('/interview-coach');
        expect($coach)->toContain('<title>Live Assist: help in interviews and client calls')
            ->toContain('<h1 id="s-coach-title" class="s-display">Live Assist: help in interviews and client calls</h1>')
            ->toContain('>Interview coach</a>')
            ->toContain('Live Assist reads them first, so its suggestions fit you.')
            ->toContain('Can I use it in a job interview?')
            ->not->toContain('Call Assistant')
            ->not->toContain("Some interviews don't allow AI help. Check the rules.");

        $home = caPage('/');
        expect($home)->toContain('Live Assist: help in interviews and client calls')->toContain('more Live Assist time')
            ->not->toContain('Call Assistant')->not->toContain('Can I use it in a job interview?')
            ->not->toContain("Some interviews don't allow AI help. Check the rules.");

        foreach ([route('legal.privacy'), route('legal.terms'), route('site.security')] as $page) {
            expect(caPage($page))->toContain('Live Assist')->not->toContain('Call Assistant');
        }
    });

    it('reads in Urdu in the old name', function () {
        expect(caPage('/interview-coach?lang=ur'))->toContain('لائیو اسسٹ: انٹرویوز اور کلائنٹ کالز میں مدد')
            ->toContain('کیا میں اسے نوکری کے انٹرویو میں استعمال کر سکتا ہوں؟')
            ->not->toContain('کال اسسٹنٹ');
    });
});

describe('the website once ca_names is on for everyone', function () {
    beforeEach(fn () => caNames(true));

    it('says Call Assistant everywhere, the nav and the legal pages too', function () {
        $title = 'Call Assistant: help in interviews and client calls';
        $coach = caPage('/interview-coach');
        expect($coach)->toContain('<title>'.$title)->toContain('<h1 id="s-coach-title" class="s-display">'.$title.'</h1>')->toContain('>Call Assistant</a>')
            ->toContain('Can I use it in a job interview?')
            ->toContain("Use it only where it's allowed: follow each company's rules. Many people use Practice to get ready, then use the Assistant in their client calls and meetings.")
            ->not->toContain('Live Assist')->not->toContain('Interview coach');

        expect(caPage('/'))->toContain($title)->toContain('more Call Assistant time')->not->toContain('Live Assist')
            ->not->toContain('Can I use it in a job interview?');

        $privacy = caPage(route('legal.privacy'));
        expect($privacy)->toContain('<strong>Call Assistant:</strong>')
            ->toContain('Unless you make it visible, its card is private in screen shares: only you can see it.')
            ->toContain('Last changed December 22, 2026')
            ->not->toContain('Live Assist');
        expect(caPage(route('legal.terms')))->toContain('Call Assistant time a month')->toContain('Last changed December 21, 2026')
            ->not->toContain('Live Assist');
        expect(caPage(route('site.security')))->toContain('the Call Assistant card and captions stay out of the screen you share')
            ->not->toContain('Live Assist');
    });

    it('reads in Urdu in the new name', function () {
        expect(caPage('/interview-coach?lang=ur'))->toContain('کال اسسٹنٹ: انٹرویوز اور کلائنٹ کالز میں مدد')
            ->toContain('کیا میں اسے نوکری کے انٹرویو میں استعمال کر سکتا ہوں؟')
            ->not->toContain('لائیو اسسٹ');
    });
});

it('drops the interview reminder from the home pages and the pricing card, and the home page\'s interview answer (D9)', function () {
    $reminder = "Some interviews don't allow AI help. Check the rules.";
    foreach (['site/home.blade.php', 'site/v2/home.blade.php', 'site/interview-coach.blade.php', 'site/partials/pricing.blade.php', 'site/partials/home-faq.blade.php'] as $view) {
        $source = (string) file_get_contents(resource_path('views/'.$view));
        expect($source)->not->toContain($reminder)->not->toContain("Some interviews don\\'t allow AI help")->not->toContain('check the rules');
    }
    // The job-interview answer lives on /interview-coach only.
    expect((string) file_get_contents(resource_path('views/site/partials/home-faq.blade.php')))->not->toContain('Can I use it in a job interview?')
        ->and((string) file_get_contents(resource_path('views/site/interview-coach.blade.php')))->toContain('Can I use it in a job interview?');

    $pricing = (string) file_get_contents(resource_path('views/site/partials/pricing.blade.php'));
    expect($pricing)->toContain("AssistName::site('What is Call Assistant?')")->not->toContain('Live Assist');
});

it('puts the responsibility line in the Terms, and says screen shares only in D10\'s words', function () {
    $terms = caPage(route('legal.terms'));
    expect($terms)->toContain('You are responsible for following the rules of every call, meeting and interview you use')
        ->toContain('and the law where you and the other people are.')
        ->not->toContain('Check their rules');

    expect(caPage(route('site.security')))->toContain("Like a presenter's notes, the live help is for you.");

    // Never the words D10 rules out, anywhere on the website, the legal pages or in their Urdu.
    $site = '';
    foreach ([...File::allFiles(resource_path('views/site')), ...File::allFiles(resource_path('views/legal'))] as $file) {
        $site .= strtolower((string) file_get_contents($file->getPathname()));
    }
    foreach (['undetectable', 'invisible', 'stealth', 'cheat'] as $word) {
        expect($site)->not->toContain($word);
    }
    // Screen-share privacy is no selling point on the interview page, the home pages or the pricing card.
    foreach (['site/interview-coach.blade.php', 'site/home.blade.php', 'site/v2/home.blade.php', 'site/partials/pricing.blade.php'] as $view) {
        expect(strtolower((string) file_get_contents(resource_path('views/'.$view))))->not->toContain('screen share');
    }
});
