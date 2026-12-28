<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureMadadOpen;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\MadadPublicPage;
use App\Http\Middleware\OwnWindow;
use App\Models\CaptureSession;
use App\Providers\MadadServiceProvider;
use App\Services\ShareLinks;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Madad's doors (App\Providers\MadadServiceProvider, docs/MADAD_API.md): shut by default; and every address behind them
| has its locks and its case. The checks are proven on a made-up card (madadCard()): each thing left out is named.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';

uses(ApiClient::class);

/** The files of pages without sign-in that may be in routes/madad: a new one is a decision, never an accident. */
const MADAD_PUBLIC_FILES = ['AG-08b.public.php', 'AG-10.public.php', 'AG-11.public.php', 'MM-13a.public.php'];

/**
 * The relay addresses that belong to nobody: the public keys of calls, the open engines, the companies' keys. Their case says
 * so itself, and no check here can see that an answer holds things of people: whoever adds one reads what it answers first.
 */
const MADAD_NOBODYS = ['api.internal.madad.call-keys', 'api.internal.madad.engine-keys', 'api.internal.madad.engines'];

afterEach(function (): void {
    foreach ($this->madadFolders ?? [] as $folder) {
        (new Filesystem)->deleteDirectory($folder);
    }
});

const MADAD_API = <<<'PHP'
    <?php
    use App\Http\Middleware\EnsureCanRecord;
    use App\Http\Middleware\EnsureMadadOpen;
    use App\Models\CaptureSession;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Route;

    Route::middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->group(function (): void {
        Route::get('/notes', fn (Request $request) => ['data' => CaptureSession::query()->where('user_id', $request->user()->user_id)->pluck('title')])->name('notes');
        Route::get('/notes/{id}', fn (Request $request, string $id) => ['id' => CaptureSession::query()->where('user_id', $request->user()->user_id)->findOrFail($id)->id])->name('notes.show');
    });
    Route::post('/notes/{id}/links', function (Request $request, string $id) {
        $mine = CaptureSession::query()->where('user_id', $request->user()->user_id);
        $note = (clone $mine)->findOrFail($id);

        return ['id' => $note->id, 'other' => $mine->findOrFail($request->json('note_id'))->id];
    })->middleware(['abilities:sessions:write', EnsureMadadOpen::class.':md_window', EnsureCanRecord::class.':ownContent'])->name('notes.link');
    PHP;

const MADAD_WEB = <<<'PHP'
    <?php
    use App\Http\Middleware\EnsureMadadOpen;
    use App\Models\CaptureSession;
    use Illuminate\Support\Facades\Route;

    Route::get('/notes/{id}', fn (string $id) => ['id' => CaptureSession::query()->where('user_id', auth()->id())->findOrFail($id)->id])->middleware(EnsureMadadOpen::class.':md_window')->name('notes.show');
    PHP;

const MADAD_RELAY = <<<'PHP'
    <?php
    use App\Models\CaptureSession;
    use App\Models\User;
    use App\Services\InterfaceFlags;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Route;

    Route::post('/notes/{id}', function (Request $request, string $id) {
        $note = CaptureSession::query()->withoutGlobalScopes()
            ->where('device_id', $request->json('device_id'))->findOrFail($id);
        abort_unless(app(InterfaceFlags::class)->active('md_window', User::query()->findOrFail($note->user_id), $note->workspace_id), 404);

        return ['id' => $note->id];
    })->name('notes.store');
    PHP;

const MADAD_PUBLIC = <<<'PHP'
    <?php
    use App\Models\CaptureSession;
    use App\Models\User;
    use App\Services\InterfaceFlags;
    use App\Services\ShareLinks;
    use Illuminate\Support\Facades\Route;

    Route::get('/{token}', function (string $token) {
        $link = app(ShareLinks::class)->find($token);
        abort_unless($link?->isOpen() === true, 404);
        $note = CaptureSession::query()->withoutGlobalScopes()->findOrFail($link->capture_session_id);
        abort_unless(app(InterfaceFlags::class)->active('md_agreed', User::query()->findOrFail($note->user_id), $note->workspace_id), 404);

        return response('<p>The page of the link</p>');
    })->name('page');
    PHP;

