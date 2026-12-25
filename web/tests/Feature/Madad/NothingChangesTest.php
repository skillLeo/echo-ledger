<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/nothing_changes.php';

uses(InteractsWithDeviceApi::class);

/*
| While every switch of Madad is off, nobody notices that it is there: an app of today gets the answers it got, key by key;
| the same rows are written, the same questions go to the companies, the same number of questions goes to the database at
| most; no address answers that was not there, and no page, menu entry, word or nightly job is new.
|
| golden/nothing-changes.json holds what the server did before Madad came in, and the few things of it that were decided for
| everybody (card MQ-12). When this test is red, something of Madad shows while the door is shut: put it behind its switch.
| After a change of the server itself, on purpose: UPDATE_GOLDEN=1 php artisan test --filter=NothingChanges, and say why in
| the commit.
|
| NOTHING_CHANGES_TO=<folder> also writes everything down word for word. The same test on a server without Madad writes its
| own folder, and `php tools/compare-answers.php <before> <after>` lists every difference.
*/

const NOTHING_CHANGES = __DIR__.'/golden/nothing-changes.json';

/** Words that only Madad says. None may stand on a page of a customer or a visitor. */
const WORDS_OF_MADAD = '/\bmadad\b|مدد گار|read only, keep nothing|keep nothing|what was agreed|translated captions|second ear|\(verify\)|check amount|people (&|and) projects|numbers are never suggested/iu';

