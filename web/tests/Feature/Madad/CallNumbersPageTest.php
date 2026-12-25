<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallNumbersPage;
use App\Services\Madad\CallNumbers;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Admin › Usage › Calls: how well we hear. Each language alone, with its engines, right, wrong, tries, seconds and money.
*/

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-10 09:00:00', 'UTC'));
    config(['madad.open' => true]);
    Filament::setCurrentPanel('admin');
    $this->admin = Fx::user(['is_super_admin' => true]);
    $row = ['engine' => 'mai-2.5', 'job' => 'ear2', 'tries' => 310, 'within_1200' => 155, 'within_2500' => 279, 'within_6000' => 300, 'no_timeout' => 7, 'no_auth' => 3, 'sound_ms' => 5_400_000, 'cost_micro_usd' => 540_000];
    CallNumbers::count([
        ['language' => 'ur', 'asked' => 320, 'right' => 297, 'wrong' => 3, 'final_checked' => 200, 'final_same' => 190] + $row,
        ['language' => 'ar-AE', 'asked' => 299, 'right' => 299, 'wrong' => 0] + $row,
        ['language' => 'ar-AE', 'engine' => 'soniox-rt-v6', 'job' => 'ear1', 'asked' => 4, 'right' => 0, 'wrong' => 0],
    ], [['language' => 'ur', 'clear' => 310, 'marked' => 6, 'question' => 2, 'unchecked' => 1, 'clear_checked' => 350, 'clear_wrong' => 1, 'red_lines' => 10, 'red_gone_6000' => 9, 'speech_ms' => 1_800_000]], now());
    CallNumbers::count([['language' => 'en', 'asked' => 1, 'right' => 1, 'wrong' => 0] + $row], [], now()->subWeek());
});

/** The page's text from the heading of [$language] to the next one, without tags. */
function numbersOf(string $html, string $language): string
{
    expect(preg_match('/data-language="'.$language.'".*?(?=data-language="|"Not proven yet":|&quot;Not proven yet&quot;|$)/s', $html, $m))->toBe(1);

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags('<i '.$m[0]))));
}

it('shows each language alone: engines, right, wrong, tries, seconds and money', function (): void {
    $html = Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->assertOk()->html();

    expect(numbersOf($html, 'ur'))->toContain('MAI-Transcribe-2 Second ear 297 3 20 99.0% of 300: 97.1 to 99.8% not proven yet 310 50% 90% 97% 10 7 too late 3 key refused 95% of 200 1.5 h $0.5400')
        ->toContain('Wrong without a mark 1 of 350 95% sure: at most 1.35%, not proven yet Shown clear 310')->toContain('6 red, 2 asked')->toContain('Red lines gone in 6 s 90% 9 of 10')->toContain('Speech 30 min')
        ->and(numbersOf($html, 'ar-AE'))->toContain('299 0 0 100.0% of 299: 98.8 to 100.0% 310')->toContain('Wrong without a mark Not known yet: no clear fact was checked later')
        // The live ear first; nobody could tell, so there is no percentage.
        ->toMatch('/Soniox v6, live Live words 0 0 4 — 0 .*MAI-Transcribe-2 Second ear/')
        ->and(substr_count($html, 'data-language='))->toBe(2);
});

it('shows a dash, not 0, for a job that is asked about no facts', function (): void {
    CallNumbers::count([['language' => 'hi', 'engine' => 'claude-sonnet-5-6', 'job' => 'answers', 'tries' => 4, 'within_1200' => 1, 'within_2500' => 2, 'within_6000' => 4, 'cost_micro_usd' => 20_000]], [], now());
    $html = Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->assertOk()->html();

    expect(numbersOf($html, 'hi'))->toContain('Claude Sonnet 5.6 What to say — — — — 4 25% 50% 100% 0 — 0 s $0.0200');
});

it('says on top how often a fact was wrong without a mark, a line for each language, the worst first', function (): void {
    $overview = function (): string {
        $html = Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->html();
        expect(preg_match('/data-overview.*?<ul.*?<\/ul>/s', $html, $m))->toBe(1)->and(strpos($html, 'data-overview'))->toBeLessThan((int) strpos($html, 'data-language='));
        preg_match_all('/href="#(calls-[^"]+)"/', $m[0], $to);
        foreach ($to[1] as $id) {
            expect($html)->toContain('id="'.$id.'"');
        }

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('/^.*?<ul/s', '<ul', $m[0])))));
    };
    expect($overview())->toBe('Urdu 1 of 350 95% sure: at most 1.35%, not proven yet Arabic, Emirates Not known yet: no clear fact was checked later');

    $seen = fn (string $language, int $checked, int $wrong): array => ['language' => $language, 'clear' => $checked, 'clear_checked' => $checked, 'clear_wrong' => $wrong];
    CallNumbers::count([], [$seen('en', 1000, 0), $seen('ar-SA', 200, 4), $seen('ar-QA', 50, 0)], now());
    // 4 of 200 is the worst; of those without a mistake the one that says less comes first.
    expect($overview())->toMatch('/^Arabic, Saudi Arabia 4 of 200 .* Urdu 1 of 350 .* Arabic, Qatar 0 of 50 .* English 0 of 1,000 95% sure: at most 0\.30%, proven Arabic, Emirates Not known yet/');
});

it('needs no such list for one language alone', function (): void {
    $page = Livewire::actingAs($this->admin)->test(CallNumbersPage::class);
    expect($page->set('filters.week', '2027-03-01')->html())->toContain('data-language="en"')->not->toContain('data-overview');
});

it('has no line for all languages together', function (): void {
    $html = Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->html();

    // 297 + 299 right, 619 asked, 620 tries, US$1.08: no sum over languages stands on the page.
    expect(numbersOf($html, 'ur').numbersOf($html, 'ar-AE'))->not->toContain('596')->not->toContain('620')->not->toContain('1.08')->not->toContain('619')->not->toMatch('/All languages|Total|Average/i')->and($html)->not->toContain('All languages');
});

it('shows the week that is chosen, and this one for a week that is not on the list', function (): void {
    $page = Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->assertSee('8 March 2027 (this week)');
    expect($page->set('filters.week', '2027-03-01')->html())->toContain('data-language="en"')->not->toContain('data-language="ur"')
        ->and($page->set('filters.week', '2027-02-22')->html())->toContain('Nothing was counted in this week.')
        ->and($page->set('filters.week', "x' or 1=1")->html())->toContain('data-language="ur"');
});

it('is for the super admin only, and only while the door is open', function (): void {
    Livewire::actingAs(Fx::user())->test(CallNumbersPage::class)->assertForbidden();
    config(['madad.open' => false]);
    Livewire::actingAs($this->admin)->test(CallNumbersPage::class)->assertForbidden();
    expect(CallNumbersPage::canAccess())->toBeFalse();
});