const MADAD_CASES = <<<'PHP'
    <?php
    use App\Models\Device;
    use Tests\Feature\Security\Support\SecurityFixtures as Fx;

    $note = fn (Device $owner) => Fx::session($owner->user, $owner, ['title' => 'OWNERS-NOTE', 'workspace_id' => $owner->workspace_id]);

    return [
        'api.madad.notes' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200, 'list' => true,
            'make' => fn (Device $owner) => ['uri' => '/api/madad/notes', 'secret' => $note($owner)->title]],
        'api.madad.notes.show' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/api/madad/notes/'.$note($owner)->id]],
        'api.madad.notes.link' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_window', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/api/madad/notes/'.$note($owner)->id.'/links', 'body' => ['note_id' => $note($owner)->id]],
            'mixes' => fn (Device $owner, Device $stranger) => [['uri' => '/api/madad/notes/'.$note($owner)->id.'/links', 'body' => ['note_id' => $note($stranger)->id]]]],
        'madad.notes.show' => ['method' => 'GET', 'flag' => 'md_window', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/madad/notes/'.$note($owner)->id]],
        'api.internal.madad.notes.store' => ['method' => 'POST', 'flag' => 'md_window', 'answer' => 200,
            'make' => fn (Device $owner) => ['uri' => '/api/internal/madad/notes/'.$note($owner)->id, 'body' => ['device_id' => $owner->id]],
            'mixes' => fn (Device $owner, Device $stranger) => [['uri' => '/api/internal/madad/notes/'.$note($owner)->id, 'body' => ['device_id' => $stranger->id]]]],
        'public.madad.page' => ['method' => 'GET', 'flag' => 'md_agreed', 'answer' => 200, 'links' => fn (Device $owner) => madadLinks($note($owner))],
    ];
    PHP;

/**
 * Three links of [$note] by their secrets: one that opens, one that ended and one that was taken back.
 *
 * @return array{right: string, ended: string, 'taken back': string}
 */
function madadLinks(CaptureSession $note): array
{
    $made = [];
    foreach (['right', 'ended', 'taken back'] as $which) {
        ['link' => $link, 'url' => $url] = app(ShareLinks::class)->create($note, 3600, null, false, 'Owner');
        $link->update(match ($which) {
            'ended' => ['expires_at' => now()->subMinute()],
            'taken back' => ['revoked_at' => now()],
            default => ['created_by' => 'Owner'],
        });
        $made[$which] = basename($url);
    }

    return $made;
}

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
    $files += ['routes/ZZ-01.api.php' => MADAD_API, 'routes/ZZ-01.web.php' => MADAD_WEB, 'routes/ZZ-01.relay.php' => MADAD_RELAY,
        'routes/ZZ-01.public.php' => MADAD_PUBLIC, 'cases/ZZ-01.php' => MADAD_CASES];
    foreach (array_filter($files, is_string(...)) as $name => $text) {
        (new Filesystem)->ensureDirectoryExists(dirname($folder.'/'.$name));
        file_put_contents($folder.'/'.$name, $text);
    }

    return ['routes' => $folder.'/routes', 'cases' => $folder.'/cases'];
}

/** @return list<string> every address under Madad's places */
function madadPlaces(): array
{
    return array_values(array_filter(array_map(static fn ($route): string => $route->uri(), Route::getRoutes()->getRoutes()),
        static fn (string $uri): bool => preg_match('#^((api/|api/internal/)?madad|m)(/|$)#', $uri) === 1));
}

/** Replaces [$old] in [$file], which must have it: a made-up mistake that changes nothing would prove nothing. */
function madadMistake(string $file, string $old, string $new): string
{
    return str_contains($file, $old) ? str_replace($old, $new, $file) : throw new LogicException("Not in the made-up card: {$old}");
}

it('keeps the doors shut: no address of Madad exists', function (): void {
    expect(config('madad.open'))->toBeFalse()->and(madadPlaces())->toBe([]);

    foreach (['/api/madad', '/api/madad/notes', '/api/internal/madad/notes', '/madad', '/madad/notes', '/m/'.str_repeat('a', 43)] as $uri) {
        $this->api()->getJson($uri)->assertNotFound();
        $this->api()->postJson($uri)->assertNotFound();
    }
});

it('opens for a clear yes only', function (string $said, bool $open): void {
    $_SERVER['MADAD_OPEN'] = $said;
    try {
        expect((require config_path('madad.php'))['open'])->toBe($open);
    } finally {
        unset($_SERVER['MADAD_OPEN']);
    }
})->with([['true', true], ['1', true], ['on', true], ['yes', true], ['false', false], ['0', false], ['off', false], ['no', false], ['', false], ['maybe', false]]);

