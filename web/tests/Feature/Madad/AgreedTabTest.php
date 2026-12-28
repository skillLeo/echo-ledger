<?php

declare(strict_types=1);

use App\Filament\Pages\Madad\Person;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/agreed_world.php';

/*
| The tab Agreed of People & projects (AG-12, design picture 63): the pages both sides said yes to, what both said yes to in a call, and
| the newest page word for word. It never says which price counts.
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

it('shows the pages, and the newest one word for word', function (): void {
    expect(agreedTabWords($this->file))
        ->toContain('Agreed 4 Calls and voice notes 3')
        ->toContain('Pages you both said yes to New website for Harbor Foods Agreement · Tue 5 Jan 2027, 4:22 PM Signed by both Open')
        ->toContain('New website for Harbor Foods, version 2 Summary · Tue 5 Jan 2027, 3:40 PM Both confirmed Open')
        // What both said in a call stays what it was, beside the page.
        ->toContain('Website price: 5,000 riyals Call · Tue 1 Dec 2026, 3:14 PM · minute 14:32 Both said yes Hear it')
        ->toContain('Number of pages: 20 Call · Tue 1 Dec 2026, 3:09 PM · minute 9:10 Both said yes Hear it')
        ->toContain('On the page of 5 Jan Madad only quotes this page. Open it to be sure. Website price: 5,000 SAR Go live: Monday 18 January 2027 Logo payment: ')
        ->not->toContain('How strong')->not->toContain('step by step')->not->toContain('Thursday 14 January');
});

it('shows a price that was only asked for in a call nowhere on it', function (): void {
    expect(agreedTabWords($this->file))->not->toContain('4,500')->not->toContain('James asked');
});

it('shows what the other side asks for on a newer page beside the quote, with the page to answer', function (): void {
    $asked = agreedYesPage($this->file, null, [agreedLine('n', $this->topics['website'], agreedMoney(5000), 'Website')], '2027-01-11 10:00', 'changes');
    expect(agreedTabWords($this->file))->toContain('Website price: 5,000 SAR')->toContain('James asks for Website: 4,500 SAR Open')
        ->and(Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html())->toContain("/madad/pages/{$asked}/answer");
});

it('leads to the right page', function (): void {
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html();
    expect($html)->toContain("/madad/pages/{$this->agreement}/send")->toContain("/madad/pages/{$this->summary}/answer")
        // What both signed opens where it stands (SignPageTest).
        ->and($this->get("/madad/pages/{$this->agreement}/send")->assertRedirect("/madad/pages/{$this->agreement}/sign")->getStatusCode())->toBe(303)
        ->and($this->get("/madad/pages/{$this->summary}/answer")->getStatusCode())->toBe(200);
});

it('gives a signed page no address while signing is switched off, and still quotes it', function (): void {
    madadFlag(InterfaceFlags::MD_SIGN, false);
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->set('tab', 'agreed')->html();
    expect($html)->not->toContain("/madad/pages/{$this->agreement}")->toContain("/madad/pages/{$this->summary}/answer")
        ->and(agreedTabWords($this->file))->toContain('Agreement · Tue 5 Jan 2027, 4:22 PM Signed by both')->toContain('Website price: 5,000 SAR');
});

it('says in the first tab only what the calls say, and gives the apps no page as a proof', function (): void {
    expect(agreedTabWords($this->file, 'facts'))->not->toContain('Agreement, version')->not->toContain('Signed by both')->not->toContain('18 Jan')->not->toContain('5,000 SAR signed');
    app('auth')->forgetGuards();
    $json = (string) $this->withToken(Fx::token(Fx::device($this->person)))->getJson("/api/madad/projects/{$this->file->id}")->assertOk()->getContent();
    expect($json)->not->toContain('page_id')->not->toContain('strength')->not->toContain($this->agreement)->not->toContain($this->summary);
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
        ->and(agreedTabWords($mine))->toContain('MARKERGARDEN: 8,222 SAR');
    $this->get("/app/people/{$theirs->id}?tab=agreed")->assertNotFound();
});

it('reads in Arabic and Urdu, from the right', function (string $lang, string $title, string $quoted): void {
    $this->person->update(['locale' => $lang]);
    app()->setLocale($lang);
    expect(agreedTabWords($this->file))->toContain($title)->toContain($quoted)->not->toContain('Both ')->not->toContain('version ');
})->with(['ar' => ['ar', 'صفحات وافق عليها الطرفان', 'افتحها لتتأكد.'], 'ur' => ['ur', 'صفحے جن پر دونوں نے ہاں کہی', 'یقین کے لیے اسے کھولیں۔']]);

it('changes nothing when it is opened', function (): void {
    $rows = fn (): array => [ClientFact::query()->withoutGlobalScopes()->get()->toArray(), DB::table('client_agreements')->get()->all(), DB::table('client_agreement_events')->count(), $this->file->refresh()->facts_saved_ms];
    $before = $rows();
    agreedTabWords($this->file);
    expect($rows())->toEqual($before);
});
