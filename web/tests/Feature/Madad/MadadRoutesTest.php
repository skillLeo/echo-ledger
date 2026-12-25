<?php

declare(strict_types=1);

use App\Providers\MadadServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\Support\ApiClient;

/*
| Madad's door (App\Providers\MadadServiceProvider, docs/MADAD_API.md): shut by default; and every address behind it has
| its locks and its case. The checks are proven on a made-up card (madadCard()): each thing left out is named.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';

uses(ApiClient::class);

afterEach(function (): void {
    foreach ($this->madadFolders ?? [] as $folder) {
        (new Filesystem)->deleteDirectory($folder);
    }
});

const MADAD_API = <<<'PHP'
    <?php
    use App\Models\CaptureSession;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Route;

    Route::middleware('abilities:library:read')->group(function (): void {
        Route::get('/notes', fn (Request $request) => ['data' => CaptureSession::query()->where('user_id', $request->user()->user_id)->pluck('title')])->name('notes');
        Route::get('/notes/{id}', function (Request $request, string $id) {
            $note = CaptureSession::query()->where('user_id', $request->user()->user_id)->find($id);

            return $note === null ? response()->json(['error' => ['code' => 'not_found']], 404) : ['id' => $note->id];
        })->name('notes.show');
    });
    PHP;

const MADAD_WEB = <<<'PHP'
    <?php
    use App\Models\CaptureSession;
    use Illuminate\Support\Facades\Route;

    Route::get('/notes/{id}', fn (string $id) => ['id' => CaptureSession::query()->where('user_id', auth()->id())->findOrFail($id)->id])->name('notes.show');
    PHP;

const MADAD_RELAY = <<<'PHP'
    <?php
    use App\Models\CaptureSession;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Route;

    Route::post('/notes/{id}', fn (Request $request, string $id) => ['id' => CaptureSession::query()->withoutGlobalScopes()
        ->where('device_id', $request->json('device_id'))->findOrFail($id)->id])->name('notes.store');
    PHP;

const MADAD_CASES = <<<'PHP'
    <?php
    use App\Models\Device;
    use Tests\Feature\Security\Support\SecurityFixtures as Fx;

    $note = fn (Device $owner) => Fx::session($owner->user, $owner, ['title' => 'OWNERS-NOTE']);

    return [
        'api.madad.notes' => ['method' => 'GET', 'right' => 'library:read', 'answer' => 200, 'list' => true,
            'make' => fn (Device $owner) => ['uri' => '/api/madad/notes', 'secret' => $note($owner)->title]],
        'api.madad.notes.show' => ['method' => 'GET', 'right' => 'library:read', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/api/madad/notes/'.$note($owner)->id]],
        'madad.notes.show' => ['method' => 'GET', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/madad/notes/'.$note($owner)->id]],
        'api.internal.madad.notes.store' => ['method' => 'POST', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/api/internal/madad/notes/'.$note($owner)->id, 'body' => ['device_id' => $owner->id]],
            'mixes' => fn (Device $owner, Device $stranger) => [['uri' => '/api/internal/madad/notes/'.$note($owner)->id, 'body' => ['device_id' => $stranger->id]]]],
    ];
    PHP;

/**
 * A made-up card on disk, [$files] over the good ones (null leaves one out).
 *
 * @param  array<string, string|null>  $files
 * @return array{routes: string, cases: string}
 */
function madadCard(object $test, array $files = []): array
{
    $folder = storage_path('framework/testing/madad-'.bin2hex(random_bytes(6)));
    $test->madadFolders = [...($test->madadFolders ?? []), $folder];
    $files += ['routes/ZZ-01.api.php' => MADAD_API, 'routes/ZZ-01.web.php' => MADAD_WEB, 'routes/ZZ-01.relay.php' => MADAD_RELAY, 'cases/ZZ-01.php' => MADAD_CASES];
    foreach (array_filter($files, is_string(...)) as $name => $text) {
        (new Filesystem)->ensureDirectoryExists(dirname($folder.'/'.$name));
        file_put_contents($folder.'/'.$name, $text);
    }

    return ['routes' => $folder.'/routes', 'cases' => $folder.'/cases'];
}