it('reads the cards only for the setting, and nothing itself once the routes are cached', function (): void {
    ['routes' => $folder] = madadCard($this);
    $this->app->setBasePath(dirname($folder));
    (new Filesystem)->ensureDirectoryExists($folder.'/madad');
    foreach (glob($folder.'/*.php') as $file) {
        copy($file, $folder.'/madad/'.basename($file));
    }

    foreach ([false, null, 'true', 1] as $shut) {
        config(['madad.open' => $shut]);
        (new MadadServiceProvider($this->app))->boot();
        expect(madadPlaces())->toBe([]);
    }
    config(['madad.open' => true]);
    $this->app->instance('routes.cached', true);
    (new MadadServiceProvider($this->app))->boot();
    expect(madadPlaces())->toBe([]);
    $this->app->instance('routes.cached', false);
    (new MadadServiceProvider($this->app))->boot();
    expect(madadPlaces())->toHaveCount(6);
});

it('answers 404 behind every door once the setting is off, whatever routes are cached', function (): void {
    $card = madadCard($this);
    madadOpen($card['routes']);
    assistRelaySetUp();
    config(['madad.open' => false]);

    foreach (madadPlaces() as $uri) {
        foreach (['GET', 'POST'] as $method) {
            expect($this->api()->json($method, '/'.str_replace(['{id}', '{token}'], [Fx::MISSING_ID, str_repeat('a', 43)], $uri))->status())->toBeIn([404, 405]);
        }
    }
    $this->api()->getJson('/api/madad/notes')->assertNotFound();
    $this->api()->getJson('/madad/notes/'.Fx::MISSING_ID)->assertNotFound();
    $this->api()->postJson('/api/internal/madad/notes/'.Fx::MISSING_ID)->assertNotFound();
});

it('has the locks of today\'s addresses at each door', function (string $kind, string $today): void {
    // A lock today's addresses get must come to Madad's door too: this names it.
    $locks = array_filter(madadLocks(Route::getRoutes()->getByName($today)), fn (string $lock): bool => ! str_starts_with($lock, CheckAbilities::class));

    expect(array_values(array_diff(madadDoorLocks($kind), [EnsureMadadOpen::class])))->toEqualCanonicalizing(array_values($locks));
})->with([['api', 'api.config'], ['web', 'admin.screens.media'], ['relay', 'api.internal.assist.facts']]);

it('has every lock of the web\'s door at a window of the app, with its own in place of the sign-in', function (): void {
    [$web, $window] = [madadDoorLocks('web'), madadDoorLocks('window')];

    // The same limit, counted by the person of the window (PageWindowTest).
    expect(array_values(array_diff($web, $window)))->toEqualCanonicalizing([Authenticate::class.':web', AuthenticateSession::class, ThrottleRequests::class.':console-media'])
        ->and(array_values(array_diff($window, $web)))->toEqualCanonicalizing([OwnWindow::class, InWindow::class, ThrottleRequests::class.':madad-window'])
        ->and(array_values(array_diff($window, madadDoorLocks('door'))))->toContain(InWindow::class);
});

it('gives every address of every card its locks and its case, and the right answers', function (): void {
    $routes = madadOpen(base_path('routes/madad'));

    expect(madadRouteFaults($routes, base_path('routes/madad'), __DIR__.'/routes', MADAD_PUBLIC_FILES))->toBe([]);
    assistRelaySetUp();
    expect(madadAnswerFaults($this, madadCases(__DIR__.'/routes')))->toBe([]);
});

it('has every relay address that says it belongs to nobody on a short list', function (): void {
    $nobodys = array_keys(array_filter(madadCases(__DIR__.'/routes'), static fn (array $case): bool => $case['nobodys'] ?? false));

    expect($nobodys)->toEqualCanonicalizing(MADAD_NOBODYS);
});

it('passes a made-up card that does all of it', function (): void {
    $card = madadCard($this);
    $routes = madadOpen($card['routes']);

    expect($routes)->toHaveCount(6)
        ->and(madadRouteFaults($routes, $card['routes'], $card['cases'], ['ZZ-01.public.php']))->toBe([]);
    assistRelaySetUp();
    expect(madadAnswerFaults($this, madadCases($card['cases'])))->toBe([]);
});

