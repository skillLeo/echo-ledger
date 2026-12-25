<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\User;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DeletionList;
use App\Services\Projects\ProjectTree;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The list of what was deleted, kept outside the database (DeletionList): one file a day, one line each, written once the
| delete is saved and by the request that made it. It never names anyone.
*/

/** @return list<string> the lines of every day, as they are written */
function deletionLines(): array
{
    return collect(app(DeletionList::class)->files())->flatMap(fn (string $path): array => DeletionList::split((string) file_get_contents($path)))->values()->all();
}

it('writes the kind, the id, when it was made and when it went, and nothing else', function () {
    $owner = Fx::user(['name' => 'Ada Secret', 'email' => 'ada@secret.test']);
    $project = Fx::client($owner, 'Secret project');
    $this->travel(90)->minutes();

    app(ProjectTree::class)->delete($project, $owner);

    $line = json_encode(['kind' => 'project', 'id' => $project->id, 'made' => $project->created_at->getTimestamp(), 'at' => now()->getTimestamp()]);
    expect(deletionLines())->toBe([$line])
        ->and(array_keys(app(DeletionList::class)->files()))->toBe([now()->utc()->format('Ymd').'.jsonl'])
        ->and(decoct(fileperms(app(DeletionList::class)->folder()) & 0777))->toBe('700')
        ->and(decoct(fileperms(array_values(app(DeletionList::class)->files())[0]) & 0777))->toBe('600');
});

it('writes only what the database has kept', function () {
    $project = Fx::client(Fx::user());

    try {
        DB::transaction(function () use ($project): void {
            $project->delete();
            expect(deletionLines())->toBe([]);
            throw new RuntimeException('something else failed');
        });
    } catch (RuntimeException) {
        // rolled back
    }
    expect(Client::query()->withoutGlobalScopes()->whereKey($project->id)->exists())->toBeTrue()->and(deletionLines())->toBe([]);

    DB::transaction(fn () => Client::query()->withoutGlobalScopes()->findOrFail($project->id)->delete());
    expect(deletionLines())->toHaveCount(1);
});

it('says so when something is there again or was called off', function () {
    $session = Fx::session(Fx::user());
    $session->delete();
    $session->restore();

    $lines = array_map(DeletionLine::parse(...), deletionLines());
    expect(array_map(fn (DeletionLine $l): array => [$l->kind, $l->id, $l->back], $lines))
        ->toBe([['recording_trash', $session->id, false], ['recording_trash', $session->id, true]]);
});

it('knows when a row was made that was loaded without it', function () {
    $person = Fx::user();
    $this->travel(1)->hours();

    User::query()->whereKey($person->id)->first(['id', 'suspended_at'])->forceFill(['suspended_at' => now()])->save();

    expect(DeletionLine::parse(deletionLines()[0])?->made)->toBe($person->created_at->getTimestamp());
});

it('keeps a whole line whole after one a crash cut off', function () {
    $list = app(DeletionList::class);
    $list->openDay();
    $file = array_values($list->files())[0];
    file_put_contents($file, '{"kind":"project","id":"01JZ');

    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');

    expect(array_map(DeletionLine::parse(...), deletionLines()))->toHaveCount(2)
        ->and(DeletionLine::parse(deletionLines()[0]))->toBeNull()
        ->and(DeletionLine::parse(deletionLines()[1])?->kind)->toBe('file');
});

it('writes a second file when the first belongs to someone else', function () {
    $list = app(DeletionList::class);
    $list->openDay();
    chmod(array_values($list->files())[0], 0400);

    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');

    expect(array_keys($list->files()))->toHaveCount(2)->and(deletionLines())->toHaveCount(1);
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root may write every file');

it('says at once when a line cannot be written, and the delete stands', function () {
    config(['echoledger.deletions.path' => '/dev/null/deletions', 'echoledger.alerts.webhook_url' => 'https://alerts.example/hook', 'echoledger.alerts.cache_store' => 'array']);
    Http::fake();
    Log::spy();
    $project = Fx::client(Fx::user(), 'Secret project');

    $project->delete();

    expect(Client::query()->withoutGlobalScopes()->whereKey($project->id)->exists())->toBeFalse();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, '"kind":"project","id":"'.$project->id.'"') && ! str_contains($m, 'Secret'))->once();
    Http::assertSent(fn (Request $r): bool => str_starts_with((string) $r['title'], 'A deletion was not written to the list kept for restores'));
});

it('reads no line that is not one', function (string $json) {
    expect(DeletionLine::parse($json))->toBeNull();
})->with(['', '{', '[]', '"project"', '{"kind":"project"}', '{"kind":"Project!","id":"1","made":null,"at":1}', '{"kind":"project","id":"../1","made":null,"at":1}',
    '{"kind":"project","id":"1","made":"yesterday","at":1}', '{"kind":"project","id":"1","made":null,"at":"now"}', '{"kind":"project","id":1,"made":null,"at":1}']);

it('takes back into this server\'s list what only the off-site copy has, once', function () {
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZ1');
    $list = app(DeletionList::class);
    $day = now()->utc()->format('Ymd');
    $here = deletionLines()[0];
    $away = (new DeletionLine('file', '01JZZZZZZZZZZZZZZZZZZZZZZ2', null, now()->getTimestamp()))->json();

    expect($list->merge($day, $here."\n".$away."\n"))->toBe(1)->and($list->merge($day, $away."\n"))->toBe(0)
        ->and(deletionLines())->toBe([$here, $away]);
});
