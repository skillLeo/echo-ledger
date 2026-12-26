<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Livewire\Madad\OldPapers;
use App\Models\ClientFactSource;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Files with a price over a project's files on the website (MM-03d): what a person sees and presses. What is paid and who may
| ask is in OldPapersTest.
*/

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/papers_to_say_yes_to.php';

beforeEach(function (): void {
    Filament::setCurrentPanel('app');
    $this->w = yesWorld();
    $this->actingAs($this->w['user'], 'web');
    $this->page = fn () => Livewire::test(OldPapers::class, ['clientId' => $this->w['client']->id])->assertOk();
});

/** What a page says, without its tags. */
function yesWords(string $html): string
{
    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], html_entity_decode(strip_tags((string) preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)), ENT_QUOTES)));
}

it('names the price of each file on its button, reads it after one press, and says how far it is', function () {
    $one = yesPaper($this->w, 'The contract', 11);
    yesPaper($this->w, 'The old offer', 12);
    yesRun();
    $page = ($this->page)();
    expect(yesWords($page->html()))->toContain('Read these files too?')->toContain('Read 2 files for $1.05')->toContain('The contract 11 pages · $0.51 Read for $0.51')->toContain('The old offer 12 pages · $0.54 Read for $0.54')
        ->and($page->html())->not->toContain('wire:poll');

    $page->call('read', [$one->id], 0.51);
    expect(yesWords($page->html()))->toContain('Reading 1 file. You can leave this page.')->not->toContain('The contract')->toContain('The old offer')->not->toContain('Read 2 files')->and($page->html())->toContain('wire:poll');
    yesRun();
    expect(yesWords($page->call('$refresh')->html()))->not->toContain('Reading 1 file')->toContain('The old offer')->and(paperState($one)['state'])->toBe('read')->and($page->html())->not->toContain('wire:poll');
});

it('sends with each button exactly what it names', function () {
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    $html = html_entity_decode(($this->page)()->html(), ENT_QUOTES);
    preg_match_all('/wire:click="read\((.+?), ([\d.]+)\)"/', $html, $presses, PREG_SET_ORDER);
    $sent = array_map(function (array $press): array {
        preg_match_all('/01[0-9a-z]{24}/i', $press[1], $ids);
        sort($ids[0]);

        return [...$ids[0], (float) $press[2]];
    }, $presses);
    $both = [$one->id, $two->id];
    sort($both);
    expect($sent)->toHaveCount(3)->toContain([...$both, 1.05])->toContain([$one->id, 0.51])->toContain([$two->id, 0.54]);
});

it('says at the end how many are read, and nothing to somebody who opens the page later', function () {
    $one = yesPaper($this->w, 'One', 11);
    yesRun();
    $page = ($this->page)()->call('read', [$one->id], 0.51);
    yesRun();
    expect(yesWords($page->call('$refresh')->html()))->toContain('1 file is read.')->and(yesWords(($this->page)()->html()))->toBe('');
});

it('counts older files first, and shows their price without another press', function () {
    yesPaper($this->w, 'From last month', 2, days: 30);
    $page = ($this->page)();
    expect(yesWords($page->html()))->toContain('Counting the pages of 1 file. This costs nothing.')->and($page->html())->toContain('wire:poll');
    yesRun();
    expect(yesWords($page->call('$refresh')->html()))->toContain('From last month 2 pages · $0.12 Read for $0.12')->not->toContain('Counting');
});

it('is quiet for a new short file that is read by itself, and looks again for a long one', function () {
    yesPaper($this->w, 'Short', 1);
    $page = ($this->page)();
    expect(yesWords($page->html()))->toBe('')->and($page->html())->toContain('wire:poll');
    yesRun();
    expect($page->call('$refresh')->html())->not->toContain('wire:poll');

    yesPaper($this->w, 'Long', 11);
    $page = ($this->page)();
    expect(yesWords($page->html()))->toBe('');
    yesRun();
    expect(yesWords($page->call('$refresh')->html()))->toContain('Long 11 pages · $0.51');
});

