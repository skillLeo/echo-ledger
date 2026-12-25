<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallEngines;
use App\Models\AuditEvent;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/*
 * Admin › Engines for calls: each engine, judge and model with its switch, its time limit and what is still missing. What
 * is not complete cannot be switched on, not even by a request made by hand.
 */

require_once __DIR__.'/Support/open_engines.php';

uses(AdminTestHelpers::class);

beforeEach(function () {
    config(['madad.open' => true]);
    $this->provesOnSignIn = true;
    $this->freezeSecond();
    $this->openPage = function (): object {
        Filament::setCurrentPanel('admin');

        return $this->panelComponent(CallEngines::class)->assertOk();
    };
    $this->text = fn (object $page): string => (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page->html())));
});

it('opens for super admins only, and only while the door is open', function () {
    $this->actingAs($this->makeRegularUser(), 'web');
    expect(CallEngines::canAccess())->toBeFalse();

    $this->signInAsAdmin();
    expect(CallEngines::canAccess())->toBeTrue();
    config(['madad.open' => false]);
    expect(CallEngines::canAccess())->toBeFalse();
    $this->panelComponent(CallEngines::class)->assertForbidden();
});

it('shows every real row with what is still missing, in plain words, and no switch that can be used', function () {
    $this->signInAsAdmin();
    $page = ($this->openPage)();
    $text = ($this->text)($page);

    foreach (config('madad.MA-14a.to_do') as $points) {
        foreach ($points as $point) {
            expect($text)->toContain($point);
        }
    }
    expect($text)->toContain('It is not known how the company deletes what it got.')
        ->toContain('It is not known how long the company keeps what it gets.')->toContain('It is not known whether the company trains on what it gets.')
        ->toContain('Our privacy page does not name it.')->toContain('It has no key of its own for calls')
        ->toContain('Somebody has to confirm below that training is switched off in our account.')->not->toContain('Changed by');
    foreach (app(Engines::class)->ids() as $id) {
        $page->assertFormFieldDisabled('rows.'.str_replace('.', '__', $id).'.on')->assertFormFieldEnabled('rows.'.str_replace('.', '__', $id).'.seconds');
    }
});

it('puts what is missing one below the other, at every width, with the point at the first line', function () {
    $this->signInAsAdmin();
    preg_match_all('/<ul[^>]*fi-sc-unordered-list.*?<\/ul>/s', ($this->openPage)()->html(), $lists);

    expect($lists[0])->not->toBe([]);
    foreach ($lists[0] as $list) {
        expect($list)->not->toMatch('/<ul[^>]*--cols-\w+: *(repeat\()?[2-9]/');
        expect(substr_count($list, 'display: inline'))->toBe(substr_count($list, '<li'));
    }
});

it('says of an engine that is only planned that it is not built yet', function () {
    pretendEngines(['pretend-ear' => ['built' => false]]);
    $this->signInAsAdmin();

    expect(($this->text)(($this->openPage)()->assertFormFieldDisabled('rows.pretend-ear.on')))->toContain('It is not built yet.');
});

