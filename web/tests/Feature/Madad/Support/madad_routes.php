<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\Workspace;
use App\Providers\MadadServiceProvider;
use App\Services\Workspaces\Workspaces;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\TestCase;

/*
| What MadadRoutesTest checks of the addresses behind Madad's door (App\Providers\MadadServiceProvider), each answer a
| list of what is wrong in plain words: madadLockFaults() reads the routes, madadAnswerFaults() calls them as nobody, with
| the wrong right, as another person and as another workspace. docs/MADAD_API.md shows a case file.
*/

/**
 * Opens the door on [$folder] in this test only; the routes that came through it, by name.
 *
 * @return array<string, RouteDefinition>
 */
function madadOpen(string $folder): array
{
    $before = array_map(spl_object_id(...), Route::getRoutes()->getRoutes());
    MadadServiceProvider::load($folder);
    Route::getRoutes()->refreshNameLookups();
    $opened = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array(spl_object_id($route), $before, true)) {
            $opened[$route->getName() ?? implode('|', $route->methods()).' '.$route->uri()] = $route;
        }
    }

    return $opened;
}

/**
 * Every card's cases in [$folder], by route name.
 *
 * @return array<string, array<string, mixed>>
 */
function madadCases(string $folder): array
{
    return array_merge([], ...array_map(static fn (string $file): array => require $file, glob($folder.'/*.php') ?: []));
}

/** The kind of door [$route] came through (api, web, relay), by its name. */
function madadKind(string $name): ?string
{
    foreach (MadadServiceProvider::DOORS as $kind => $door) {
        if (str_starts_with($name, $door['as']) && $name !== $door['as']) {
            return $kind;
        }
    }

    return null;
}

/**
 * What is wrong with the routes themselves: one with no name or no case, one that dropped a lock of its door, an app
 * address with no right or another than its case says, a case for no address.
 *
 * @param  array<string, RouteDefinition>  $routes
 * @param  array<string, array<string, mixed>>  $cases
 * @return list<string>
 */
function madadLockFaults(array $routes, array $cases): array
{
    $faults = [];
    foreach ($routes as $name => $route) {
        $kind = madadKind($name);
        if ($kind === null) {
            $faults[] = "{$name}: has no name";

            continue;
        }
        // As the router runs them: groups opened, and those the route asked to leave out left out.
        $locks = Route::gatherRouteMiddleware($route);
        foreach (array_diff(Route::resolveMiddleware(MadadServiceProvider::DOORS[$kind]['middleware']), $locks, [SubstituteBindings::class]) as $lock) {
            $faults[] = "{$name}: stands without the lock {$lock}";
        }
        $rights = array_values(array_filter(array_map(static fn (string $lock): string => str_starts_with($lock, CheckAbilities::class.':') ? substr($lock, strlen(CheckAbilities::class) + 1) : '', array_filter($locks, is_string(...)))));
        $case = $cases[$name] ?? null;
        if ($kind === 'api' && $rights === []) {
            $faults[] = "{$name}: names no right (abilities:…)";
        } elseif ($kind === 'api' && $case !== null && $rights !== [$case['right'] ?? null]) {
            $faults[] = "{$name}: needs ".implode(' and ', $rights).', its case says '.($case['right'] ?? 'nothing');
        }
        if ($case === null) {
            $faults[] = "{$name}: has no case in tests/Feature/Madad/routes";
        } elseif (! in_array($case['method'] ?? null, $route->methods(), true)) {
            $faults[] = "{$name}: its case has another method";
        } elseif (($case['list'] ?? false) && $route->parameterNames() !== []) {
            $faults[] = "{$name}: names a thing in its address, so others get 404 and its case is no list";
        }
    }
    foreach (array_diff(array_keys($cases), array_keys($routes)) as $name) {
        $faults[] = "{$name}: has a case and no address";
    }

    return $faults;
}

/**
 * Three people with a device each: the owner, a member of the same workspace, and somebody in another workspace.
 *
 * @return array{owner: Device, mate: Device, stranger: Device}
 */
