<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Livewire\Madad\OldCalls;
use App\Models\ClientFactSource;
use App\Services\CredentialVault;
use App\Services\Madad\Reading\FactModel;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Old calls over a project's recordings on the website (MM-15c): the price with one button that names it, how far the reading
| is, and "Which one is you?". What is paid and who may ask is in OldCallsTest; here is what a person sees and presses.
*/

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/reading_world.php';

beforeEach(function (): void {
    config(['madad.open' => true]);
    madadFlag('md_people', true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    Filament::setCurrentPanel('app');
    $this->w = readJobFile();
    $this->actingAs($this->w['user'], 'web');
});

/** @param  list<array{0: string, 1: string}>  $said */
function oldPageCall(array $w, int $months, array $said = READ_CALL_JOB): array
{
    return readJobShut(fn (): array => readJobCall($w, $said, ['title' => 'Budget call', 'started_at' => now()->subMonths($months), 'ended_at' => now()->subMonths($months)->addMinutes(30), 'duration_ms' => 1_800_000]));
}

/** What a page says, without its tags. */
function oldPageWords(string $html): string
{
    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], html_entity_decode(strip_tags((string) preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)), ENT_QUOTES)));
}

it('names the price on the button, reads after one press, and says how far it is until the end', function () {
    oldPageCall($this->w, 1);
    oldPageCall($this->w, 2);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->assertOk();
    expect(oldPageWords($page->html()))->toContain('2 calls · 60 min · $0.40')->toContain('Read 2 calls for $0.40')->and($page->html())->not->toContain('wire:poll');

    $page->call('read', 2, 0.4);
    expect(oldPageWords($page->html()))->toContain('0 read, 2 waiting')->toContain('Stop')->not->toContain('$0.40')->and($page->html())->toContain('wire:poll');
    readJobRun(1);
    expect(oldPageWords($page->call('$refresh')->html()))->toContain('1 read, 1 waiting');
    readJobRun();
    expect(oldPageWords($page->call('$refresh')->html()))->toContain('2 calls are read.')->not->toContain('waiting')->and($page->html())->not->toContain('wire:poll')
        // Whoever opens the page later has nothing to do here.
        ->and(oldPageWords(Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->html()))->toBe('');
});

it('stops, keeps what is read and offers the others', function () {
    oldPageCall($this->w, 1);
    oldPageCall($this->w, 2);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->call('read', 2, 0.4);
    readJobRun(1);
    $page->call('stop');
    readJobRun();
    expect(oldPageWords($page->html()))->toContain('Read 1 call for $0.20')->not->toContain('waiting')->and($this->model->asked)->toBe(1);
});

it('says that the price changed, shows the new one, and reads nothing', function () {
    oldPageCall($this->w, 1);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id]);
    oldPageCall($this->w, 1)['session']->update(['duration_ms' => 3_600_000]);
    $page->call('read', 1, 0.2);
    expect(oldPageWords($page->html()))->toContain('The price changed, so nothing was read.')->toContain('Read 2 calls for $0.60')->and(ClientFactSource::query()->count())->toBe(0);
});

it('asks which voice is theirs with what each one said, and takes the answer', function () {
    $two = array_map(fn (array $line): array => [['Me' => 'A', 'Client' => 'B'][$line[0]], $line[1]], READ_CALL_JOB);
    $call = oldPageCall($this->w, 1, [...$two, ['B', '<b>MARKUP</b> is what I will write there']]);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->call('read', 1, 0.2);
    expect(oldPageWords($page->html()))->toContain('Which one is you?')->toContain('Budget call')->toContain('“The website is five thousand riyals.”')->toContain('Not sure')
        ->toContain('This is me “')->toContain('nothing in this call counts as agreed.')->not->toContain('once more')->not->toContain('read again for')
        ->and($page->html())->toContain('&lt;b&gt;MARKUP')->not->toContain('<b>MARKUP');
    $page->call('voice', $call['session']->id, 'A', 0);
    expect(oldPageWords($page->html()))->not->toContain('Which one is you?')->and(readJobSource($call)->my_speaker)->toBe('A');

    // One that was read already: what reading it once more costs stands on the button that does it.
    $read = oldPageCall($this->w, 2, $two);
    $page->call('$refresh');
    readJobRun();
    $page->call('read', 1, 0.2);
    readJobRun();
    expect(oldPageWords($page->call('$refresh')->html()))->toContain('This is me · read again for $0.20 “')->toContain('If you choose a voice, it is read once more.');
    // Whoever opens the page later sees the question alone, without an empty part above it; and its buttons say what they do in
    // words a browser understands.
    $later = html_entity_decode(Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->html(), ENT_QUOTES);
    preg_match_all('/wire:click="([^"]+)"/', $later, $presses);
    $id = $read['session']->id;
    expect(substr_count($later, '<section'))->toBe(1)->and($presses[1])->toBe(["voice('$id', 'A', 0.2)", "voice('$id', 'B', 0.2)", "voice('$id', null, 0)"]);
    $page->call('voice', $id, null, 0);
    expect(oldPageWords($page->html()))->not->toContain('Which one is you?')->and($this->model->asked)->toBe(2);
});

