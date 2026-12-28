<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallEngines;
use App\Filament\Admin\Pages\InterfaceFlagsPage;
use App\Filament\Admin\Pages\Settings;
use App\Models\AuditEvent;
use App\Services\CredentialVault;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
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
    // The text below the heading [$name], up to the next heading.
    $this->section = function (object $page, string $name): string {
        foreach (preg_split('/<h\d[^>]*fi-section-header-heading[^>]*>/', $page->html()) ?: [] as $part) {
            $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($part))));
            if (str_starts_with($text, $name)) {
                return $text;
            }
        }

        return $this->fail("No section {$name}");
    };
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
        ->toContain('Somebody has to confirm that training is switched off in our account.')->not->toContain('Changed by')->not->toContain('On, but shut');
    foreach (app(Engines::class)->ids() as $id) {
        $page->assertFormFieldDisabled('rows.'.str_replace('.', '__', $id).'.on')->assertFormFieldEnabled('rows.'.str_replace('.', '__', $id).'.seconds');
    }
});

it('says of our privacy page only what is true there', function () {
    $privacy = $this->get('/privacy')->assertOk()->getContent();
    $this->signInAsAdmin();
    $page = ($this->openPage)();

    foreach (['Google Gemini' => 'gemini-3.8-flash', 'OpenAI' => 'gpt-transcribe', 'EchoNova' => 'sada', 'Munsit' => 'munsit'] as $name => $id) {
        expect(app(Engines::class)->row($id)['privacy_page'])->toBeFalse();
        $text = ($this->section)($page, $name);
        str_contains($privacy, "<td>{$name}")
            ? expect($text)->toContain('Our privacy page names it, but does not say yet all that it has to say.')->not->toContain('does not name it')
            : expect($text)->toContain('Our privacy page does not name it.')->not->toContain('names it, but');
    }
    // Not named there since 28 December 2026: nothing goes to Google. Before it comes back the page names it, with the 55 days.
    expect($privacy)->not->toContain('Gemini')->not->toContain('55 days')
        ->and(($this->section)($page, 'Google Gemini'))->toContain('Our privacy page has to say that it keeps what we ask, and its answer, for 55 days.');
    // Since 28 December 2026 no live sound goes there and the page does not say so: it has to say it again first, and how long a copy stays.
    expect($privacy)->toContain('<td>ElevenLabs')->not->toContain('can go to ElevenLabs')
        ->and(($this->section)($page, 'ElevenLabs'))->not->toContain('live sound')->toContain('Our privacy page has to say again that live captions can go there.')->toContain('Our privacy page has to say that a deleted clip can stay in its backups for up to 30 days.');
});

it('shows what hears a call live, without a switch, and where that is set', function () {
    $this->signInAsAdmin();
    $page = ($this->openPage)();
    $live = ($this->section)($page, 'Heard live, not switched here');

    expect($live)->toContain('Live captions: AssemblyAI')->toContain('While captions run it gets the live sound of both sides, and the names and words it should know.')
        ->toContain('When it cannot take a call, Soniox can get the sound in its place.')
        ->toContain('Translated calls: Soniox')->toContain('While a call is translated it gets the live sound of both sides, and the names and words it should know.');
    $page->assertSeeHtml('href="'.Settings::getUrl(panel: 'admin').'"')->assertSeeHtml('href="'.InterfaceFlagsPage::getUrl(panel: 'admin').'"')
        ->assertFormFieldDoesNotExist('rows.live.on');
    // Nothing on the page says that a company gets nothing: the live sound goes there whatever is switched here.
    expect(($this->text)($page))->not->toContain('nothing of a call')->not->toContain('anything of a call')->not->toContain('something of a call')
        ->toContain('Empty: not confirmed, and no clip for a check goes there.');
});