it('says that the price changed or that the file went, and reads nothing', function () {
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    $page = ($this->page)();
    ClientFactSource::query()->where('client_file_id', $one->id)->update(['pages' => 20]);
    expect(yesWords($page->call('read', [$one->id], 0.51)->html()))->toContain('The price changed, so nothing was read.')->toContain('Read for $0.84');
    app(ClientWorkspace::class)->deleteFile($two);
    expect(yesWords($page->call('read', [$two->id], 0.54)->html()))->toContain('This file is no longer in this project, so nothing was read.')->not->toContain('12 pages');
    yesRun();
    expect($this->model->asked)->toBe([]);
});

it('has no button for what the credits do not pay, and says why', function () {
    yesPaper($this->w, 'One', 11);
    yesPaper($this->w, 'Two', 12);
    yesRun();
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.53);
    expect(yesWords(($this->page)()->html()))->toContain('Read for $0.51')->not->toContain('Read for $0.54')->not->toContain('Read 2 files')->toContain('You have $0.53 of AI credits left this month. That is not enough for every file here.');
    $this->w['client']->update(['ai_notes' => false]);
    expect(yesWords(($this->page)()->html()))->toContain('One 11 pages')->not->toContain('Read for')->toContain('AI notes are off for this project. Turn them on to read its files.');
});

it('names a file that nobody can read, and shows a name as words only', function () {
    $locked = yesPaper($this->w, '<b>Locked</b>', 1);
    ClientFactSource::query()->where('client_file_id', $locked->id)->update(['state' => 'failed', 'reason' => 'password']);
    $page = ($this->page)();
    expect(yesWords($page->html()))->toBe('<b>Locked</b> · Could not be read: it has a password')->and($page->html())->not->toContain('<b>Locked');
});

it('stands over the files of the project, in Urdu too', function () {
    yesPaper($this->w, 'عقد', 11);
    yesRun();
    Livewire::test(ViewClient::class, ['record' => $this->w['client']->id])->set('tab', 'files')->assertSeeLivewire(OldPapers::class);
    app()->setLocale('ur');
    $words = yesWords(($this->page)()->html());
    expect($words)->toContain('$0.51 میں پڑھیں')->and(str_replace('Madad', '', $words))->not->toMatch('/[a-z]{4,}/');
});

it('is there for nobody else, and never while Madad is shut', function (Closure $but) {
    $one = yesPaper($this->w, 'One', 11);
    yesRun();
    $page = ($this->page)();
    $but($this->w);
    Livewire::test(OldPapers::class, ['clientId' => $this->w['client']->id])->assertNotFound();
    $page->call('read', [$one->id], 0.51)->assertNotFound();
    expect(ClientFactSource::query()->withoutGlobalScopes()->sole()->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'long']);
})->with([
    'shut' => [fn () => config(['madad.open' => false])],
    'switched off' => [fn () => madadFlag('md_people', false)],
    'put away' => [fn (array $w) => $w['client']->forceFill(['archived_at' => now()])->save()],
    'somebody else' => [fn () => test()->actingAs(Fx::user(), 'web')],
    'a teammate' => [function (array $w): void {
        $mate = Fx::user();
        $team = $w['client']->workspace()->firstOrFail();
        app(Workspaces::class)->addMember($team, $mate, WorkspaceRole::Admin);
        app(Workspaces::class)->switchTo($mate, $team);
        test()->actingAs($mate->refresh(), 'web');
    }],
]);

it('begins no Urdu sentence of the page with a Latin word, because the console takes the direction of a line from its first letter', function () {
    preg_match_all('/(?:__|trans_choice)\(\'([^\']+)\'/', (string) file_get_contents(resource_path('views/livewire/madad/old-papers.blade.php')), $found);
    $urdu = array_map(static fn (string $text): string => __($text, locale: 'ur'), $found[1]);
    expect(count($urdu))->toBeGreaterThan(15)->and(array_intersect($found[1], $urdu))->toBe([])
        ->and(array_values(preg_grep('/(?:^|\|)(?![^\p{L}]*\x{200F})[^\p{L}:]*\p{Latin}/u', $urdu) ?: []))->toBe([]);
});