/** @return list<string> the names of every address under Madad's places */
function madadNames(): array
{
    return array_values(array_filter(array_map(static fn ($route): string => $route->uri(), Route::getRoutes()->getRoutes()),
        static fn (string $uri): bool => preg_match('#^(api/|api/internal/)?madad(/|$)#', $uri) === 1));
}

it('keeps the door shut: no address of Madad exists', function (): void {
    expect(config('madad.open'))->toBeFalse()->and(madadNames())->toBe([]);

    foreach (['/api/madad', '/api/madad/notes', '/api/internal/madad/notes', '/madad', '/madad/notes'] as $uri) {
        $this->api()->getJson($uri)->assertNotFound();
        $this->api()->postJson($uri)->assertNotFound();
    }
});

it('opens only for the setting, and reads nothing itself once the routes are cached', function (): void {
    ['routes' => $folder] = madadCard($this);
    $this->app->setBasePath(dirname($folder));
    (new Filesystem)->ensureDirectoryExists(dirname($folder).'/routes/madad');
    foreach (glob($folder.'/*.php') as $file) {
        copy($file, $folder.'/madad/'.basename($file));
    }

    foreach ([false, null, 'true', 1] as $shut) {
        config(['madad.open' => $shut]);
        (new MadadServiceProvider($this->app))->boot();
        expect(madadNames())->toBe([]);
    }
    config(['madad.open' => true]);
    $this->app->instance('routes.cached', true);
    (new MadadServiceProvider($this->app))->boot();
    expect(madadNames())->toBe([]);
    $this->app->instance('routes.cached', false);
    (new MadadServiceProvider($this->app))->boot();
    expect(madadNames())->toHaveCount(4);
});

it('gives every address of every card its locks and its case, and the right answers', function (): void {
    $routes = madadOpen(base_path('routes/madad'));
    $cases = madadCases(__DIR__.'/routes');

    expect(madadLockFaults($routes, $cases))->toBe([]);
    assistRelaySetUp();
    expect(madadAnswerFaults($this, $cases))->toBe([]);
});

it('passes a made-up card that does all of it', function (): void {
    $card = madadCard($this);
    $routes = madadOpen($card['routes']);
    $cases = madadCases($card['cases']);

    expect(array_keys($routes))->toEqualCanonicalizing(array_keys($cases))->toHaveCount(4)
        ->and(madadLockFaults($routes, $cases))->toBe([]);
    assistRelaySetUp();
    expect(madadAnswerFaults($this, $cases))->toBe([]);
});

