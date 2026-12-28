<?php

declare(strict_types=1);

use App\Filament\Pages\Madad\Person;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/agreed_world.php';

/*
| The tab Agreed of People & projects (AG-12, design picture 63): the pages both sides said yes to, what changed step by step, and how
| strong each of it is. The words follow the strength: "James said" is not "you agreed".
*/

beforeEach(function (): void {
    ['person' => $this->person, 'file' => $this->file, 'topics' => $this->topics, 'summary' => $this->summary, 'agreement' => $this->agreement, 'later' => $this->later] = agreedStory();
    packDoor();
    pageSwitch(true);
    madadFlag(InterfaceFlags::MD_SIGN, true);
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

/** The words of the tab [$tab], without tags and marks. */
function agreedTabWords(Client $file, string $tab = 'agreed'): string
{
    $html = Livewire::test(Person::class, ['project' => $file->id])->set('tab', $tab)->assertOk()->html();

    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/[\s\x{a0}]+/u'], ['', ' '], html_entity_decode(strip_tags((string) preg_replace(['#<(style|script)\b.*?</\1>#s', '#<#'], ['', ' <'], $html)), ENT_QUOTES)));
}

it('shows the pages, what changed and how strong it is, as picture 63', function (): void {
    expect(agreedTabWords($this->file))
        ->toContain('Agreed 2 Calls and voice notes 3')
        ->toContain('Pages you both said yes to New website for Harbor Foods Agreement · Tue 5 Jan 2027, 4:22 PM Signed by both Open')
        ->toContain('New website for Harbor Foods, version 2 Summary · Tue 5 Jan 2027, 3:40 PM Both confirmed Open')
        // James wrote this day, so it is quoted. What was older than it is not sure: the number of pages that both said in December.
        ->toContain('Look at the page Madad only quotes these lines. Beside them it is not sure of prices and days from calls or older pages. Go live: Monday 18 January 2027 on the page of 5 Jan Open')
        ->not->toContain('Number of pages')
        ->toContain('What changed, step by step')
        ->toContain('How strong is it?')->toContain('James said it only heard')->toContain('Both signed with name and code')
        ->toContain('A new “yes” in a call does not change a page you both said yes to.');
});

it('writes each step with what it was: asked is never agreed', function (): void {
    $words = agreedTabWords($this->file);
    expect($words)->toContain('Website price 5,000 SAR both signed, 5 Jan 4,500 riyals James asked, 10 Jan · not on the page')
        ->not->toContain('Go live Thu 14 Jan')->not->toContain('James agreed')->not->toContain('You agreed');

    // Nobody has looked at it: there is such a word, and no number that looks sure.
    $this->later->update(['verdict' => null, 'confirmed_at' => null]);
    expect(agreedTabWords($this->file))->toContain('not looked at yet James asked, 10 Jan')->not->toContain('4,500');
});

it('leads to the right page', function (): void {
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html();
    expect($html)->toContain("/madad/pages/{$this->agreement}/send")->toContain("/madad/pages/{$this->summary}/answer")
        // What both signed opens where it stands (SignPageTest).
        ->and($this->get("/madad/pages/{$this->agreement}/send")->assertRedirect("/madad/pages/{$this->agreement}/sign")->getStatusCode())->toBe(303)
        ->and($this->get("/madad/pages/{$this->summary}/answer")->getStatusCode())->toBe(200);
});

it('gives a signed page no address while signing is switched off, and it counts as before', function (): void {
    madadFlag(InterfaceFlags::MD_SIGN, false);
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html();
    expect($html)->not->toContain("/madad/pages/{$this->agreement}")->toContain("/madad/pages/{$this->summary}/answer")
        ->and(agreedTabWords($this->file))->toContain('Agreement · Tue 5 Jan 2027, 4:22 PM Signed by both')
        ->and(Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'facts')->html())->not->toContain("/madad/pages/{$this->agreement}");
});

it('gives the apps a page as a proof with its name, and never as a file of the project', function (): void {
    app('auth')->forgetGuards();
    $proofs = [];
    $walk = function (array $part) use (&$walk, &$proofs): void {
        isset($part['page_id']) ? $proofs[] = $part : array_map(fn (mixed $one): mixed => is_array($one) ? $walk($one) : null, $part);
    };
    $walk($this->withToken(Fx::token(Fx::device($this->person)))->getJson("/api/madad/projects/{$this->file->id}")->assertOk()->json());
    expect($proofs)->not->toBe([])->and(array_filter($proofs, fn (array $proof): bool => isset($proof['file_id']) || $proof['kind'] !== 'document' || $proof['name'] === ''))->toBe([]);
});

it('shows what both said in a call, and a day that changed from one page to the next', function (): void {
    ClientAgreement::query()->delete();
    $day = fn (string $day, string $at): string => agreedYesPage($this->file, null, [agreedLine('live', $this->topics['live'], ['date' => $day], 'Go live')], $at);
    $day('2027-01-14', '2027-01-05 15:40');
    $day('2027-01-18', '2027-01-06 10:00');
    expect(agreedTabWords($this->file))->toContain('Agreed 4 Calls and voice notes 3')->toContain('Number of pages: 20 Call · Tue 1 Dec 2026, 3:09 PM · minute 9:10 Both said yes Hear it')
        ->toContain('Go live Thu 14 Jan version 1, 5 Jan Mon 18 Jan version 1, 6 Jan')->not->toContain('Look at the page');
});

it('says of a late yes to an older page that it was on another page', function (): void {
    $price = fn (int $riyals, string $at, string $until = 'yes'): string => agreedYesPage($this->file, null, [agreedLine('n', $this->topics['website'], agreedMoney($riyals), 'Website')], $at, until: $until);
    ClientAgreement::query()->delete();
    $old = $price(4000, '2027-01-06 10:00', 'sent');
    $price(4500, '2027-01-08 10:00');
    test()->travelTo(packTime('2027-01-11 10:00'));
    agreedAnswer($this->file, $old, 'yes');
    test()->travelTo(packTime('2027-01-12 11:00'));
    expect(agreedTabWords($this->file))->toContain('4,000 SAR yes on another page, 11 Jan');
});

it('quotes a line that a person changed, with its page to open, and has it nowhere as sure', function (): void {
    $typed = agreedYesPage($this->file, null, [agreedTyped(agreedLine('n', $this->topics['website'], agreedMoney(5000), 'Website'), ['label' => ['en' => 'New price'], 'value' => agreedMoney(4500)])], '2027-01-11 10:00');
    $words = agreedTabWords($this->file);
    expect($words)->toContain('New price: 4,500 SAR on the page of 11 Jan Open')->not->toContain('What changed, step by step')->not->toContain('Website price 5,000 SAR')
        ->and(Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html())->toContain("/madad/pages/{$typed}/answer")
        ->and(agreedTabWords($this->file, 'facts'))->not->toContain('4,500 SAR');
});

it('says in the first tab what a page is worth, with the page as its proof', function (): void {
    expect(agreedTabWords($this->file, 'facts'))->toContain('Agreement, version 1. James signed. · Tue 5 Jan 2027, 4:22 PM')->toContain('Signed by both');
});

it('has no such tab while the pages are switched off, and says nothing of a page', function (): void {
    pageSwitch(false);
    expect(agreedTabWords($this->file))->not->toContain('Agreed 3')->not->toContain('Pages you both')->not->toContain('New website for Harbor Foods')->not->toContain('18 Jan')->not->toContain('Signed by both');
    // The address of the tab leads to the first one.
    expect(Livewire::withQueryParams(['tab' => 'agreed'])->test(Person::class, ['project' => $this->file->id])->assertOk()->html())->toContain('aria-controls="pp-panel" aria-selected="true"')->not->toContain('pp-tab-agreed');
});

it('is empty in words of its own, and never shows a page that is not agreed', function (): void {
    $file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Omar']);
    foreach (['draft', 'sent', 'changes', 'no', 'back'] as $until) {
        agreedYesPage($file, null, [agreedLine('price', packTopic($file, "t-{$until}", 'price', ['en' => 'Garden']), agreedMoney(7000))], '2027-01-08 10:00', $until);
    }
    expect(agreedTabWords($file))->toContain('Agreed 0')->toContain('Nothing agreed yet A page that you and Omar both said yes to stands here')->not->toContain('7,000');
});

it('shows nothing of another person, not of the same user and not of a colleague', function (): void {
    app('auth')->forgetGuards();
    $other = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $theirs = Client::factory()->create(['user_id' => $other->id, 'name' => 'MARKERTHEIRS']);
    agreedYesPage($theirs, null, [agreedLine('price', packTopic($theirs, 'website', 'price', ['en' => 'MARKERTOPIC']), agreedMoney(9111), 'MARKERTOPIC')], '2027-01-06 10:00');
    $mine = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Omar']);
    agreedYesPage($mine, null, [agreedLine('price', packTopic($mine, 'website', 'price', ['en' => 'MARKERGARDEN']), agreedMoney(8222), 'MARKERGARDEN')], '2027-01-06 10:00');
    $this->actingAs($this->person, 'web');

    expect(agreedTabWords($this->file))->not->toContain('MARKER')->not->toContain('9,111')->not->toContain('8,222')
        ->and(agreedTabWords($mine))->toContain('Agreed 1')->not->toContain('5,000')->not->toContain('Harbor')
        ->and(agreedTabWords($mine, 'facts'))->toContain('MARKERGARDEN 8,222 SAR')->not->toContain('5,000');
    $this->get("/app/people/{$theirs->id}?tab=agreed")->assertNotFound();
});

it('reads in Arabic and Urdu, from the right', function (string $lang, string $title, string $strong): void {
    $this->person->update(['locale' => $lang]);
    app()->setLocale($lang);
    expect(agreedTabWords($this->file))->toContain($title)->toContain($strong)->not->toContain('Both ')->not->toContain('version ');
})->with(['ar' => ['ar', 'صفحات وافق عليها الطرفان', 'ما قوة هذا الاتفاق؟'], 'ur' => ['ur', 'صفحے جن پر دونوں نے ہاں کہی', 'یہ بات کتنی پکی ہے؟']]);

it('changes nothing when it is opened', function (): void {
    $rows = fn (): array => [ClientFact::query()->withoutGlobalScopes()->get()->toArray(), DB::table('client_agreements')->get()->all(), DB::table('client_agreement_events')->count(), $this->file->refresh()->facts_saved_ms];
    $before = $rows();
    agreedTabWords($this->file);
    expect($rows())->toEqual($before);
});
