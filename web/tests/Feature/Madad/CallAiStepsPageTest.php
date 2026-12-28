<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallAiSteps;
use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Str;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/*
 * Admin › AI in calls: each kind of question a call asks a model, with its switch, its time limit and the most questions and
 * money of one call. A kind whose model is not open cannot be switched on, not even by a request made by hand.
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
    $this->row = fn (string $id): array => array_intersect_key((array) app(AiSteps::class)->row($id), array_flip(['on', 'timeout_ms', 'most_asks', 'most_cents', 'by']));
});

it('opens for super admins only, and only while the door is open', function () {
    $this->actingAs($this->makeRegularUser(), 'web');
    expect(CallAiSteps::canAccess())->toBeFalse();

    $this->signInAsAdmin();
    expect(CallAiSteps::canAccess())->toBeTrue();
    config(['madad.open' => false]);
    expect(CallAiSteps::canAccess())->toBeFalse();
    $this->panelComponent(CallAiSteps::class)->assertForbidden();
});

it('shows every kind with what stops when it is off, and no switch that can be used while its model is off', function () {
    $this->signInAsAdmin();
    $page = ($this->openPage)();
    $text = ($this->text)($page);

    foreach (app(AiSteps::class)->ids() as $id) {
        expect($text)->toContain(app(AiSteps::class)->row($id)['name']);
    }
    expect($text)->toContain('First switch on claude-sonnet-5-6 under Engines for calls.')->toContain('First switch on claude-haiku-5-5 under Engines for calls.')->toContain('It is not built yet.')
        ->toContain('The captions, the live translation and the checks by code go on without any of it.')->not->toContain('Changed by');
    foreach (array_keys(config('madad.MM-14b.asks')) as $id) {
        $page->assertFormFieldDisabled("asks.{$id}.on")->assertFormFieldEnabled("asks.{$id}.seconds");
        expect(substr_count($text, app(AiSteps::class)->row($id)['name']))->toBeGreaterThan(0);
    }
    $page->assertFormFieldDoesNotExist('asks.second_look.on')->assertFormFieldDoesNotExist('asks.judge.on')
        ->assertSet('data.asks.first_look', ['on' => false, 'seconds' => 5.0, 'asks' => 1000, 'cents' => 110]);
});

it('has words of its own for each kind', function () {
    openEngines();
    $about = (new ReflectionClassConstant(CallAiSteps::class, 'ABOUT'))->getValue();

    expect(array_keys($about))->toEqualCanonicalizing(app(AiSteps::class)->ids());
});

it('switches a kind on and off with its limits, and says who did it and when', function () {
    openEngines();
    $admin = $this->signInAsAdmin(['name' => 'Ada Admin']);

    $page = ($this->openPage)()->assertFormFieldEnabled('asks.first_look.on')
        ->fillForm(['asks' => ['first_look' => ['on' => true, 'seconds' => 1.5, 'asks' => 800, 'cents' => 12]]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(($this->row)('first_look'))->toBe(['on' => true, 'timeout_ms' => 1500, 'most_asks' => 800, 'most_cents' => 12, 'by' => $admin->id])
        ->and(app(AiSteps::class)->row('sentence')['at'])->toBeNull()->and(($this->text)($page))->toContain('Changed by Ada Admin on ');

    ($this->openPage)()->fillForm(['asks' => ['first_look' => ['on' => false]]])->call('save')->assertHasNoFormErrors();
    expect(($this->row)('first_look'))->toMatchArray(['on' => false, 'timeout_ms' => 1500, 'most_asks' => 800, 'most_cents' => 12])
        ->and(AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all())->toBe([
            'AI in calls: First look off → on, 5 → 1.5 s, 1000 → 800 questions, 110 → 12 cents', 'AI in calls: First look on → off, 1.5 s, 800 questions, 12 cents',
        ]);
});

it('changes nothing and says so when nothing was changed', function () {
    openEngines();
    app(AiSteps::class)->set('first_look', true, 2000, 10, 20, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');
    expect(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0)->and(($this->row)('first_look')['by'])->toBe(0);
});

it('takes numbers within their range only', function (string $id, string $field, mixed $value, bool $fits) {
    openEngines();
    $this->signInAsAdmin();

    $page = ($this->openPage)()->fillForm(['asks' => [$id => ['on' => true, $field => $value]]])->call('save');
    $fits ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(["asks.{$id}.{$field}"]);
    expect(($this->row)($id)['on'])->toBe($fits);
})->with([
    ['first_look', 'seconds', 0.5, true], ['first_look', 'seconds', 0.4, false], ['first_look', 'seconds', 10, true], ['first_look', 'seconds', 10.1, false], ['first_look', 'seconds', '', false],
    ['before_call', 'seconds', 60, true], ['before_call', 'seconds', 61, false], ['after_call', 'seconds', 600, true], ['after_call', 'seconds', 601, false],
    ['first_look', 'asks', 5000, true], ['first_look', 'asks', 5001, false], ['first_look', 'asks', 0, false], ['first_look', 'asks', 1.5, false],
    ['first_look', 'cents', 1000, true], ['first_look', 'cents', 1001, false], ['first_look', 'cents', 0, false], ['first_look', 'cents', '', false],
]);

it('switches nothing on whose model is off, whatever the browser sends', function () {
    openEngines();
    $this->signInAsAdmin();

    // Open when the page was opened, not any more when it is saved.
    $page = ($this->openPage)()->fillForm(['asks' => ['sentence' => ['on' => true]]]);
    app(Engines::class)->set('claude-opus-5-5', false, 4000, 0);
    $page->call('save')->assertNotNotified('Saved');
    expect(($this->row)('sentence')['on'])->toBeFalse();

    // Its switch cannot be used, and is sent all the same.
    ($this->openPage)()->assertFormFieldDisabled('asks.sentence.on')->set('data.asks.sentence.on', true)->call('save');
    expect(($this->row)('sentence')['on'])->toBeFalse();
});

it('switches off a kind that is on although its model is off by now', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    app(Engines::class)->set('claude-opus-5-5', false, 4000, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->assertFormFieldEnabled('asks.sentence.on')->fillForm(['asks' => ['sentence' => ['on' => false]]])->call('save')->assertHasNoFormErrors();
    expect(($this->row)('sentence')['on'])->toBeFalse();
});

it('never brings back from an old page what somebody switched off in the meantime', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(AiSteps::class)->set('sentence', false, 1500, 75, 130, 0);
    $old->fillForm(['asks' => ['first_look' => ['on' => true]]])->call('save')->assertHasNoFormErrors();

    expect(($this->row)('sentence')['on'])->toBeFalse()->and(($this->row)('first_look')['on'])->toBeTrue();
});

it('has fast mode for the sentences only, off until it is switched on, and an old page never brings it back', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->signInAsAdmin();
    $isFast = fn (): bool => app(AiSteps::class)->row('sentence')['fast'];
    $save = fn ($page, array $row) => $page->fillForm(['asks' => ['sentence' => $row]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');

    $page = ($this->openPage)()->assertSet('data.asks.sentence.fast', false)->assertFormFieldDoesNotExist('asks.short_reply.fast')->assertFormFieldDoesNotExist('asks.first_look.fast');
    expect(($this->text)($page))->toContain('Fast mode')->toContain('costs twice as much')->and($isFast())->toBeFalse();
    $save($page, ['fast' => true]);
    expect($isFast())->toBeTrue();

    // Another field, saved from here, leaves it on; what somebody else switched off meanwhile stays off.
    $old = ($this->openPage)()->assertSet('data.asks.sentence.fast', true);
    $save(($this->openPage)(), ['asks' => 70]);
    expect($isFast())->toBeTrue();
    $save(($this->openPage)(), ['fast' => false]);
    $save($old, ['cents' => 120]);
    expect($isFast())->toBeFalse()->and(AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all())->toBe([
        'AI in calls: What to say on, 1.5 s, 75 questions, 130 cents, fast mode off → on', 'AI in calls: What to say on, 1.5 s, 75 → 70 questions, 130 cents, fast mode on',
        'AI in calls: What to say on, 1.5 s, 70 questions, 130 cents, fast mode on → off', 'AI in calls: What to say on, 1.5 s, 70 questions, 130 → 120 cents',
    ]);
});

it('writes only the fields changed on an old page over the row as it is saved now', function (array $meanwhile, array $here, array $row, string $log) {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(AiSteps::class)->set('sentence', ...$meanwhile);
    $old->fillForm(['asks' => ['sentence' => $here]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved')->assertSet('data.asks.sentence.on', false);

    expect(($this->row)('sentence'))->toMatchArray($row)->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->toBe($log);
})->with([
    'switched off there, other seconds here' => [[false, 1500, 75, 130, 0], ['seconds' => 2], ['on' => false, 'timeout_ms' => 2000, 'most_asks' => 75, 'most_cents' => 130], 'AI in calls: What to say off, 1.5 → 2 s, 75 questions, 130 cents'],
    'other numbers there, switched off here' => [[true, 3000, 60, 100, 0], ['on' => false], ['on' => false, 'timeout_ms' => 3000, 'most_asks' => 60, 'most_cents' => 100], 'AI in calls: What to say on → off, 3 s, 60 questions, 100 cents'],
]);

it('writes a line of its own for each kind, short enough for the log, however many are switched off at once', function () {
    openEngines();
    $kinds = array_slice(array_keys(config('madad.MM-14b.asks')), 0, 7);
    $off = $lines = [];
    foreach ($kinds as $id) {
        app(AiSteps::class)->set($id, true, 2000, 10, 20, 0);
        $off[$id] = ['on' => false];
        $lines[] = 'AI in calls: '.app(AiSteps::class)->row($id)['name'].' on → off, 2 s, 10 questions, 20 cents';
    }
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['asks' => $off])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    $said = AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all();
    // Longer ones are refused by the live database, and SQLite never says so.
    expect($said)->toBe($lines)->toHaveCount(7)->and(max(array_map(mb_strlen(...), $said)))->toBeLessThanOrEqual(255);
});

it('switches one kind off while another one that is on has its model off', function () {
    openEngines();
    app(CallSwitch::class)->set(true, 0);
    app(AiSteps::class)->set('first_look', true, 1200, 1000, 15, 0);
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    app(Engines::class)->set('claude-opus-5-5', false, 4000, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['asks' => ['first_look' => ['on' => false], 'sentence' => ['cents' => 50]]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(($this->row)('first_look')['on'])->toBeFalse()->and(($this->row)('sentence'))->toMatchArray(['on' => true, 'most_cents' => 50])
        ->and(app(AiSteps::class)->give())->toBe([]);
});

it('refuses a kind whose model somebody switches off in the very moment of saving', function () {
    openEngines();
    $this->signInAsAdmin();
    $page = ($this->openPage)()->fillForm(['asks' => ['sentence' => ['on' => true]]]);

    // Behind the back of this request: it still has the settings it read before.
    app(SettingsRepository::class)->all();
    Setting::query()->where('key', 'madad.engine.claude-opus-5-5')->update(['value' => json_encode(['on' => false, 'timeout_ms' => 4000, 'by' => 0, 'at' => now()->toIso8601String()])]);
    $page->call('save')->assertHasErrors(['data.asks.sentence.on'])->assertNotified('Nothing saved');
    expect(($this->row)('sentence')['on'])->toBeFalse()->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});

it('names only the models that are open, and says of keeping the file ready that each is asked', function () {
    openEngines();
    $this->signInAsAdmin();
    expect(($this->text)(($this->openPage)()))->toContain('Asks claude-sonnet-5-6.')->not->toContain('Asks claude-haiku-5-5, then claude-sonnet-5-6.');
    // No kind has a second model today. One that gets it says so.
    config(['madad.MM-14b.asks.translation.models' => ['claude-haiku-5-5', 'claude-sonnet-5-6']]);
    expect(($this->text)(($this->openPage)()))->toContain('Asks claude-haiku-5-5, then claude-sonnet-5-6.')
        ->toContain('Keeps the file ready at claude-haiku-5-5, claude-opus-5-5, claude-sonnet-5-6, each only while a kind that asks it is on.')->not->toContain('Asks claude-haiku-5-5, then claude-opus-5-5');

    app(Engines::class)->set('claude-sonnet-5-6', false, 4000, 0);
    expect(($this->text)(($this->openPage)()))->toContain('Asks claude-haiku-5-5.')->toContain('Keeps the file ready at claude-haiku-5-5, claude-opus-5-5, each')
        ->not->toContain('then claude-sonnet-5-6');
});

it('says what happens at a limit, and counts what all limits together cost for one call', function () {
    openEngines();
    app(AiSteps::class)->set('first_look', true, 1200, 1000, 15, 0);
    $this->signInAsAdmin();
    $page = ($this->openPage)();
    expect(($this->text)($page))->toContain('it is quiet for the rest of that call')->toContain('One call costs US$1.50 at the most, all together')->toContain('The limits of all kinds together: US$4.05. The kinds that are on now: US$0.15.');

    $page->fillForm(['asks' => ['first_look' => ['cents' => 1000], 'sentence' => ['on' => true]]])->call('save')->assertHasNoFormErrors();
    expect(($this->text)($page))->toContain('One call costs US$1.50 at the most, all together')->toContain('The limits of all kinds together: US$13.90. The kinds that are on now: US$10.90.');
});

it('shows a kind whose saved number is out of its range as off, as calls have it, and says why', function (string $part, int $saved, string $id, string $name) {
    openEngines();
    app(CallSwitch::class)->set(true, 0);
    $usual = app(AiSteps::class)->usual($id);
    app(SettingsRepository::class)->set("madad.ask.{$id}", ['on' => true, ...$usual, $part => $saved, 'by' => 0, 'at' => now()->toIso8601String()]);
    $this->signInAsAdmin();
    $why = "It was saved as on, but calls do not ask it, because what is saved is out of its range ({$name}): the usual number stands there now.";

    $page = ($this->openPage)()->assertSetStrict("data.asks.{$id}.on", false)->assertFormFieldEnabled("asks.{$id}.on");
    expect(app(AiSteps::class)->give())->toBe([])->and(substr_count(($this->text)($page), $why))->toBe(1)->and(($this->text)($page))->toContain('The kinds that are on now: US$0.00.');

    // Saved as it stands there, it is off for good: a wider range later does not switch it on by itself.
    $page->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(app(SettingsRepository::class)->get("madad.ask.{$id}"))->toMatchArray(['on' => false, ...$usual])->and(($this->text)($page))->not->toContain('out of its range');
    $page->call('save')->assertNotified('Nothing to save');

    // Switched on again it has the number that stands there, and calls ask it.
    $page->fillForm(['asks' => [$id => ['on' => true]]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
    expect(($this->row)($id))->toMatchArray(['on' => true, ...$usual])->and(array_keys(app(AiSteps::class)->give()))->toBe([$id])->and(($this->text)($page))->not->toContain('out of its range')
        ->and(AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all())->sequence(fn ($said) => $said->toContain(' on → off, '), fn ($said) => $said->toContain(' off → on, '));
})->with([
    'too many questions' => ['most_asks', 9_000, 'first_look', 'Most questions in one call'], 'too much money' => ['most_cents', 5_000, 'first_look', 'Most money in one call'],
    'too long' => ['timeout_ms', 60_000, 'first_look', 'Time limit'], 'too long to the first words' => ['timeout_ms', 60_000, 'sentence', 'Time to the first words'],
]);

it('leaves a kind alone that somebody else put right and switched on since the page was opened', function () {
    openEngines();
    app(SettingsRepository::class)->set('madad.ask.first_look', ['on' => true, 'timeout_ms' => 1200, 'most_asks' => 9_000, 'most_cents' => 15, 'by' => 0, 'at' => now()->toIso8601String()]);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(AiSteps::class)->set('first_look', true, 1200, 900, 15, 0);
    $old->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');

    expect(($this->row)('first_look'))->toMatchArray(['on' => true, 'most_asks' => 900, 'by' => 0])->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});

it('says nothing of a range for a kind that is off anyway', function () {
    openEngines();
    app(SettingsRepository::class)->set('madad.ask.first_look', ['on' => false, 'timeout_ms' => 1200, 'most_asks' => 9_000, 'most_cents' => 15, 'by' => 0, 'at' => now()->toIso8601String()]);
    $this->signInAsAdmin();

    expect(($this->text)(($this->openPage)()->assertSetStrict('data.asks.first_look', ['on' => false, 'seconds' => 1.2, 'asks' => 1000, 'cents' => 15])))->not->toContain('out of its range');
});

it('says beside a kind which numbers are the usual ones when others are saved, also while it is off, and changes none by itself', function (string $locale) {
    openEngines();
    // As the reading of a finished call was saved before it got more room.
    app(AiSteps::class)->set('after_call', false, 180_000, 3, 65, 0);
    app(AiSteps::class)->set('first_look', true, ...[...array_values(app(AiSteps::class)->usual('first_look')), 0]);
    $this->signInAsAdmin();
    app()->setLocale($locale);
    $says = __(CallAiSteps::USUAL, ['seconds' => '290', 'asks' => '40', 'cents' => '150']);
    expect($says)->not->toMatch('/:[a-z]/')->toMatch($locale === 'ur' ? '/\p{Arabic}/u' : '/^Other numbers/');

    $page = ($this->openPage)()->assertSetStrict('data.asks.after_call', ['on' => false, 'seconds' => 180.0, 'asks' => 3, 'cents' => 65]);
    expect(substr_count(($this->text)($page), $says))->toBe(1)->and(substr_count(($this->text)($page), Str::before(__(CallAiSteps::USUAL), ':')))->toBe(1);

    // Switched on as it stands, it keeps what was saved, and the page still says so.
    $page->fillForm(['asks' => ['after_call' => ['on' => true]]])->call('save')->assertHasNoFormErrors();
    expect(($this->row)('after_call'))->toMatchArray(['on' => true, 'timeout_ms' => 180_000, 'most_asks' => 3, 'most_cents' => 65])->and(($this->text)($page))->toContain($says);

    $page->fillForm(['asks' => ['after_call' => ['seconds' => 290, 'asks' => 40, 'cents' => 150]]])->call('save')->assertHasNoFormErrors();
    expect(($this->row)('after_call'))->toMatchArray(['on' => true, ...app(AiSteps::class)->usual('after_call')])->and(($this->text)($page))->not->toContain($says);
})->with(['en', 'ur']);

it('says what its limits do in Urdu too', function () {
    openEngines();
    app(SettingsRepository::class)->set('madad.ask.first_look', ['on' => true, 'timeout_ms' => 1200, 'most_asks' => 9_000, 'most_cents' => 15, 'by' => 0, 'at' => now()->toIso8601String()]);
    $this->signInAsAdmin();
    app()->setLocale('ur');
    $text = ($this->text)(($this->openPage)());

    $filled = ['call' => 'US$1.50', 'all' => 'US$4.05', 'on' => 'US$0.00', 'fields' => 'Most questions in one call'];
    foreach (CallAiSteps::LIMITS as $sentence) {
        $said = __($sentence, $filled);
        expect($said)->toMatch('/\p{Arabic}/u')->not->toMatch('/:[a-z]/')->and($text)->toContain($said)->not->toContain(__($sentence, $filled, 'en'));
    }
});

it('says On or Off beside each switch, as it is', function () {
    openEngines();
    app(AiSteps::class)->set('first_look', true, 1200, 1000, 15, 0);
    $this->signInAsAdmin();
    $label = fn (string $id): Closure => fn (Toggle $field): bool => $field->getLabel() === $id;

    ($this->openPage)()->assertFormFieldExists('asks.first_look.on', checkFieldUsing: $label('On'))->assertFormFieldExists('asks.sentence.on', checkFieldUsing: $label('Off'))
        ->fillForm(['asks' => ['first_look' => ['on' => false]]])->assertFormFieldExists('asks.first_look.on', checkFieldUsing: $label('Off'));
});

it('saves nothing for an admin who lost the right after the page was opened', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $admin = $this->signInAsAdmin();

    $page = ($this->openPage)()->fillForm(['asks' => ['sentence' => ['on' => false]]]);
    $admin->forceFill(['is_super_admin' => false])->save();
    $page->call('save')->assertForbidden();
    expect(($this->row)('sentence')['on'])->toBeTrue()->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});

it('writes nothing when somebody else already made the same change', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(AiSteps::class)->set('sentence', false, 1500, 75, 130, 0);
    $old->fillForm(['asks' => ['sentence' => ['on' => false]]])->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');

    expect(($this->row)('sentence'))->toMatchArray(['on' => false, 'by' => 0])->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});

it('asks for the proof before anything changes', function () {
    openEngines();
    app(AiSteps::class)->set('sentence', true, 1500, 75, 130, 0);
    $this->provesOnSignIn = false;
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['asks' => ['sentence' => ['on' => false]]])->call('save')->assertHasErrors();
    ($this->openPage)()->fillForm(['asks' => ['sentence' => ['on' => false]], 'proof' => 'not the right one'])->call('save')->assertHasErrors(['data.proof'])->assertNotNotified('Saved');
    expect(($this->row)('sentence')['on'])->toBeTrue()->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);
});