it('fails for an address without a case, a lock, a right or a name', function (array $files, string $fault): void {
    $card = madadCard($this, $files);

    expect(madadLockFaults(madadOpen($card['routes']), madadCases($card['cases'])))->toContain($fault);
})->with([
    'no case file' => [['cases/ZZ-01.php' => null], 'api.madad.notes.show: has no case in tests/Feature/Madad/routes'],
    'one address without its case' => [['cases/ZZ-01.php' => str_replace("'madad.notes.show'", "'madad.notes.other'", MADAD_CASES)], 'madad.notes.show: has no case in tests/Feature/Madad/routes'],
    'a case for no address' => [['routes/ZZ-01.web.php' => null], 'madad.notes.show: has a case and no address'],
    'an app address that leaves the sign-in out' => [['routes/ZZ-01.api.php' => str_replace("->name('notes.show')", "->withoutMiddleware('auth:sanctum')->name('notes.show')", MADAD_API)],
        'api.madad.notes.show: stands without the lock Illuminate\Auth\Middleware\Authenticate:sanctum'],
    'a page that leaves the sign-in out' => [['routes/ZZ-01.web.php' => str_replace("->name('notes.show')", "->withoutMiddleware('auth:web')->name('notes.show')", MADAD_WEB)],
        'madad.notes.show: stands without the lock Illuminate\Auth\Middleware\Authenticate:web'],
    'a relay address that leaves the signature out' => [['routes/ZZ-01.relay.php' => str_replace("->name('notes.store')", "->withoutMiddleware(App\Http\Middleware\VerifyAssistRelay::class)->name('notes.store')", MADAD_RELAY)],
        'api.internal.madad.notes.store: stands without the lock App\Http\Middleware\VerifyAssistRelay'],
    'an app address with no right' => [['routes/ZZ-01.api.php' => str_replace("Route::middleware('abilities:library:read')->group", 'Route::middleware([])->group', MADAD_API)], 'api.madad.notes: names no right (abilities:…)'],
    'another right than its case says' => [['routes/ZZ-01.api.php' => str_replace('abilities:library:read', 'abilities:config:read', MADAD_API)], 'api.madad.notes: needs config:read, its case says library:read'],
    'a case that calls an address with an id a list' => [['cases/ZZ-01.php' => str_replace("'madad.notes.show' => [", "'madad.notes.show' => ['list' => true, ", MADAD_CASES)],
        'madad.notes.show: names a thing in its address, so others get 404 and its case is no list'],
    'no name' => [['routes/ZZ-01.web.php' => str_replace("->name('notes.show')", '', MADAD_WEB)], 'madad.: has no name'],
]);

it('fails for an address that answers the wrong person', function (array $files, string $fault): void {
    $card = madadCard($this, $files);
    madadOpen($card['routes']);
    assistRelaySetUp();

    expect(madadAnswerFaults($this, madadCases($card['cases'])))->toContain($fault);
})->with([
    'a workspace-wide read where it is one person\'s' => [['routes/ZZ-01.api.php' => str_replace("->where('user_id', \$request->user()->user_id)->find(\$id)", '->withoutGlobalScope(App\Models\Scopes\OwnerScope::class)->find($id)', MADAD_API)],
        'api.madad.notes.show: another person of the workspace gets 200, not 404'],
    'a read across workspaces' => [['routes/ZZ-01.api.php' => str_replace("->where('user_id', \$request->user()->user_id)->find(\$id)", '->withoutGlobalScopes()->find($id)', MADAD_API)],
        'api.madad.notes.show: another workspace gets 200, not 404'],
    'a list with what is another\'s' => [['routes/ZZ-01.api.php' => str_replace("->where('user_id', \$request->user()->user_id)->pluck", '->withoutGlobalScope(App\Models\Scopes\OwnerScope::class)->pluck', MADAD_API)],
        "api.madad.notes: another person of the workspace reads what is the owner's"],
    'a page of the whole workspace' => [['routes/ZZ-01.web.php' => str_replace("->where('user_id', auth()->id())", '->withoutGlobalScope(App\Models\Scopes\OwnerScope::class)', MADAD_WEB)],
        'madad.notes.show: another person of the workspace gets 200, not 404'],
    'a relay address that takes any ids' => [['routes/ZZ-01.relay.php' => str_replace("\n    ->where('device_id', \$request->json('device_id'))", '', MADAD_RELAY)],
        'api.internal.madad.notes.store: the relay with ids that do not belong together (1) gets 200, not 404'],
    'an answer other than its case says' => [['cases/ZZ-01.php' => str_replace("'GET', 'answer' => 200", "'GET', 'answer' => 201", MADAD_CASES)], 'madad.notes.show: the owner gets 200, not 201'],
]);

it('takes only a card\'s own file names', function (string $name): void {
    $card = madadCard($this, ['routes/'.$name => '<?php']);

    expect(fn () => madadOpen($card['routes']))->toThrow(LogicException::class, $name);
})->with(['routes.php', 'ZZ-01.php', 'ZZ-01.public.php', 'zz-01.api.php', 'ZZ-01.api.old.php']);