it('fails for an address without a case, a lock, a right or a name', function (array $files, string $fault): void {
    $card = madadCard($this, $files);

    expect(madadRouteFaults(madadOpen($card['routes']), $card['routes'], $card['cases'], ['ZZ-01.public.php']))->toContain($fault);
})->with([
    'no case file' => [['cases/ZZ-01.php' => null], 'api.madad.notes.show: has no case in tests/Feature/Madad/routes'],
    'one address without its case' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'madad.notes.show'", "'madad.notes.other'")], 'madad.notes.show: has no case in tests/Feature/Madad/routes'],
    'a case for no address' => [['routes/ZZ-01.web.php' => null], 'madad.notes.show: has a case and no address'],
    'an app address that leaves the sign-in out' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, "->name('notes.show')", "->withoutMiddleware('auth:sanctum')->name('notes.show')")],
        'api.madad.notes.show: stands without the lock Illuminate\Auth\Middleware\Authenticate:sanctum'],
    'a page that leaves the sign-in out' => [['routes/ZZ-01.web.php' => madadMistake(MADAD_WEB, "->name('notes.show')", "->withoutMiddleware('auth:web')->name('notes.show')")],
        'madad.notes.show: stands without the lock Illuminate\Auth\Middleware\Authenticate:web'],
    'a relay address that leaves the signature out' => [['routes/ZZ-01.relay.php' => madadMistake(MADAD_RELAY, "->name('notes.store')", "->withoutMiddleware(App\Http\Middleware\VerifyAssistRelay::class)->name('notes.store')")],
        'api.internal.madad.notes.store: stands without the lock App\Http\Middleware\VerifyAssistRelay'],
    'a public address that leaves its limit out' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "->name('page')", "->withoutMiddleware('App\Http\Middleware\MadadPublicPage:ZZ-01')->name('page')")],
        'public.madad.page: stands without the lock App\Http\Middleware\MadadPublicPage:{card}'],
    'an address that leaves the setting out' => [['routes/ZZ-01.web.php' => madadMistake(MADAD_WEB, "->name('notes.show')", '->withoutMiddleware(EnsureMadadOpen::class)->name(\'notes.show\')')],
        'madad.notes.show: stands without the lock App\Http\Middleware\EnsureMadadOpen'],
    'an app address with no right' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, "'abilities:library:read', ", '')], 'api.madad.notes: names no right (abilities:…)'],
    'another right than its case says' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, 'abilities:library:read', 'abilities:config:read')], 'api.madad.notes: needs config:read, its case says library:read'],
    'a change with the right to read' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, 'abilities:sessions:write', 'abilities:library:read')],
        'api.madad.notes.link: is no GET, so it needs a right to write (abilities:sessions:write), not one that only reads'],
    'a list that has an id in its address' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'madad.notes.show' => [", "'madad.notes.show' => ['list' => true, ")],
        'madad.notes.show: names a thing in its address, so others get 404 and its case is no list'],
    'no name' => [['routes/ZZ-01.web.php' => madadMistake(MADAD_WEB, "->name('notes.show')", '')], 'madad/notes/{id}: has no name'],
    'two addresses with one name' => [['routes/ZZ-02.api.php' => madadMistake(MADAD_API, '/notes', '/other')], 'api.madad.notes.show: two addresses have this name'],
    'two case files with one name' => [['cases/ZZ-02.php' => MADAD_CASES], 'madad.notes.show: two case files have this name'],
    'one address for more than one method' => [['routes/ZZ-01.web.php' => madadMistake(MADAD_WEB, "Route::get('/notes/{id}'", "Route::match(['GET', 'POST'], '/notes/{id}'")],
        'madad.notes.show: answers more than one method; give each its own address'],
    'an answer that proves nothing' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'answer' => 200, 'links'", "'answer' => 404, 'links'")], 'public.madad.page: its case\'s answer is no success, so it proves nothing'],
    'a page that says it is nobody\'s' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'madad.notes.show' => [", "'madad.notes.show' => ['nobodys' => true, ")],
        'madad.notes.show: only an address of the relay that names nothing may be nobody\'s'],
    'a relay address of a thing that says it is nobody\'s' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'api.internal.madad.notes.store' => [", "'api.internal.madad.notes.store' => ['nobodys' => true, ")],
        'api.internal.madad.notes.store: only an address of the relay that names nothing may be nobody\'s'],
    'one flag of several that is not Madad\'s' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'md_agreed'", "['md_agreed', 'live_assist']")], 'public.madad.page: its case names no flag of Madad\'s'],
    'another answer while its flag is off' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'md_agreed', ", "'md_agreed', 'off' => 200, ")], 'public.madad.page: its case\'s answer while its flag is off is neither 404 nor 403 turned_off'],
    'a case without its flag' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'md_agreed'", "'md_unheard_of'")], 'public.madad.page: its case names no flag of Madad\'s'],
    'a public address with an id' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "Route::get('/{token}'", "Route::get('/{token}/{id}'")], 'public.madad.page: a public address has the link\'s {token} in it and nothing else'],
    'a public address without its secret' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "Route::get('/{token}'", "Route::get('/{id}'")], 'public.madad.page: a public address has the link\'s {token} in it and nothing else'],
]);