it('switches a complete row on and off, and says who did it and when', function () {
    openEngines();
    $engines = app(Engines::class);
    $admin = $this->signInAsAdmin(['name' => 'Ada Admin']);

    ($this->openPage)()->assertFormFieldEnabled('rows.pretend-ear.on')
        ->fillForm(['rows' => ['pretend-ear' => ['on' => false, 'seconds' => 3]]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect($engines->row('pretend-ear'))->toMatchArray(['on' => false, 'timeout_ms' => 3000, 'by' => $admin->id])
        ->and($engines->row('pretend-whisper')['by'])->toBe(0);

    $page = ($this->openPage)()->fillForm(['rows' => ['pretend-ear' => ['on' => true, 'seconds' => 8]]])->call('save')->assertHasNoFormErrors();
    expect(array_keys($engines->open()))->toContain('pretend-ear')
        ->and(($this->text)($page))->toContain('Changed by Ada Admin on ')
        ->and(AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all())
        ->toBe(['Engines for calls: pretend-ear off, 3 s', 'Engines for calls: pretend-ear on, 8 s']);
});

it('changes nothing and says so when nothing was changed', function () {
    openEngines();
    $this->signInAsAdmin();

    ($this->openPage)()->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');
    expect(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0)->and(app(Engines::class)->row('pretend-ear')['by'])->toBe(0);
});

it('takes a time limit of 1 to 8 whole seconds only', function (mixed $seconds) {
    openEngines();
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['rows' => ['pretend-ear' => ['on' => true, 'seconds' => $seconds]]])->call('save')->assertHasFormErrors(['rows.pretend-ear.seconds']);
    expect(app(Engines::class)->row('pretend-ear')['timeout_ms'])->toBe(4000);
})->with([0, 9, 2.5, '']);

it('switches nothing on that is not complete, whatever the browser sends', function () {
    openEngines();
    $engines = app(Engines::class);
    $engines->set('pretend-ear', false, 4000, 0);
    $this->signInAsAdmin();

    // Complete when the page was opened, not any more when it is saved.
    $page = ($this->openPage)()->fillForm(['rows' => ['pretend-ear' => ['on' => true, 'seconds' => 4]]]);
    app(EngineKeys::class)->takeAway('azure_mai');
    $page->call('save');
    expect($engines->row('pretend-ear')['on'])->toBeFalse();

    // Its switch cannot be used, and is sent all the same.
    ($this->openPage)()->assertFormFieldDisabled('rows.pretend-ear.on')->set('data.rows.pretend-ear.on', true)->call('save');
    expect($engines->row('pretend-ear')['on'])->toBeFalse()->and(array_keys($engines->open()))->not->toContain('pretend-ear');
});

it('switches off a row that is on and not complete any more', function () {
    openEngines();
    app(EngineKeys::class)->takeAway('azure_mai');
    $this->signInAsAdmin();

    ($this->openPage)()->assertFormFieldEnabled('rows.pretend-ear.on')->fillForm(['rows' => ['pretend-ear' => ['on' => false, 'seconds' => 4]]])->call('save')->assertHasNoFormErrors();
    expect(app(Engines::class)->row('pretend-ear')['on'])->toBeFalse();
});

it('never brings back from an old page what somebody switched off in the meantime', function () {
    openEngines();
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(Engines::class)->set('pretend-ear', false, 4000, 0);
    $old->fillForm(['rows' => ['pretend-whisper' => ['on' => true, 'seconds' => 2]]])->call('save')->assertHasNoFormErrors();

    expect(app(Engines::class)->row('pretend-ear')['on'])->toBeFalse()->and(app(Engines::class)->row('pretend-whisper')['timeout_ms'])->toBe(2000);
});

it('writes only the fields changed on an old page over the row as it is saved now', function (array $meanwhile, array $here, array $row, string $log) {
    openEngines();
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(Engines::class)->set('pretend-ear', ...$meanwhile);
    $old->fillForm(['rows' => ['pretend-ear' => $here]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved')->assertSet('data.rows.pretend-ear.on', false);

    expect(app(Engines::class)->row('pretend-ear'))->toMatchArray($row)->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->toBe($log);
})->with([
    'switched off there, other seconds here' => [[false, 4000, 0], ['seconds' => 6], ['on' => false, 'timeout_ms' => 6000], 'Engines for calls: pretend-ear off, 6 s'],
    'other seconds there, switched off here' => [[true, 7000, 0], ['on' => false], ['on' => false, 'timeout_ms' => 7000], 'Engines for calls: pretend-ear off, 7 s'],
]);

it('writes nothing when somebody else already made the same change', function () {
    openEngines();
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(Engines::class)->set('pretend-ear', false, 4000, 0);
    $old->fillForm(['rows' => ['pretend-ear' => ['on' => false]]])->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');

    expect(app(Engines::class)->row('pretend-ear'))->toMatchArray(['on' => false, 'by' => 0])->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});

it('keeps the day from which training is off, and shuts the company\'s engines when it is taken back', function () {
    openEngines();
    $engines = app(Engines::class);
    $engines->setTrainingOff('gemini', null, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->assertFormFieldExists('since.gemini')->assertFormFieldDoesNotExist('since.groq')
        ->fillForm(['since' => ['gemini' => today()->addDay()->toDateString()]])->call('save')->assertHasFormErrors(['since.gemini']);
    expect($engines->trainingOff('gemini'))->toBeNull();

    ($this->openPage)()->fillForm(['since' => ['gemini' => today()->toDateString()]])->call('save')->assertHasNoFormErrors();
    expect($engines->trainingOff('gemini'))->toBe(today()->toDateString())->and(array_keys($engines->open()))->toContain('pretend-judge');

    ($this->openPage)()->fillForm(['since' => ['gemini' => null]])->call('save')->assertHasNoFormErrors();
    expect(array_keys($engines->open()))->not->toContain('pretend-judge');
});

it('asks for the proof before anything changes', function () {
    openEngines();
    $this->provesOnSignIn = false;
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['rows' => ['pretend-ear' => ['on' => false, 'seconds' => 4]]])->call('save')->assertHasErrors();
    expect(app(Engines::class)->row('pretend-ear')['on'])->toBeTrue();
});
