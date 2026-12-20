<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 * V23-04 and CA-A7 (docs/PLAN_CALL_ASSISTANT.md D1, D9, D10): the web says "Call Assistant", never "Live Assist", on
 * every console page, the website, the legal pages and the help; the interview reminder ("Some interviews don't allow
 * AI help. Check the rules.") is gone from the home pages, the pricing card and /interview-coach, which keep one FAQ
 * answer instead; the Terms carry the one responsibility line; and the website says screen shares in D10's words only.
 */

/** Every view and language file, and the help guide. */
function callAssistantScanned(): array
{
    $files = [...File::allFiles(resource_path('views')), ...File::allFiles(lang_path())];

    return [...array_map(fn (SplFileInfo $f): string => $f->getPathname(), $files), resource_path('help/user-guide.md')];
}

it('leaves no "Live Assist" in the views, the help or the language files, but the Urdu keys kept for the apps', function () {
    $found = [];
    foreach (callAssistantScanned() as $file) {
        if (str_ends_with($file, 'ur.json')) {
            continue;
        }
        if (str_contains((string) file_get_contents($file), 'Live Assist')) {
            $found[] = str_replace(base_path().'/', '', $file);
        }
    }
    // The console's meter and the plan field (Settings › Profile, Admin › Plans) follow with screen help's branch.
    expect(array_values(array_diff($found, ['resources/views/filament/settings/pages/profile.blade.php'])))->toBe([]);

    // lang/ur.json keeps the old keys beside the new ones until the desktop's rename merges (V23-34 removes them).
    $ur = json_decode((string) file_get_contents(lang_path('ur.json')), true);
    foreach ($ur as $key => $value) {
        if (str_contains((string) $key, 'Live Assist')) {
            $new = str_replace('Live Assist', 'Call Assistant', (string) $key);
            if (array_key_exists($new, $ur)) {
                expect($ur[$new])->toContain('کال اسسٹنٹ')->not->toContain('لائیو اسسٹ');
            }
        }
    }
    expect($ur['Call Assistant'] ?? null)->toBe('کال اسسٹنٹ');
});

it('names Call Assistant on the home pages, /interview-coach and the pricing FAQ, without the interview reminder', function () {
    $reminder = "Some interviews don't allow AI help. Check the rules.";
    $title = 'Call Assistant: help in interviews and client calls';
    foreach (['site/home.blade.php', 'site/v2/home.blade.php', 'site/interview-coach.blade.php', 'site/partials/pricing.blade.php'] as $view) {
        $source = (string) file_get_contents(resource_path('views/'.$view));
        expect($source)->not->toContain($reminder)->not->toContain("Some interviews don\\'t allow AI help")->not->toContain('check the rules');
    }

    $coach = $this->get('/interview-coach')->assertOk();
    $html = html_entity_decode((string) $coach->getContent(), ENT_QUOTES);
    expect($html)->toContain($title)->toContain('<title>'.$title)
        ->toContain('Can I use it in a job interview?')
        ->toContain("You decide where you use it. Follow each company's rules. Many people use Practice first, then use the Assistant in their client calls and meetings.")
        ->not->toContain($reminder)->not->toContain('Live Assist')->not->toContain('Interview coach');
});

it('keeps the one FAQ answer on the home page and drops the reminder from the pricing FAQ', function () {
    $home = html_entity_decode((string) $this->get('/')->assertOk()->getContent(), ENT_QUOTES);
    expect($home)->toContain('Call Assistant')->not->toContain('Live Assist')
        ->not->toContain("Some interviews don't allow AI help. Check the rules.");

    $faq = (string) file_get_contents(resource_path('views/site/partials/home-faq.blade.php'));
    expect($faq)->toContain('Can I use it in a job interview?');

    $pricing = (string) file_get_contents(resource_path('views/site/partials/pricing.blade.php'));
    expect($pricing)->toContain("__('What is Call Assistant?')")->not->toContain('Live Assist');
});

it('puts the responsibility line in the Terms, and says screen shares only in D10\'s words', function () {
    $terms = html_entity_decode((string) $this->get(route('legal.terms'))->assertOk()->getContent(), ENT_QUOTES);
    expect($terms)->toContain('You are responsible for following the rules of every call, meeting and interview you use')
        ->toContain('and the law where you and the other people are.')
        ->not->toContain('Live Assist')->not->toContain('Check their rules');

    $security = html_entity_decode((string) $this->get(route('site.security'))->assertOk()->getContent(), ENT_QUOTES);
    expect($security)->toContain('Private in screen shares. Only you can see it.');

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

it('shows Call Assistant in Urdu on /interview-coach', function () {
    $html = html_entity_decode((string) $this->get('/interview-coach?lang=ur')->assertOk()->getContent(), ENT_QUOTES);

    expect($html)->toContain('کال اسسٹنٹ: انٹرویوز اور کلائنٹ کالز میں مدد')
        ->toContain('کیا میں اسے نوکری کے انٹرویو میں استعمال کر سکتا ہوں؟')
        ->not->toContain('لائیو اسسٹ');
})->skip(fn () => ! str_contains((string) file_get_contents(resource_path('views/site/interview-coach.blade.php')), "'languages', 'en ur'"), 'the page is English only');