it('lets a case say that any of several flags opens it, that it answers 403 turned_off, and that it is nobody\'s', function (): void {
    $card = madadCard($this, [
        'routes/ZZ-01.api.php' => <<<'PHP'
            <?php
            use App\Models\CaptureSession;
            use App\Services\InterfaceFlags;
            use Illuminate\Http\Request;
            use Illuminate\Support\Facades\Route;

            Route::post('/tickets/{id}', function (Request $request, string $id) {
                $flags = app(InterfaceFlags::class);
                $call = CaptureSession::query()->where('user_id', $request->user()->user_id)->findOrFail($id);
                $on = array_filter(['gt_captions', 'md_window'], fn (string $flag): bool => $flags->active($flag, $request->user()->user, $request->user()->workspace_id));

                return $on === [] ? response()->json(['message' => 'Turned off.', 'code' => 'turned_off'], 403) : response()->json(['id' => $call->id], 201);
            })->middleware(['abilities:stt:token', App\Http\Middleware\EnsureCanRecord::class])->name('tickets.store');
            PHP,
        'routes/ZZ-01.relay.php' => "<?php\nIlluminate\\Support\\Facades\\Route::get('/keys', fn () => ['keys' => []])->name('keys');\n",
        'routes/ZZ-01.web.php' => null, 'routes/ZZ-01.public.php' => null,
        'cases/ZZ-01.php' => <<<'PHP'
            <?php
            use App\Models\Device;
            use Tests\Feature\Security\Support\SecurityFixtures as Fx;

            return [
                'api.madad.tickets.store' => ['method' => 'POST', 'right' => 'stt:token', 'flag' => ['gt_captions', 'md_window'], 'off' => 403, 'answer' => 201,
                    'make' => fn (Device $owner) => ['uri' => '/api/madad/tickets/'.Fx::session($owner->user, $owner, ['workspace_id' => $owner->workspace_id])->id]],
                'api.internal.madad.keys' => ['method' => 'GET', 'nobodys' => true, 'answer' => 200, 'make' => fn () => ['uri' => '/api/internal/madad/keys']],
            ];
            PHP,
    ]);
    $routes = madadOpen($card['routes']);
    $cases = madadCases($card['cases']);
    assistRelaySetUp();

    expect(madadRouteFaults($routes, $card['routes'], $card['cases'], []))->toBe([])->and(madadAnswerFaults($this, $cases))->toBe([]);
    // Each is held to what its case says.
    unset($cases['api.madad.tickets.store']['off']);
    $cases['api.internal.madad.keys']['make'] = fn (): array => ['uri' => '/api/internal/madad/keys?call=1'];
    expect(madadAnswerFaults($this, $cases))->toContain('api.madad.tickets.store: the owner while gt_captions, md_window is off gets 403, not 404')
        ->toContain('api.internal.madad.keys: is sent something, so it is not nobody\'s: its case needs a flag and mixes');
});

it('holds an address that is asked about many things at once to naming each one it refuses', function (string $old, string $new, array $faults): void {
    $relay = <<<'PHP'
        <?php
        use App\Models\CaptureSession;
        use App\Services\InterfaceFlags;
        use Illuminate\Http\Request;
        use Illuminate\Support\Facades\Route;

        Route::post('/notes/ended', function (Request $request) {
            $open = CaptureSession::query()->withoutGlobalScopes()->with('user')->whereIn('id', $request->json('notes'))->where('title', 'OPEN')->get()
                ->filter(fn (CaptureSession $note): bool => app(InterfaceFlags::class)->active('md_window', $note->user, $note->workspace_id));

            return ['ended' => array_values(array_diff($request->json('notes'), $open->modelKeys()))];
        })->name('notes.ended');
        PHP;
    $card = madadCard($this, [
        'routes/ZZ-01.api.php' => null, 'routes/ZZ-01.web.php' => null, 'routes/ZZ-01.public.php' => null,
        'routes/ZZ-01.relay.php' => $old === '' ? $relay : madadMistake($relay, $old, $new),
        'cases/ZZ-01.php' => <<<'PHP'
            <?php
            use App\Models\Device;
            use Tests\Feature\Security\Support\SecurityFixtures as Fx;

            $ask = fn (string ...$ids): array => ['uri' => '/api/internal/madad/notes/ended', 'body' => ['notes' => $ids]];

            return ['api.internal.madad.notes.ended' => ['method' => 'POST', 'flag' => 'md_window', 'answer' => 200, 'refused_in' => 'ended',
                'make' => fn (Device $owner) => $ask(Fx::session($owner->user, $owner, ['title' => 'OPEN'])->id),
                'mixes' => fn (Device $owner, Device $stranger) => [$ask(Fx::MISSING_ID, Fx::session($stranger->user, $stranger, ['title' => 'SHUT'])->id)]]];
            PHP,
    ]);
    $routes = madadOpen($card['routes']);
    assistRelaySetUp();

    expect(madadRouteFaults($routes, $card['routes'], $card['cases'], []))->toBe([])
        ->and(madadAnswerFaults($this, madadCases($card['cases'])))->toBe(array_map(fn (string $fault): string => "api.internal.madad.notes.ended: {$fault}", $faults));
})->with([
    'a right one' => ['', '', []],
    'one that knows every note' => ["->where('title', 'OPEN')", '', ['the relay with things that do not belong together (1) is not told every one of them in ended']],
    'one that asks no flag' => ["->active('md_window', \$note->user, \$note->workspace_id)", '->rules() !== null', ['the relay while md_window is off is not told every one of them in ended']],
    'one that refuses all' => ["->where('title', 'OPEN')", "->where('title', 'NONE')", ['the relay is told in ended what is fine']],
    'one that answers without its list' => ["return ['ended' => ", "return ['other' => ", ['the relay with things that do not belong together (1) is not told every one of them in ended',
        'the relay while md_window is off is not told every one of them in ended', 'the relay is told in ended what is fine']],
]);