it('names the engine that hears the captions now, and whose sound it gets', function () {
    $this->signInAsAdmin();
    $settings = app(SettingsRepository::class);
    $settings->set('provider.live_captions', 'azure_mai');
    $settings->set('captions.channels', 'client_only');
    expect(($this->section)(($this->openPage)(), 'Heard live, not switched here'))->toContain('Live captions: Microsoft (Azure Speech)')->not->toContain('Live captions: AssemblyAI')
        ->toContain('AssemblyAI or Soniox can get the sound in its place.')->toContain('it gets the live sound of the other people,')->not->toContain('both sides');

    $settings->set('captions.channels', 'off');
    $off = ($this->section)(($this->openPage)(), 'Heard live, not switched here');
    expect(substr_count($off, 'Captions are off for everybody now, so no live sound of a call goes there.'))->toBe(2)->and($off)->not->toContain('it gets the live sound');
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

it('says what an engine that is built still needs', function (array $needs, string $says) {
    pretendEngines(['pretend-ear' => ['needs' => $needs]]);
    $this->signInAsAdmin();

    expect(($this->text)(($this->openPage)()->assertFormFieldDisabled('rows.pretend-ear.on')))->toContain($says)->not->toContain('It is not built yet.');
})->with([
    'one thing' => [['a contract'], 'It still needs: a contract.'],
    'two things' => [['a contract', 'a stamp'], 'It still needs: a contract, a stamp.'],
]);

it('says which part of the key is missing', function (Closure $change, string $says) {
    openEngines();
    $change();
    $this->signInAsAdmin();
    $text = ($this->section)(($this->openPage)(), 'Microsoft');

    expect($text)->toContain($says)->and(substr_count($text, '(Keys for calls)'))->toBe(1);
})->with([
    'both' => [fn () => app(EngineKeys::class)->takeAway('azure_mai'), 'It has no key of its own for calls, and no region (Keys for calls).'],
    'the region' => [fn () => app(CredentialVault::class)->forget('madad_azure_mai', 'region'), 'Its key for calls has no region (Keys for calls).'],
    'the key' => [fn () => app(CredentialVault::class)->forget('madad_azure_mai', 'api_key'), 'It has no key of its own for calls (Keys for calls).'],
    'a key of its own' => [fn () => app(CredentialVault::class)->put('azure', 'api_key', 'pretend-key-of-azure_mai-for-calls'), 'Its key for calls is one the server uses for something else too. It needs one of its own (Keys for calls).'],
]);

it('says why nothing is open when the list of closed companies cannot be trusted', function (mixed $closed, string $says) {
    openEngines();
    config(['madad.MA-04d.engines_not_allowed' => $closed]);
    $this->signInAsAdmin();
    $page = ($this->openPage)();

    expect(($this->text)($page))->toContain($says)->not->toContain('The engines, judges and models that may check a call.')
        ->and(($this->section)($page, 'Groq'))->toContain('Shut like all others until the list of closed companies is right (top of this page).');
    // A company that is on the list by its name is another thing.
    config(['madad.MA-04d.engines_not_allowed' => ['groq']]);
    $page = ($this->openPage)();
    expect(($this->text)($page))->toContain('The engines, judges and models that may check a call.')
        ->and(($this->section)($page, 'Groq'))->toContain('It is on the list of closed companies (config/madad.php).')
        ->and(($this->section)($page, 'Microsoft'))->not->toContain('closed companies');
})->with([
    'a slip' => [['elevenlab', 'groq'], 'Every engine is shut: the list of closed companies names "elevenlab", and no company here has that name. Correct it in config/madad.php.'],
    'no list' => [null, 'Every engine is shut: the list of closed companies is missing in config/madad.php.'],
]);

it('says that a company with a switch of its own may not hear customers once nothing else keeps it closed', function (string $name, Closure $switchOn) {
    config(['madad.MA-14a.to_do' => [], 'madad.MA-04d.engines_not_allowed' => []]);
    $this->signInAsAdmin();
    expect(($this->section)(($this->openPage)(), $name))->toContain("It may not hear customers now (Settings, {$name}).")->not->toContain('closed companies');

    $switchOn();
    expect(($this->section)(($this->openPage)(), $name))->not->toContain('may not hear customers');
})->with([
    'ElevenLabs' => ['ElevenLabs', fn () => elevenLabsHearsCustomers(lists: false)],
    'Google Gemini' => ['Google Gemini', fn () => geminiHearsCustomers()],
]);

it('says of a row that is on and not complete that nothing goes there', function () {
    openEngines();
    $this->signInAsAdmin();
    expect(($this->text)(($this->openPage)()))->not->toContain('On, but shut');

    app(EngineKeys::class)->takeAway('azure_mai');
    $page = ($this->openPage)();
    expect(($this->section)($page, 'Microsoft'))->toContain('On, but shut: no check goes there while something is missing.')
        ->and(($this->section)($page, 'Groq'))->not->toContain('On, but shut');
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
        // By the name the page has for it.
        ->toBe(['Engines for calls: pretend-ear-1 off, 3 s', 'Engines for calls: pretend-ear-1 on, 8 s']);
});

it('writes a line of its own into the log for each row and each company, also when all change at once', function () {
    openEngines();
    $this->signInAsAdmin();
    $engines = app(Engines::class);
    $log = fn (): array => AuditEvent::query()->where('event', 'settings_changed')->orderBy('id')->pluck('summary')->all();

    $page = ($this->openPage)();
    $rows = array_map(fn (array $row): array => ['on' => false, 'seconds' => $row['seconds'] === 8 ? 7 : $row['seconds'] + 1], $page->get('shown')['rows']);
    $since = array_map(fn (): string => '2026-12-01', $page->get('shown')['since']);
    $page->fillForm(['rows' => array_combine(array_map(fn (string $id): string => str_replace('.', '__', $id), array_keys($rows)), $rows), 'since' => $since])
        ->call('save')->assertHasNoFormErrors()->assertNotified('Saved');

    $said = array_map(fn (string $id, array $row): string => "Engines for calls: {$engines->row($id)['model']} off, {$row['seconds']} s", array_keys($rows), $rows);
    expect(count($rows))->toBeGreaterThan(3)->and(count($since))->toBeGreaterThan(0)
        ->and(array_slice($log(), count($since)))->toBe($said)
        ->and(array_slice($log(), 0, count($since)))->each->toMatch('/^Engines for calls: [^·]+: training off since 2026-12-01$/');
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
    $says = 'It cannot be switched on yet. It has no key of its own for calls, and no region (Keys for calls).';
    $page->call('save')->assertNotified('Nothing saved')->assertHasErrors(['data.rows.pretend-ear.on' => $says]);
    expect($engines->row('pretend-ear')['on'])->toBeFalse();
    // The switch is back, so that the next save is not refused for it.
    $page->fillForm(['rows' => ['pretend-whisper' => ['on' => true, 'seconds' => 2]]])->call('save')->assertHasNoErrors()->assertNotified('Saved');
    expect($engines->row('pretend-whisper')['timeout_ms'])->toBe(2000)->and($engines->row('pretend-ear')['on'])->toBeFalse();

    // Its switch cannot be used, and is sent all the same.
    ($this->openPage)()->assertFormFieldDisabled('rows.pretend-ear.on')->set('data.rows.pretend-ear.on', true)->call('save')
        ->assertNotified('Nothing saved')->assertHasErrors(['data.rows.pretend-ear.on' => $says]);
    expect($engines->row('pretend-ear')['on'])->toBeFalse()->and(array_keys($engines->open()))->not->toContain('pretend-ear');
});

it('names what is missing when the day is taken back and the row switched on in one save', function () {
    openEngines();
    $engines = app(Engines::class);
    $engines->set('pretend-judge', false, 4000, 0);
    $this->signInAsAdmin();

    ($this->openPage)()->assertFormFieldEnabled('rows.pretend-judge.on')
        ->fillForm(['since' => ['gemini' => null], 'rows' => ['pretend-judge' => ['on' => true, 'seconds' => 4]]])->call('save')->assertNotified('Nothing saved')
        ->assertHasErrors(['data.rows.pretend-judge.on' => 'It cannot be switched on yet. Somebody has to confirm that training is switched off in our account.']);
    expect($engines->row('pretend-judge')['on'])->toBeFalse()->and($engines->trainingOff('gemini'))->toBe(today()->toDateString());
});

it('saves the time of a row that is on and not complete any more, and leaves it shut', function () {
    openEngines();
    app(EngineKeys::class)->takeAway('azure_mai');
    $this->signInAsAdmin();

    ($this->openPage)()->fillForm(['rows' => ['pretend-ear' => ['on' => true, 'seconds' => 3]]])->call('save')->assertHasNoErrors()->assertNotified('Saved');
    expect(app(Engines::class)->row('pretend-ear'))->toMatchArray(['on' => true, 'timeout_ms' => 3000])->and(array_keys(app(Engines::class)->open()))->not->toContain('pretend-ear');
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

    // Nor when only its time is changed there; and a switch leaves the time somebody else has set.
    $old = ($this->openPage)();
    app(Engines::class)->set('pretend-whisper', false, 2000, 0);
    app(Engines::class)->set('pretend-judge', true, 7000, 0);
    $old->fillForm(['rows' => ['pretend-whisper' => ['on' => true, 'seconds' => 6], 'pretend-judge' => ['on' => false, 'seconds' => 4]]])->call('save')->assertHasNoFormErrors();
    expect(app(Engines::class)->row('pretend-whisper'))->toMatchArray(['on' => false, 'timeout_ms' => 6000])
        ->and(app(Engines::class)->row('pretend-judge'))->toMatchArray(['on' => false, 'timeout_ms' => 7000]);
});

it('writes only the fields changed on an old page over the row as it is saved now', function (array $meanwhile, array $here, array $row, string $log) {
    openEngines();
    $this->signInAsAdmin();

    $old = ($this->openPage)();
    app(Engines::class)->set('pretend-ear', ...$meanwhile);
    $old->fillForm(['rows' => ['pretend-ear' => $here]])->call('save')->assertHasNoFormErrors()->assertNotified('Saved')->assertSet('data.rows.pretend-ear.on', false);

    expect(app(Engines::class)->row('pretend-ear'))->toMatchArray($row)->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->toBe($log);
})->with([
    'switched off there, other seconds here' => [[false, 4000, 0], ['seconds' => 6], ['on' => false, 'timeout_ms' => 6000], 'Engines for calls: pretend-ear-1 off, 6 s'],
    'other seconds there, switched off here' => [[true, 7000, 0], ['on' => false], ['on' => false, 'timeout_ms' => 7000], 'Engines for calls: pretend-ear-1 off, 7 s'],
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