/** Compares [$now] with what is saved under [$part], or saves it; and writes [$all] to the folder of the environment. */
function sameAsBefore(string $part, array $now, array $all): void
{
    $folder = (string) getenv('NOTHING_CHANGES_TO');
    $json = static fn (mixed $what): string => json_encode($what, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if ($folder !== '') {
        file_put_contents($folder.'/'.str_replace(' ', '-', $part).'.json', $json($all));

        return;
    }
    $saved = is_file(NOTHING_CHANGES) ? json_decode((string) file_get_contents(NOTHING_CHANGES), true) : [];
    if (getenv('UPDATE_GOLDEN') === '1') {
        $saved[$part] = $now;
        ksort($saved);
        file_put_contents(NOTHING_CHANGES, $json($saved));
    }

    expect($saved)->toHaveKey($part);
    foreach ($now as $what => $is) {
        expect($is)->toBe($saved[$part][$what] ?? null, "{$part}: {$what}");
    }
    expect(array_keys($now))->toBe(array_keys($saved[$part]));
}

/** The same, for how many questions to the database each step took: fewer are welcome, more are not. */
function notMoreThanBefore(string $part, array $now): void
{
    $saved = is_file(NOTHING_CHANGES) ? json_decode((string) file_get_contents(NOTHING_CHANGES), true) : [];
    if (getenv('NOTHING_CHANGES_TO') !== false) {
        return;
    }
    if (getenv('UPDATE_GOLDEN') === '1') {
        $saved[$part] = $now;
        ksort($saved);
        file_put_contents(NOTHING_CHANGES, json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    foreach ($now as $what => $questions) {
        expect($questions)->toBeLessThanOrEqual($saved[$part][$what] ?? 0, "{$part}: {$what}");
    }
}

beforeEach(function (): void {
    $this->travelTo('2026-11-17 11:42:00');
    Mail::fake();
    $this->person = Fx::user(['name' => 'Sample Owner', 'email' => 'owner@example.test']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => now()->addDays(30)]);
    $this->device = Fx::device($this->person->fresh(), ['workspace_id' => $this->person->current_workspace_id, 'platform' => 'windows', 'name' => 'Sample PC']);
    $this->token = Fx::token($this->device);
});

it('makes the same call from its start to its notes', function (bool $launched): void {
    standsAs($launched);
    $call = oneCallOfToday($this, $this->device, $this->token);

    // A step that is refused compares nothing.
    $refused = array_filter(array_column(array_map(static fn (string $name, array $a): array => [$name, $a['status']], array_keys($call['answers']), $call['answers']), 1, 0), static fn (int $status): bool => $status >= 400);
    expect($launched ? $refused : [])->toBe([]);
    $filled = static fn (array $rows): array => ['rows' => count($rows), 'filled' => array_values(array_unique(array_merge(...array_map(static fn (array $row): array => array_keys(array_filter($row, static fn (mixed $v): bool => $v !== null)), $rows))))];
    sameAsBefore($launched ? 'a call after the launch' : 'a call', [
        ...array_combine(array_map(static fn (string $name): string => "answer: {$name}", array_keys($call['answers'])), array_map(static fn (array $a): array => ['status' => $a['status'], 'answer' => shapeOfAnswer($a['answer'])], $call['answers'])),
        'questions to the companies' => $call['asked'],
        'rows' => array_map($filled, $call['rows']),
        'rows after it is deleted' => array_map($filled, $call['rows after it is deleted']),
    ], $call);
    notMoreThanBefore($launched ? 'a call after the launch, questions to the database' : 'a call, questions to the database', $call['questions']);
})->with(['as the server starts' => false, 'as after the launch' => true])->skip(fn (): bool => ! onSqlite(), SAVED_PAGES_ON_SQLITE);

it('answers every address of the apps as before, and no new one', function (bool $launched): void {
    standsAs($launched);
    $said = addressesOfToday($this, $this->token);

    sameAsBefore($launched ? 'addresses after the launch' : 'addresses',
        array_map(static fn (array $a): array => ['status' => $a['status'], 'answer' => shapeOfAnswer($a['answer'])], $said), $said);
})->with(['as the server starts' => false, 'as after the launch' => true])->skip(fn (): bool => ! onSqlite(), SAVED_PAGES_ON_SQLITE);

it('shows the pages of before, with no new link and none of Madad\'s words', function (string $whose, bool $launched): void {
    config(['mail.default' => 'smtp']);
    Http::fake(['*' => Http::response([], 404)]);
    standsAs($launched);
    $project = Fx::client($this->person, 'Studio 54');
    $call = Fx::session($this->person, $this->device, ['client_id' => $project->id, 'title' => 'The website', 'client_ref' => '00000000-0000-4000-8000-000000000001', 'started_at' => now()->subDay()]);
    Fx::transcript($call, 'The price is fifteen thousand rupees.');
    [$panel, $who, $more] = match ($whose) {
        'a customer' => ['app', $this->person->fresh(), ["app/sessions/{$call->id}" => 'app/sessions/{recording}', "app/clients/{$project->id}" => 'app/clients/{project}', "app/clients/{$project->id}/edit" => 'app/clients/{project}/edit']],
        'the staff' => ['admin', Fx::superAdmin(['name' => 'Ayesha Khan', 'email' => 'ayesha@example.test']), []],
        default => ['', null, []],
    };
    $paths = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $first = explode('/', $route->uri())[0];
        $isOurs = $panel !== '' ? $first === $panel : ! in_array($first, ['api', 'app', 'admin', 'up', 'health', 'healthz', 'mcp', 'oauth', 'auth', 'downloads', '_debugbar'], true) && ! str_contains($first, 'livewire') && ! str_starts_with($first, '.');
        if ($isOurs && in_array('GET', $route->methods(), true) && ! str_contains($route->uri(), '{')) {
            $paths[$route->uri()] = $route->uri();
        }
    }
    ksort($paths);
    $pages = [];
    foreach ($paths + $more as $path => $name) {
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();
        if ($who !== null) {
            Filament::setCurrentPanel($panel);
            $this->actingAs($who, 'web');
        }
        $pages[$name] = pageOfToday($this->get('/'.ltrim($path, '/')));
    }

    // The staff's pages name the switches themselves.
    $said = $whose === 'the staff' ? [] : array_filter(array_map(static fn (array $page): array => array_values(preg_grep(WORDS_OF_MADAD, $page['words']) ?: []), $pages));
    expect($said)->toBe([]);
    sameAsBefore("pages for {$whose}".($launched ? ' after the launch' : ''), array_map(static function (array $page): array {
        sort($page['links']);

        return ['status' => $page['status'], 'links' => $page['links']];
    }, $pages), $pages);
})->with(['a customer', 'the staff', 'a visitor'])->with(['as the server starts' => false, 'as after the launch' => true])->skip(fn (): bool => ! onSqlite(), SAVED_PAGES_ON_SQLITE);

it('starts nothing new by itself', function (): void {
    $jobs = [];
    foreach (app(Schedule::class)->events() as $event) {
        $jobs[(string) ($event->description ?? trim((string) preg_replace('/^.*artisan\S*\s+/', '', (string) $event->command)))] = $event->expression;
    }
    ksort($jobs);

    sameAsBefore('jobs by the clock', $jobs, $jobs);
});