it('lets only an address that is sent a list answer that way', function (): void {
    $card = madadCard($this, ['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'api.internal.madad.notes.store' => [", "'api.internal.madad.notes.store' => ['refused_in' => 'ended', ")]);

    expect(madadRouteFaults(madadOpen($card['routes']), $card['routes'], $card['cases'], ['ZZ-01.public.php']))
        ->toBe(['api.internal.madad.notes.store: only an address of the relay that is sent a list of things may name them in its answer in place of a 404']);
});

it('opens for any one of the flags an address names', function (): void {
    $device = Fx::device();
    Route::middleware(['api', 'auth:sanctum', EnsureMadadOpen::class.':gt_captions,md_window'])->get('/api/two-flags', fn () => ['ok' => true]);
    config(['madad.open' => true]);

    foreach ([[[], 404], [['gt_captions'], 200], [['md_window'], 200], [['md_agreed'], 404]] as [$on, $status]) {
        madadFlag(['gt_captions', 'md_window', 'md_agreed'], false);
        madadFlag($on, true);
        expect($this->api(Fx::token($device))->getJson('/api/two-flags')->status())->toBe($status);
    }
});

it('fails for a public file nobody allowed', function (): void {
    $card = madadCard($this);

    expect(madadRouteFaults(madadOpen($card['routes']), $card['routes'], $card['cases'], MADAD_PUBLIC_FILES))->toBe(['ZZ-01.public.php: is not on the list of public files (MADAD_PUBLIC_FILES)']);
});

const MADAD_MINE = "->where('user_id', \$request->user()->user_id)->findOrFail(\$id)";
const MADAD_NO_OWNER = '->withoutGlobalScope(App\Models\Scopes\OwnerScope::class)';

it('fails for an address that answers the wrong person', function (array $files, string $fault, ?string $only = null): void {
    $card = madadCard($this, $files);
    madadOpen($card['routes']);
    assistRelaySetUp();
    $cases = madadCases($card['cases']);

    expect(madadAnswerFaults($this, array_intersect_key($cases, [explode(':', $fault)[0] => true])))->toContain($fault);
})->with([
    'a workspace-wide read where it is one person\'s' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, MADAD_MINE, MADAD_NO_OWNER.'->findOrFail($id)')],
        'api.madad.notes.show: another person of the workspace gets 200, not 404'],
    'a read across workspaces' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, MADAD_MINE, '->withoutGlobalScopes()->findOrFail($id)')],
        'api.madad.notes.show: another workspace gets 200, not 404'],
    'a read across the owner\'s own workspaces' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, MADAD_MINE, '->withoutGlobalScopes()'.MADAD_MINE)],
        'api.madad.notes.show: the owner in their other workspace gets 200, not 404'],
    'a list with what is another\'s' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, "->where('user_id', \$request->user()->user_id)->pluck", MADAD_NO_OWNER.'->pluck')],
        "api.madad.notes: another person of the workspace reads what is the owner's"],
    'a second thing nobody checks' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, "\$mine->findOrFail(\$request->json('note_id'))->id", "\$request->json('note_id')")],
        'api.madad.notes.link: the owner with things that do not belong together (1) gets 200, not 404'],
    'a change by somebody who may only look' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, ", EnsureCanRecord::class.':ownContent'", '')], 'api.madad.notes.link: the owner as a viewer gets 200, not 403'],
    'two things and no mixes' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'mixes' => fn (Device \$owner, Device \$stranger) => [['uri' => '/api/madad/", "'left out' => fn (Device \$owner, Device \$stranger) => [['uri' => '/api/madad/")],
        'api.madad.notes.link: names more than one thing, so its case needs mixes: one of the owner\'s, one of another\'s'],
    'a list that is sent an id' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "['uri' => '/api/madad/notes', ", "['uri' => '/api/madad/notes', 'body' => ['note_id' => \$note(\$owner)->id], ")],
        'api.madad.notes: names a thing in what it is sent, so others get 404 and its case is no list'],
    'a list that is sent an id in its query' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "['uri' => '/api/madad/notes', ", "['uri' => '/api/madad/notes?call='.\$note(\$owner)->id, ")],
        'api.madad.notes: names a thing in what it is sent, so others get 404 and its case is no list'],
    'an app address open while its flag is off' => [['routes/ZZ-01.api.php' => madadMistake(MADAD_API, ", EnsureMadadOpen::class.':md_window'", '')], 'api.madad.notes.show: the owner while md_window is off gets 200, not 404'],
    'a page of the whole workspace' => [['routes/ZZ-01.web.php' => madadMistake(MADAD_WEB, "->where('user_id', auth()->id())", MADAD_NO_OWNER)],
        'madad.notes.show: another person of the workspace gets 200, not 404'],
    'a relay address that takes any ids' => [['routes/ZZ-01.relay.php' => madadMistake(MADAD_RELAY, "\n        ->where('device_id', \$request->json('device_id'))", '')],
        'api.internal.madad.notes.store: the relay with things that do not belong together (1) gets 200, not 404'],
    'a relay address open while its flag is off' => [['routes/ZZ-01.relay.php' => madadMistake(MADAD_RELAY, 'abort_unless(', 'abs(0); value(')], 'api.internal.madad.notes.store: the relay while md_window is off gets 200, not 404'],
    'an answer other than its case says' => [['cases/ZZ-01.php' => madadMistake(MADAD_CASES, "'GET', 'flag' => 'md_window', 'answer' => 200", "'GET', 'flag' => 'md_window', 'answer' => 201")], 'madad.notes.show: the owner gets 200, not 201'],
    // The pages opened by a link.
    'an ended link that says so' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, 'abort_unless($link?->isOpen() === true, 404);', 'abort_if($link === null, 404); abort_unless($link->isOpen(), 410);')],
        'public.madad.page: a link that ended has another status than an unknown one'],
    'a taken-back link that still opens' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, '$link?->isOpen() === true', '$link !== null && $link->expires_at->isFuture()')],
        'public.madad.page: a link that was taken back has another status than an unknown one'],
    'an ended link that takes longer' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, 'abort_unless($link?->isOpen()', 'if ($link !== null && ! $link->isOpen() && $link->revoked_at === null) { usleep(60_000); } abort_unless($link?->isOpen()')],
        'public.madad.page: a link that does not open takes longer when it is ended (more than 15 ms)'],
    'a link open while its flag is off' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, 'abort_unless(app(', 'value(app(')], 'public.madad.page: a link while md_agreed is off has another status than an unknown one'],
    'a page that changes something when it opens' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "return response('<p>", "\$link->update(['created_by' => 'opened']);\n    return response('<p>")], 'public.madad.page: opening a link changes something'],
    'a page that sets a cookie' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "of the link</p>')", "of the link</p>')->cookie('seen', '1')")], 'public.madad.page: a right link: its answer sets a cookie'],
    'a secret in the log' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "return response('<p>", "logger()->info('Opened', ['link' => \$token]);\n    return response('<p>")], 'public.madad.page: a line of the log holds a link\'s secret'],
    'a secret looked up in the clear' => [['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "return response('<p>", "CaptureSession::query()->where('title', \$token)->exists();\n    return response('<p>")],
        'public.madad.page: the database gets a link\'s secret in the clear; store and look up its SHA-256'],
]);

