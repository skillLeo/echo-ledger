<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\ContactsRelationManager;
use App\Filament\Support\PhoneText;
use App\Models\ClientContact;
use App\Services\InterfaceFlags;
use App\Services\Projects\FilingRules;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Phone numbers on the Urdu console. A bare number has no direction, so a right-to-left line shows its groups in the
 * opposite order: "1234567 300 92+". Each place that shows one keeps it left to right.
 */

const PHONE_URDU_SHOWN = '<bdi dir="ltr">+92 300 1234567</bdi>';

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    foreach (InterfaceFlags::UI_V2 as $flag) { // the console reads Urdu in its new frame
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    Filament::setCurrentPanel('app');
    $owner = Fx::user(['name' => 'Bilal Qureshi']);
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $this->owner = $owner->fresh();
    $this->actingAs($this->owner, 'web');
    $this->project = Fx::client($this->owner, 'Acme Holdings');
    app()->setLocale('ur');
});

afterEach(function () {
    app()->setLocale('en');
    Fx::cleanupDisks();
});

/** The page without Livewire's block markers. */
function phoneUrduHtml(string $html): string
{
    return (string) preg_replace('/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '', $html);
}

it('writes a number left to right, escaped, with nothing added to its text', function () {
    expect(PhoneText::html('+92 300 1234567')->toHtml())->toBe(PHONE_URDU_SHOWN)
        ->and(strip_tags(PhoneText::html('+92 300 1234567')->toHtml()))->toBe('+92 300 1234567')
        ->and(PhoneText::html('<b>1</b>')->toHtml())->toBe('<bdi dir="ltr">&lt;b&gt;1&lt;/b&gt;</bdi>')
        ->and((string) PhoneText::caller('احمد <i>', '+92 300 1234567'))->toBe('احمد &lt;i&gt; ('.PHONE_URDU_SHOWN.')')
        ->and((string) PhoneText::caller(null, '+92 300 1234567'))->toBe('('.PHONE_URDU_SHOWN.')')
        ->and(PhoneText::caller('Ahmed & Co', null))->toBe('Ahmed & Co')
        ->and(PhoneText::caller(null, null))->toBe('');
});

it('shows a contact\'s number left to right on the project\'s page, and still finds it', function () {
    $contacts = collect(['Zara Malik' => '+92 300 1234567', 'Omar Khan' => '+92 321 7654321', 'Sana Iqbal' => null])
        ->map(fn (?string $phone, string $name): ClientContact => ClientContact::query()->create(['client_id' => $this->project->id, 'name' => $name, 'phone' => $phone]));

    $list = Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => EditClient::class])
        ->assertCanSeeTableRecords($contacts->values());
    expect($list->html())->toContain(PHONE_URDU_SHOWN)->toContain('<bdi dir="ltr">+92 321 7654321</bdi>');

    $list->searchTable('300 1234567')
        ->assertCanSeeTableRecords([$contacts['Zara Malik']])
        ->assertCanNotSeeTableRecords([$contacts['Omar Khan'], $contacts['Sana Iqbal']]);
});

it('shows a contact\'s number escaped', function () {
    ClientContact::query()->create(['client_id' => $this->project->id, 'name' => 'Zara Malik', 'phone' => '<img src=x onerror=a()>']);

    $html = Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => EditClient::class])->html();

    expect($html)->toContain('<bdi dir="ltr">&lt;img src=x onerror=a()&gt;</bdi>')->not->toContain('<img src=x');
});

it('shows the caller\'s number left to right after an Urdu name on the recording\'s page', function (bool $library) {
    app(InterfaceFlags::class)->set('ui_v2.library', $library, 0, [], [], $library ? 'everyone' : 'off');
    $call = Fx::session($this->owner, Fx::device($this->owner), ['title' => 'Weekly call', 'source_app' => SourceApp::PhoneCall,
        'caller_name' => 'احمد خان', 'caller_number' => '+92 300 1234567', 'caller_source' => 'contacts']);

    $html = phoneUrduHtml((string) $this->get("/app/sessions/{$call->id}")->assertOk()->getContent());

    expect($html)->toContain('lang="ur"')->toContain('احمد خان ('.PHONE_URDU_SHOWN.')')
        ->not->toContain('(+92 300 1234567)');
})->with(['the new recording page' => true, 'the page before it' => false]);

it('shows a filing rule\'s number left to right, and takes one typed the same way', function () {
    app(FilingRules::class)->add($this->project, 'contact', '+92 300 1234567');
    app(FilingRules::class)->add($this->project, 'title', 'Weekly sync');
    $input = fn (string $html): string => preg_match('/<input id="rule-value"[^>]*>/', $html, $m) === 1 ? $m[0] : '';

    $page = Livewire::test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'rules')->set('ruleKind', 'title');
    expect(phoneUrduHtml($page->html()))->toContain('<span class="el-row-title">'.PHONE_URDU_SHOWN.'</span>')
        ->toContain('<span class="el-row-title">Weekly sync</span>');
    expect($input($page->html()))->not->toBe('')->not->toContain('dir=');

    $page->set('ruleKind', 'contact');
    expect($input($page->html()))->toContain(' dir="ltr"')->toContain('+92 300 1234567');
});

it('takes a filing rule\'s number left to right in the redesigned project\'s Settings too', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, true, 0, [], [], 'everyone');
    app(FilingRules::class)->add($this->project, 'contact', '+92 300 1234567');

    $html = phoneUrduHtml(Livewire::test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'settings')->set('ruleKind', 'contact')->html());

    expect($html)->toMatch('/<input id="rule-value"[^>]* dir="ltr"/')
        // The list's own words choose their direction: a number alone is left to right.
        ->toContain('<span class="v2-ps-label" dir="auto">+92 300 1234567</span>');
});

it('names an untitled call by its number, the number in its own direction', function () {
    $call = Fx::session($this->owner, null, ['title' => null, 'source_app' => SourceApp::PhoneCall, 'caller_name' => null, 'caller_number' => '+92 300 1234567']);

    expect($call->fresh()->displayTitle())->toContain("\u{2068}+92 300 1234567\u{2069}");
});