it('says nothing about a new call that is read by itself, and offers no Stop for it', function () {
    readJobCall($this->w);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id]);
    expect(oldPageWords($page->html()))->toBe('');
    oldPageCall($this->w, 1);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.01);
    expect(oldPageWords($page->call('$refresh')->html()))->toContain('Read earlier calls')->toContain('That is not enough')->not->toContain('Stop')->not->toContain('Reading earlier calls');
});

it('says that a call is too long and asks no price for it, in both languages', function (string $locale, string $says) {
    app()->setLocale($locale);
    readJobShut(fn (): array => readJobCall($this->w, READ_CALL_JOB, ['started_at' => now()->subMonth(), 'ended_at' => now()->subMonth()->addHours(3), 'duration_ms' => 3 * 3_600_000]));
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id]);

    expect(oldPageWords($page->html()))->toEndWith($says)->not->toContain('$')->and($page->html())->not->toContain('data-old-yes', 'role="status"');
    // Beside one that can be read, only that one has a price.
    oldPageCall($this->w, 2);
    expect(oldPageWords(Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->html()))->toContain($says)->toContain('$0.20')->not->toContain('$1.40');
})->with([['en', '1 call is too long to be read to its end.'], ['ur', '1 کال اتنی لمبی ہے کہ آخر تک نہیں پڑھی جا سکتی۔']]);

it('says why nothing can be read', function () {
    oldPageCall($this->w, 1);
    $this->w['client']->update(['ai_notes' => false]);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id]);
    expect(oldPageWords($page->html()))->toContain('AI notes are off for this project.')->not->toContain('Read 1 call');
});

it('stands over the recordings of the project, in Urdu too', function () {
    oldPageCall($this->w, 1);
    Livewire::test(ViewClient::class, ['record' => $this->w['client']->id])->set('tab', 'recordings')->assertSeeLivewire(OldCalls::class);
    app()->setLocale('ur');
    $words = oldPageWords(Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->html());
    // Only the name keeps its Latin letters.
    expect($words)->toContain('$0.20 میں 1 کال پڑھیں')->toContain('Madad ان میں')->and(str_replace('Madad', '', $words))->not->toMatch('/[a-z]{4,}/');
});

it('is there for nobody else, and never while Madad is shut', function (Closure $but) {
    oldPageCall($this->w, 1);
    $page = Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->assertOk();
    $but($this->w);
    expect(OldCalls::shownFor($this->w['client']->refresh()))->toBeFalse();
    Livewire::test(OldCalls::class, ['clientId' => $this->w['client']->id])->assertNotFound();
    $page->call('read', 1, 0.2)->assertNotFound();
    expect(ClientFactSource::query()->count())->toBe(0);
})->with([
    'shut' => [fn () => config(['madad.open' => false])],
    'switched off' => [fn () => madadFlag('md_people', false)],
    'put away' => [fn (array $w) => $w['client']->forceFill(['archived_at' => now()])->save()],
    'somebody else' => [fn () => test()->actingAs(Fx::user(), 'web')],
    'a teammate' => [function (array $w): void {
        // In the very same workspace, so only the question whose file it is keeps them out.
        $mate = Fx::user();
        $team = $w['client']->workspace()->firstOrFail();
        app(Workspaces::class)->addMember($team, $mate, WorkspaceRole::Admin);
        app(Workspaces::class)->switchTo($mate, $team);
        test()->actingAs($mate->refresh(), 'web');
        expect(CurrentWorkspace::id())->toBe($team->id);
    }],
]);

it('begins no Urdu sentence of the page with a Latin word, because the console takes the direction of a line from its first letter', function () {
    preg_match_all('/(?:__|trans_choice)\(\'([^\']+)\'/', (string) file_get_contents(resource_path('views/livewire/madad/old-calls.blade.php')), $found);
    $urdu = array_map(static fn (string $text): string => __($text, locale: 'ur'), $found[1]);
    expect(count($urdu))->toBeGreaterThan(20)
        ->and(array_values(preg_grep('/(?:^|\|)(?![^\p{L}]*\x{200F})[^\p{L}:]*\p{Latin}/u', $urdu) ?: []))->toBe([]);
});