it('counts the wrong links of a network, an IPv6 one by its /64, and always opens a right one', function (): void {
    $card = madadCard($this);
    madadOpen($card['routes']);
    madadFlag('md_agreed', true);
    $links = madadLinks(Fx::session(Fx::user()));
    $open = fn (string $token, string $from) => $this->api()->call('GET', '/m/'.$token, [], [], [], ['REMOTE_ADDR' => $from]);

    foreach (range(1, 40) as $n) {
        $answer = $open($n % 2 === 0 ? 'not-a-link' : str_repeat('a', 41).sprintf('%02d', $n), '2001:db8:1:1::'.dechex($n));
        expect($answer->status())->toBe($n <= MadadPublicPage::WRONG ? 404 : 429);
    }
    // One mobile network can be thousands of people: whoever has a right link still gets in, the next wrong one does not.
    $open($links['right'], '2001:db8:1:1::fffe')->assertOk();
    $answer = $open($links['ended'], '2001:db8:1:1::ffff')->assertStatus(429);
    expect((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(MadadPublicPage::WINDOW)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($answer->headers->getCookies())->toBe([]);
    $open($links['ended'], '2001:db8:1:2::1')->assertNotFound();
    $open($links['ended'], '203.0.113.7')->assertNotFound();
    $this->travel(MadadPublicPage::WINDOW + 1)->seconds();
    $open($links['ended'], '2001:db8:1:1::1')->assertNotFound();
});

it('never counts a link that opened, whatever the card says to it, and counts one that ends in an error', function (): void {
    $card = madadCard($this, ['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "return response('<p>", "abort_if(in_array(request('do'), ['409', '422', '429'], true), (int) request('do'));\n    abort_if(request('do') === 'break', 500);\n\n    return response('<p>")]);
    madadOpen($card['routes']);
    madadFlag('md_agreed', true);
    config(['madad.ZZ-01.wrong_links' => 2]);
    $right = madadLinks(Fx::session(Fx::user()))['right'];
    $open = fn (string $address) => $this->api()->call('GET', '/m/'.$address, [], [], [], ['REMOTE_ADDR' => '203.0.113.9'])->status();

    foreach (range(1, 5) as $n) {
        expect($open($right))->toBe(200)->and($open($right.'?do=422'))->toBe(422)->and($open($right.'?do=409'))->toBe(409)->and($open($right.'?do=429'))->toBe(429);
    }
    expect([$open($right.'?do=break'), $open('wrong'), $open('wrong'), $open($right.'?do=break'), $open($right)])->toBe([500, 404, 429, 429, 200]);
});

it('takes 120 requests a minute from one network, right links too', function (): void {
    $card = madadCard($this);
    madadOpen($card['routes']);
    madadFlag('md_agreed', true);
    $right = madadLinks(Fx::session(Fx::user()))['right'];
    $open = fn (string $from) => $this->api()->call('GET', '/m/'.$right, [], [], [], ['REMOTE_ADDR' => $from])->status();
    RateLimiter::increment('madad-public:203.0.113.10', 60, MadadPublicPage::REQUESTS - 1);

    expect([$open('203.0.113.10'), $open('203.0.113.10'), $open('203.0.113.11')])->toBe([200, 429, 200]);
});

it('takes the card\'s own number of wrong links, and its own only when it is one', function (mixed $own, int $limit): void {
    config(['madad.ZZ-01' => ['wrong_links' => $own]]);

    expect(MadadPublicPage::wrongLinks('ZZ-01'))->toBe($limit)->and(MadadPublicPage::wrongLinks('ZZ-02'))->toBe(MadadPublicPage::WRONG);
})->with([[3, 3], [0, MadadPublicPage::WRONG], [-1, MadadPublicPage::WRONG], ['many', MadadPublicPage::WRONG], [null, MadadPublicPage::WRONG]]);

it('keeps its headers and gives nothing away when a public page breaks', function (): void {
    $card = madadCard($this, ['routes/ZZ-01.public.php' => madadMistake(MADAD_PUBLIC, "return response('<p>", "throw new RuntimeException('broken');\n    return response('<p>")]);
    madadOpen($card['routes']);
    madadFlag('md_agreed', true);

    $answer = $this->api()->get('/m/'.madadLinks(Fx::session(Fx::user()))['right'])->assertStatus(500);
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->get('Referrer-Policy'))->toBe('no-referrer')->and($answer->headers->getCookies())->toBe([]);
});

it('takes only a card\'s own file names', function (string $name): void {
    $card = madadCard($this, ['routes/'.$name => '<?php']);

    expect(fn () => madadOpen($card['routes']))->toThrow(LogicException::class, $name);
})->with(['routes.php', 'ZZ-01.php', 'ZZ-01.open.php', 'zz-01.api.php', 'ZZ-01.api.old.php']);