function madadPeople(): array
{
    $owner = Fx::user();
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $mate = Fx::user();
    app(Workspaces::class)->addMember($team, $mate);
    app(Workspaces::class)->switchTo($mate, $team);

    return ['owner' => Fx::device($owner), 'mate' => Fx::device($mate->refresh()), 'stranger' => Fx::device()];
}

/**
 * What is wrong with the answers of [$cases]' addresses.
 *
 * @param  array<string, array<string, mixed>>  $cases
 * @return list<string>
 */
function madadAnswerFaults(TestCase $test, array $cases): array
{
    // ApiClient's own api(): each call from a clean slate, or a signed-in person stays for the next one.
    $api = Closure::bind(fn (?string $token = null): TestCase => $this->api($token), $test, $test::class);
    $faults = [];
    foreach ($cases as $name => $case) {
        $kind = madadKind($name);
        ['owner' => $owner, 'mate' => $mate, 'stranger' => $stranger] = madadPeople();
        $thing = $case['make']($owner);
        $body = $thing['body'] ?? [];
        $check = static function (string $who, TestResponse $answer, int $expected) use ($name, &$faults): void {
            if ($answer->status() !== $expected) {
                $faults[] = "{$name}: {$who} gets {$answer->status()}, not {$expected}";
            }
        };
        // Somebody else gets 404, or (an address with no id in it) an answer that does not hold what is the owner's.
        $foreign = static function (string $who, TestResponse $answer) use ($name, $case, $thing, $check, &$faults): void {
            if (! ($case['list'] ?? false)) {
                $check($who, $answer, 404);

                return;
            }
            $check($who, $answer, $case['answer']);
            if (($thing['secret'] ?? '') === '') {
                $faults[] = "{$name}: a list's case names no secret of its owner's";
            } elseif (str_contains((string) $answer->getContent(), $thing['secret'])) {
                $faults[] = "{$name}: {$who} reads what is the owner's";
            }
        };
        if ($kind === 'relay') {
            $signed = static fn (string $uri, array $sent): TestResponse => $test->call($case['method'], $uri, [], [], [], madadServer(relayHeaders($case['method'], $uri, $sent === [] ? '' : (string) json_encode($sent))), $sent === [] ? '' : (string) json_encode($sent));
            $check('nobody', $api()->json($case['method'], $thing['uri'], $body), 401);
            $check('a device', $api(Fx::token($owner))->json($case['method'], $thing['uri'], $body), 401);
            $api();
            // Nobody is signed in there: ids that do not belong together are not found (one call per wrong mix).
            $mixes = $case['mixes']($owner, $stranger);
            foreach ($mixes as $n => $mix) {
                $check('the relay with ids that do not belong together ('.($n + 1).')', $signed($mix['uri'], $mix['body'] ?? []), 404);
            }
            if ($mixes === []) {
                $faults[] = "{$name}: its case names no ids that do not belong together";
            }
            $check('the relay', $signed($thing['uri'], $body), $case['answer']);

            continue;
        }
        $check('nobody', $api()->json($case['method'], $thing['uri'], $body), 401);
        if ($kind === 'api') {
            $others = array_values(array_diff(Device::ABILITIES, [$case['right']]));
            $check('the owner with every other right', $api(Fx::token($owner, $others))->json($case['method'], $thing['uri'], $body), 403);
        }
        $as = static function (Device $who) use ($api, $test, $kind, $case, $thing, $body): TestResponse {
            $api($kind === 'api' ? Fx::token($who) : null);
            if ($kind === 'web') {
                $test->actingAs($who->user()->firstOrFail(), 'web');
            }

            return $test->json($case['method'], $thing['uri'], $body);
        };
        $foreign('another person of the workspace', $as($mate));
        $foreign('another workspace', $as($stranger));
        // The owner last: the address works, and what the others asked for changed nothing for them.
        $answer = $as($owner);
        $check('the owner', $answer, $case['answer']);
        if (($case['list'] ?? false) && ! str_contains((string) $answer->getContent(), (string) ($thing['secret'] ?? ''))) {
            $faults[] = "{$name}: the owner does not get their own";
        }
    }

    return $faults;
}

/**
 * Headers as the server's variables.
 *
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function madadServer(array $headers): array
{
    $server = [];
    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
    }

    return $server;
}
