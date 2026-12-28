<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallAiSteps;
use App\Models\AuditEvent;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\LanguageSwitch;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/*
 * Admin › AI in calls, the languages: each of the five kinds of talk is opened for customers alone. All are closed at the start, a
 * change asks "Confirm it's you" and stands in the audit log, and an old page never opens one again.
 */

uses(AdminTestHelpers::class);

beforeEach(function () {
    config(['madad.open' => true]);
    $this->provesOnSignIn = true;
    $this->freezeSecond();
    $this->openPage = function (): object {
        Filament::setCurrentPanel('admin');

        return $this->panelComponent(CallAiSteps::class)->assertOk();
    };
    $this->open = fn (): array => array_values(array_filter(array_keys(LanguageSwitch::KINDS), app(LanguageSwitch::class)->isOpen(...)));
    $this->logged = fn (): array => AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all();
});

it('shows five closed kinds of talk at the start, and says what stops, for whom, and what goes on', function () {
    $this->signInAsAdmin();
    $page = ($this->openPage)();
    foreach (array_keys(LanguageSwitch::KINDS) as $kind) {
        $page->assertSet("data.languages.{$kind}", false)->assertFormFieldEnabled("languages.{$kind}");
    }
    $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page->html())));

    expect($text)->toContain('Languages open for customers')->toContain('Arabic with English')->toContain('Urdu with English')
        ->toContain('The normal captions and the recording go on.')->toContain('You and our test accounts keep every language.')
        ->and(strpos($text, 'Madad in calls'))->toBeLessThan(strpos($text, 'Languages open for customers'));
});

it('opens and closes one kind and leaves the others, with a line in the log', function (string $kind) {
    $this->signInAsAdmin();
    ($this->openPage)()->fillForm(["languages.{$kind}" => true])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(($this->open)())->toBe([$kind])->and(app(CallSwitch::class)->on())->toBeFalse();

    ($this->openPage)()->assertSet("data.languages.{$kind}", true)->fillForm(["languages.{$kind}" => false])->call('save')->assertNotified('Saved');
    $name = LanguageSwitch::KINDS[$kind];
    expect(($this->open)())->toBe([])->and(($this->logged)())->toBe(["AI in calls: {$name} for customers closed → open", "AI in calls: {$name} for customers open → closed"]);
})->with(array_keys(LanguageSwitch::KINDS));

it('never opens again from an old page what somebody closed meanwhile', function () {
    $this->signInAsAdmin();
    app(LanguageSwitch::class)->set('ur', true);
    $old = ($this->openPage)()->assertSet('data.languages.ur', true);
    app(LanguageSwitch::class)->set('ur', false);

    $old->fillForm(['languages.en' => true])->call('save')->assertNotified('Saved');
    expect(($this->open)())->toBe(['en']);
});

it('changes nothing before "Confirm it\'s you"', function () {
    $this->provesOnSignIn = false;
    $this->signInAsAdmin();
    ($this->openPage)()->fillForm(['languages.en' => true])->call('save')->assertHasFormErrors();
    expect(($this->open)())->toBe([])->and(($this->logged)())->toBe([]);
});

it('has Urdu for each of its sentences and for each kind of talk', function () {
    $this->signInAsAdmin();
    App::setLocale('ur');
    $urdu = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(($this->openPage)()->html())));

    foreach ([...array_values(CallAiSteps::LANGUAGES), ...array_values(LanguageSwitch::KINDS)] as $sentence) {
        expect(__($sentence, [], 'ur'))->toMatch('/\p{Arabic}/u')->and($urdu)->toContain(__($sentence, [], 'ur'));
    }
    foreach (CallAiSteps::LANGUAGES as $sentence) {
        expect($urdu)->not->toContain($sentence);
    }
});
