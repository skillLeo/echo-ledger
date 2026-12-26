<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallAiSteps;
use App\Models\AuditEvent;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/*
 * Admin › AI in calls, the first row: the one switch for all of Madad in calls. It is off at the start, asks "Confirm it's you"
 * both ways, stands in the audit log, and an old page never switches it back.
 */

require_once __DIR__.'/Support/open_engines.php';

uses(AdminTestHelpers::class);

beforeEach(function () {
    config(['madad.open' => true]);
    $this->provesOnSignIn = true;
    $this->freezeSecond();
    $this->openPage = function (): object {
        Filament::setCurrentPanel('admin');

        return $this->panelComponent(CallAiSteps::class)->assertOk();
    };
    $this->text = fn (object $page): string => (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page->html())));
    $this->logged = fn (): array => AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all();
});

it('stands above every kind of question, off at the start, and says what stops and what goes on', function () {
    $this->signInAsAdmin();
    $page = ($this->openPage)()->assertSet('data.in_calls', false)->assertFormFieldEnabled('in_calls');
    $text = ($this->text)($page);

    expect(strpos($text, 'Madad in calls'))->toBeInt()->toBeLessThan(strpos($text, (string) app(AiSteps::class)->row(app(AiSteps::class)->ids()[0])['name']))
        ->and($text)->toContain('the translated captions and the checks by code too')->toContain('none of the questions below is asked')
        ->toContain('within a minute')->toContain('The normal captions and the recording go on.')->not->toContain('Changed by');
});

it('is switched on and off, and says who did it and when, also in the log', function () {
    $admin = $this->signInAsAdmin(['name' => 'Ada Admin']);

    $page = ($this->openPage)()->fillForm(['in_calls' => true])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(app(CallSwitch::class)->row())->toBe(['on' => true, 'by' => $admin->id, 'at' => now()->toIso8601String()])
        ->and(($this->text)($page))->toContain('Changed by Ada Admin on ');

    ($this->openPage)()->assertSet('data.in_calls', true)->fillForm(['in_calls' => false])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(app(CallSwitch::class)->on())->toBeFalse()->and(($this->logged)())->toBe(['AI in calls: Madad in calls off → on', 'AI in calls: Madad in calls on → off']);
});

it('has a line of its own in the log beside what else was changed, and leaves the rows as they are', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['in_calls' => true, 'asks' => ['first_look' => ['on' => true]]])->call('save')->assertHasNoFormErrors();
    expect(($this->logged)())->toBe(['AI in calls: Madad in calls off → on', 'AI in calls: First look off → on, 3.5 s, 1000 questions, 320 cents']);

    ($this->openPage)()->fillForm(['in_calls' => false])->call('save')->assertHasNoFormErrors();
    expect(app(AiSteps::class)->row('sentence')['on'])->toBeTrue()->and(app(AiSteps::class)->row('first_look')['on'])->toBeTrue();
});

it('is switched off while a kind that is on has its model off', function () {
    openEngines();
    app(CallSwitch::class)->set(true, 0);
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    app(Engines::class)->set('claude-opus-5-5', false, 4000, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['in_calls' => false])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(app(CallSwitch::class)->on())->toBeFalse()->and(app(AiSteps::class)->row('sentence')['on'])->toBeTrue();
});

it('writes nothing when it was not changed', function () {
    app(CallSwitch::class)->set(true, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');
    expect(app(CallSwitch::class)->row()['by'])->toBe(0)->and(($this->logged)())->toBe([]);
});

it('asks for the proof before it goes on and before it goes off', function (bool $on) {
    app(CallSwitch::class)->set(! $on, 0);
    $this->provesOnSignIn = false;
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['in_calls' => $on])->call('save')->assertHasErrors();
    expect(app(CallSwitch::class)->row())->toMatchArray(['on' => ! $on, 'by' => 0])->and(($this->logged)())->toBe([]);
})->with(['on' => [true], 'off' => [false]]);

it('is never switched back by an old page on which something else is changed', function (bool $now) {
    openEngines();
    app(CallSwitch::class)->set(! $now, 0);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(CallSwitch::class)->set($now, 0);
    $old->fillForm(['asks' => ['first_look' => ['on' => true]]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');

    expect(app(CallSwitch::class)->on())->toBe($now)->and(app(AiSteps::class)->row('first_look')['on'])->toBeTrue()
        ->and(($this->text)($old))->toContain('Changed by somebody who is gone on ');
    // What the page shows after saving is what is saved now.
    $old->assertSet('data.in_calls', $now);
})->with(['switched off in the meantime' => [false], 'switched on in the meantime' => [true]]);

it('is not switched when a row beside it cannot be saved', function () {
    openEngines();
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['in_calls' => true, 'asks' => ['first_look' => ['cents' => 0]]])->call('save')
        ->assertHasFormErrors(['asks.first_look.cents'])->assertNotNotified('Saved');

    expect(app(CallSwitch::class)->on())->toBeFalse()->and(($this->logged)())->toBe([]);
});

it('writes nothing when somebody else switched it the same way in the meantime', function () {
    app(CallSwitch::class)->set(true, 0);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(CallSwitch::class)->set(false, 0);
    $old->fillForm(['in_calls' => false])->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');
    expect(app(CallSwitch::class)->row())->toMatchArray(['on' => false, 'by' => 0])->and(($this->logged)())->toBe([]);
});

it('shows a broken value as off, and can be switched on again', function (mixed $saved) {
    app(SettingsRepository::class)->set('madad.in_calls', $saved);
    $this->signInAsAdmin();

    ($this->openPage)()->assertSet('data.in_calls', false)->fillForm(['in_calls' => true])->call('save')->assertHasNoFormErrors();
    expect(app(CallSwitch::class)->on())->toBeTrue();
})->with(['a word' => ['on'], 'a yes alone' => [true], 'a switch that is a number' => [['on' => 1, 'at' => 'never', 'by' => 'Ada']]]);

it('has Urdu for each of its sentences', function () {
    app(CallSwitch::class)->set(true, 0);
    $this->signInAsAdmin();
    $english = ($this->text)(($this->openPage)());
    App::setLocale('ur');
    $urdu = ($this->text)(($this->openPage)());

    foreach (CallAiSteps::IN_CALLS as $sentence) {
        expect($english)->toContain($sentence)->and(__($sentence, [], 'ur'))->toMatch('/\p{Arabic}/u')->and($urdu)->toContain(__($sentence, [], 'ur'))->not->toContain($sentence);
    }
});
