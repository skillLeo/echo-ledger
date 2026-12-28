<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\MadadPublicPage;
use App\Models\Device;
use App\Models\Workspace;
use App\Providers\MadadServiceProvider;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageSwitch;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\TestCase;

/*
| What MadadRoutesTest checks of the addresses behind Madad's doors (App\Providers\MadadServiceProvider). Each answer is a
| list of what is wrong, in plain words: madadRouteFaults() reads the routes and the case files, madadAnswerFaults() calls
| each address as everybody who may not have it, then as its owner. docs/MADAD_API.md shows a case file.
*/

/** The rights of today's apps that only read (Device::ABILITIES): no address that changes something may open with one. */
const MADAD_READING_RIGHTS = ['config:read', 'library:read'];

/**
 * Opens the doors on [$folder] in this test only.
 *
 * @return list<RouteDefinition> what came through them
 */
function madadOpen(string $folder): array
{
    config(['madad.open' => true]);
    $before = array_map(spl_object_id(...), Route::getRoutes()->getRoutes());
    MadadServiceProvider::load($folder);
    Route::getRoutes()->refreshNameLookups();

    return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => ! in_array(spl_object_id($route), $before, true)));
}

/**
 * Every card's cases in [$folder], by route name.
 *
 * @return array<string, array<string, mixed>>
 */
function madadCases(string $folder): array
{
    return array_merge([], ...madadCaseFiles($folder));
}

/** @return list<array<string, array<string, mixed>>> */
function madadCaseFiles(string $folder): array
{
    return array_map(static fn (string $file): array => require $file, glob($folder.'/*.php') ?: []);
}

/** The kind of door an address came through (api, door, window, web, relay, public), by its name. */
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
 * The locks [$route] really stands behind, as the router runs them: groups opened, and those left out left out.
 *
 * @return list<string>
 */
function madadLocks(RouteDefinition $route): array
{
    return array_values(array_filter(Route::gatherRouteMiddleware($route), is_string(...)));
}

/**
 * The locks of one kind of door, as the router runs them.
 *
 * @return list<string>
 */
function madadDoorLocks(string $kind): array
{
    $door = MadadServiceProvider::DOORS[$kind];

    return array_values(array_filter(Route::resolveMiddleware($door['middleware'], $door['excluded_middleware'] ?? []), is_string(...)));
}

/**
 * What is wrong with the routes, their files and their cases, before anything is called.
 *
 * @param  list<RouteDefinition>  $routes
 * @param  list<string>  $public  the `<card>.public.php` files that may be there
 * @return list<string>
 */
function madadRouteFaults(array $routes, string $routeFiles, string $caseFiles, array $public): array
{
    $faults = [];
    foreach (glob($routeFiles.'/*.public.php') ?: [] as $file) {
        if (! in_array(basename($file), $public, true)) {
            $faults[] = basename($file).': is not on the list of public files (MADAD_PUBLIC_FILES)';
        }
    }
    $names = array_map(static fn (RouteDefinition $route): string => (string) $route->getName(), $routes);
    foreach (array_keys(array_filter(array_count_values($names), static fn (int $times): bool => $times > 1)) as $name) {
        $faults[] = "{$name}: two addresses have this name";
    }
    $cased = array_merge([], ...array_map(array_keys(...), madadCaseFiles($caseFiles)));
    foreach (array_keys(array_filter(array_count_values($cased), static fn (int $times): bool => $times > 1)) as $name) {
        $faults[] = "{$name}: two case files have this name";
    }
    foreach (array_diff($cased, $names) as $name) {
        $faults[] = "{$name}: has a case and no address";
    }
    $cases = madadCases($caseFiles);
    foreach ($routes as $route) {
        $kind = madadKind((string) $route->getName());
        $faults = [...$faults, ...($kind === null ? [$route->uri().': has no name'] : madadOneRouteFaults($route, $kind, $cases[$route->getName()] ?? null))];
    }

    return array_values(array_unique($faults));
}

/**
 * @param  array<string, mixed>|null  $case
 * @return list<string>
 */
function madadOneRouteFaults(RouteDefinition $route, string $kind, ?array $case): array
{
    $name = $route->getName();
    $locks = madadLocks($route);
    $faults = [];
    foreach (madadDoorLocks($kind) as $lock) {
        // The public door's outer lock carries the card's name.
        if (! in_array($lock, $locks, true) && ! (str_ends_with($lock, ':{card}') && preg_grep('/^'.preg_quote(substr($lock, 0, -6), '/').'[A-Z]{2}-\d{2}[a-z]?$/', $locks) !== [])) {
            $faults[] = "stands without the lock {$lock}";
        }
    }
    if (count(array_diff($route->methods(), ['HEAD'])) !== 1) {
        $faults[] = 'answers more than one method; give each its own address';
    }
    if ($kind === 'public' && $route->parameterNames() !== ['token']) {
        $faults[] = 'a public address has the link\'s {token} in it and nothing else';
    }
    $rights = [];
    foreach ($locks as $lock) {
        if (str_starts_with($lock, CheckAbilities::class.':')) {
            $rights[] = substr($lock, strlen(CheckAbilities::class) + 1);
        }
    }
    if ($kind === 'api' && $rights === []) {
        $faults[] = 'names no right (abilities:…)';
    }
    if ($kind === 'api' && ! in_array('GET', $route->methods(), true) && array_intersect($rights, MADAD_READING_RIGHTS) !== []) {
        $faults[] = 'is no GET, so it needs a right to write (abilities:sessions:write), not one that only reads';
    }
    if ($case === null) {
        $faults[] = 'has no case in tests/Feature/Madad/routes';
    } else {
        if ($kind === 'api' && $rights !== [] && $rights !== [$case['right'] ?? null]) {
            $faults[] = 'needs '.implode(' and ', $rights).', its case says '.($case['right'] ?? 'nothing');
        }
        if (! in_array($case['method'] ?? null, $route->methods(), true)) {
            $faults[] = 'its case has another method';
        }
        if (! in_array($case['answer'] ?? null, [200, 201, 202, 204], true)) {
            $faults[] = 'its case\'s answer is no success, so it proves nothing';
        }
        $flags = (array) ($case['flag'] ?? []);
        if ($case['anybodys'] ?? false) {
            if ($kind !== 'door' || $route->methods() !== ['GET', 'HEAD'] || $route->parameterNames() !== []) {
                $faults[] = 'only the door itself, before anybody comes in, may be anybody\'s';
            }
        } elseif ($case['nobodys'] ?? false) {
            if ($kind !== 'relay' || $route->parameterNames() !== []) {
                $faults[] = 'only an address of the relay that names nothing may be nobody\'s';
            }
        } elseif ($flags === [] || array_diff($flags, preg_grep('/^(gt|md)_/', InterfaceFlags::all()) ?: [], [PageSwitch::FLAG]) !== []) {
            $faults[] = 'its case names no flag of Madad\'s';
        }
        if (! in_array($case['off'] ?? 404, [404, 403], true)) {
            $faults[] = 'its case\'s answer while its flag is off is neither 404 nor 403 turned_off';
        }
        if (($case['list'] ?? false) && $route->parameterNames() !== []) {
            $faults[] = 'names a thing in its address, so others get 404 and its case is no list';
        }
        if (isset($case['refused_in']) && ($kind !== 'relay' || $route->parameterNames() !== [])) {
            $faults[] = 'only an address of the relay that is sent a list of things may name them in its answer in place of a 404';
        }
    }

    return array_map(static fn (string $fault): string => "{$name}: {$fault}", $faults);
}

/**
 * The owner, on a device in their workspace and on one in another workspace of theirs; a member of the owner's workspace;
 * and somebody in a workspace of their own.
 *
 * @return array{owner: Device, elsewhere: Device, mate: Device, stranger: Device}
 */
function madadPeople(): array
{
    $workspaces = app(Workspaces::class);
    $owner = Fx::user();
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $mate = Fx::user();
    $workspaces->addMember($team, $mate);
    $workspaces->switchTo($mate, $team);

    return ['owner' => Fx::device($owner), 'elsewhere' => Fx::device($owner, ['workspace_id' => $workspaces->createFor($owner, 'Second')->id]),
        'mate' => Fx::device($mate->refresh()), 'stranger' => Fx::device()];
}

/**
 * Turns [$flag], or each of several, on for everyone, or off.
 *
 * @param  string|list<string>  $flag
 */
function madadFlag(string|array $flag, bool $on): void
{
    foreach ((array) $flag as $one) {
        // The switch of the pages after a call, until the list of switches names it.
        if ($one === PageSwitch::FLAG && ! in_array($one, InterfaceFlags::all(), true)) {
            pageSwitch($on);

            continue;
        }
        app(InterfaceFlags::class)->set($one, $on, 0, [], [], $on ? 'everyone' : 'off');
    }
}

/**
 * What [$who] gets while the case's flags are all off, and what is wrong with it: 404, or 403 with the code `turned_off`
 * when the case says so (an app that has to know why).
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function madadOffFaults(string $who, array $case, Closure $call): array
{
    madadFlag($case['flag'], false);
    $answer = $call();
    madadFlag($case['flag'], true);
    $who .= ' while '.implode(', ', (array) $case['flag']).' is off';
    $off = $case['off'] ?? 404;

    return match (true) {
        $answer->getStatusCode() !== $off => ["{$who} gets {$answer->getStatusCode()}, not {$off}"],
        $off === 403 && $answer->json('code') !== 'turned_off' => ["{$who} gets 403 without the code turned_off"],
        default => [],
    };
}

/**
 * How many things [$data] names by id: `id`, `call_id`, `line_ids`, or a value that is one of our ids.
 *
 * @param  array<int|string, mixed>  $data
 */
function madadIds(array $data): int
{
    $ids = 0;
    foreach ($data as $key => $value) {
        $named = preg_match('/(^|_)ids?$/i', (string) $key) === 1;
        $ids += match (true) {
            is_array($value) => $named ? count($value) : madadIds($value),
            default => $named || (is_string($value) && preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/i', $value) === 1) ? 1 : 0,
        };
    }

    return $ids;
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
        madadFlag($case['flag'] ?? [], true);
        // Whoever was signed in for the case before is not here any more: this one makes its own people and their things.
        $api();
        $people = madadPeople();
        $found = match (madadKind($name)) {
            'relay' => madadRelayFaults($test, $api, $case, $people),
            'public' => madadLinkFaults($test, $api, $name, $case, $people['owner']),
            'door' => madadDoorFaults($test, $api, $case, $people['owner']),
            default => madadPersonFaults($test, $api, madadKind($name) === 'api', $name, $case, $people),
        };
        madadFlag($case['flag'] ?? [], false);
        $faults = [...$faults, ...array_map(static fn (string $fault): string => "{$name}: {$fault}", $found)];
    }

    return $faults;
}

/**
 * The way into a window of the app: whoever has nothing gets nothing, what opens it opens it once, and never while the flag is off.
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function madadDoorFaults(TestCase $test, Closure $api, array $case, Device $owner): array
{
    $faults = [];
    $as = static function (array $body) use ($test, $api, $case, &$thing): TestResponse {
        $api();
        app('session')->flush();

        return $test->json($case['method'], $thing['uri'], $body);
    };
    $check = static function (string $who, TestResponse $answer, int $expected) use (&$faults): void {
        if ($answer->getStatusCode() !== $expected) {
            $faults[] = "{$who} gets {$answer->getStatusCode()}, not {$expected}";
        }
    };
    $thing = $case['make']($owner);
    if ($case['anybodys'] ?? false) {
        $answer = $as([]);
        $check('anybody', $answer, $case['answer']);

        return str_contains((string) $answer->getContent(), (string) $owner->user_id.'"') || ($thing['body'] ?? []) !== [] ? [...$faults, 'says something about somebody'] : $faults;
    }
    $check('nobody', $as([]), 404);
    foreach (array_keys($thing['body']) as $one) {
        $check("whoever has it without its {$one}", $as(array_diff_key($thing['body'], [$one => 0])), 404);
        $thing = $case['make']($owner);
    }
    $faults = [...$faults, ...madadOffFaults('the owner', $case, static fn (): TestResponse => $as($thing['body']))];
    $thing = $case['make']($owner);
    $check('the owner', $as($thing['body']), $case['answer']);
    $check('the owner a second time', $as($thing['body']), 404);

    return $faults;
}

/**
 * An app's address or a page's: nobody 401, every other right 403, everybody else 404, the owner's own answer.
 *
 * @param  array<string, mixed>  $case
 * @param  array<string, Device>  $people
 * @return list<string>
 */
function madadPersonFaults(TestCase $test, Closure $api, bool $isApp, string $name, array $case, array $people): array
{
    ['owner' => $owner, 'elsewhere' => $elsewhere, 'mate' => $mate, 'stranger' => $stranger] = $people;
    $home = $owner->workspace_id;
    $isWindow = madadKind($name) === 'window';
    $isWindow ? app('session')->flush() : null;
    // Whoever the case before this one signed in is gone: a door of the facts opens for the person of this case.
    Auth::forgetGuards();
    $thing = $case['make']($owner);
    $faults = [];
    $as = static function (Device $who, ?array $other = null) use ($test, $api, $isApp, $isWindow, $case, $thing): TestResponse {
        $api($isApp ? Fx::token($who) : null);
        if ($isWindow) {
            // As if the door had let them in for this very call: what is behind it asks once more whose it is.
            Fx::token($who);
            $test->withSession([InWindow::PASS => ['user' => $who->user_id, 'workspace' => $who->workspace_id, 'call' => $thing['call'], 'token' => $who->tokens()->max('id'), 'until' => now()->addHour()->getTimestamp()]]);
        } elseif (! $isApp) {
            $user = $who->user()->firstOrFail();
            $user->forceFill(['current_workspace_id' => $who->workspace_id])->save();
            $test->actingAs($user->refresh(), 'web');
        }

        return $test->json($case['method'], ($other ?? $thing)['uri'], ($other ?? $thing)['body'] ?? []);
    };
    $check = static function (string $who, TestResponse $answer, int $expected) use (&$faults): void {
        if ($answer->getStatusCode() !== $expected) {
            $faults[] = "{$who} gets {$answer->getStatusCode()}, not {$expected}";
        }
    };

    parse_str((string) parse_url($thing['uri'], PHP_URL_QUERY), $query);
    $sent = madadIds($query) + madadIds($thing['body'] ?? []);
    $list = (bool) ($case['list'] ?? false);
    if ($list && $sent > 0) {
        $faults[] = 'names a thing in what it is sent, so others get 404 and its case is no list';
    }
    if ($list && ($thing['secret'] ?? '') === '') {
        $faults[] = 'a list\'s case names no secret of its owner\'s';
    }
    $mixes = isset($case['mixes']) ? $case['mixes']($owner, $stranger) : [];
    if ($mixes === [] && $sent + count(Route::getRoutes()->getByName($name)?->parameterNames() ?? []) > 1) {
        $faults[] = 'names more than one thing, so its case needs mixes: one of the owner\'s, one of another\'s';
    }

    $check('nobody', $api()->json($case['method'], $thing['uri'], $thing['body'] ?? []), 401);
    if ($isApp) {
        $others = array_values(array_diff(Device::ABILITIES, [$case['right']]));
        $check('the owner with every other right', $api(Fx::token($owner, $others))->json($case['method'], $thing['uri'], $thing['body'] ?? []), 403);
    }
    foreach (['another person of the workspace' => $mate, 'another workspace' => $stranger, 'the owner in their other workspace' => $elsewhere] as $who => $device) {
        $answer = $as($device);
        $check($who, $answer, $list ? $case['answer'] : 404);
        // An address with no thing in it answers everyone, each with their own.
        if ($list && ($thing['secret'] ?? '') !== '' && str_contains((string) $answer->getContent(), $thing['secret'])) {
            $faults[] = "{$who} reads what is the owner's";
        }
    }
    $owner->setAttribute('workspace_id', $home);
    if ($isApp && $case['method'] !== 'GET') {
        // Somebody made it, and may only look at things in this workspace since.
        $membership = DB::table('workspace_user')->where(['workspace_id' => $home, 'user_id' => $owner->user_id]);
        $before = $membership->clone()->value('role');
        foreach ([[WorkspaceRole::Viewer->value, 403], [$before, null]] as [$role, $expected]) {
            $membership->clone()->update(['role' => $role]);
            app()->forgetInstance(Workspaces::class); // It remembers a role for one request.
            if ($expected !== null) {
                $check('the owner as a viewer', $as($owner), $expected);
            }
        }
    }
    foreach ($mixes as $n => $mix) {
        $check('the owner with things that do not belong together ('.($n + 1).')', $as($owner, $mix), 404);
    }
    $faults = [...$faults, ...madadOffFaults('the owner', $case, static fn (): TestResponse => $as($owner))];
    // The owner last: the address works, and what the others asked for changed nothing for them.
    $answer = $as($owner);
    $check('the owner', $answer, $case['answer']);
    if ($list && ! str_contains((string) $answer->getContent(), (string) ($thing['secret'] ?? ''))) {
        $faults[] = 'the owner does not get their own';
    }

    return $faults;
}

/**
 * The relay's address: only its signature opens it, and only for things that belong together.
 *
 * @param  array<string, mixed>  $case
 * @param  array<string, Device>  $people
 * @return list<string>
 */
function madadRelayFaults(TestCase $test, Closure $api, array $case, array $people): array
{
    ['owner' => $owner, 'stranger' => $stranger] = $people;
    // Whoever the case before this one signed in is gone: a door of the facts opens for the person of this case.
    Auth::forgetGuards();
    $thing = $case['make']($owner);
    $faults = [];
    $signed = static function (array $call) use ($test, $api, $case): TestResponse {
        $api();
        $body = isset($call['body']) ? (string) json_encode($call['body']) : '';
        $server = [];
        foreach (relayHeaders($case['method'], $call['uri'], $body) as $header => $value) {
            $server[$header === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $header))] = $value;
        }

        return $test->call($case['method'], $call['uri'], [], [], [], $server, $body);
    };
    $check = static function (string $who, TestResponse $answer, int $expected) use (&$faults): void {
        if ($answer->getStatusCode() !== $expected) {
            $faults[] = "{$who} gets {$answer->getStatusCode()}, not {$expected}";
        }
    };

    $check('nobody', $api()->json($case['method'], $thing['uri'], $thing['body'] ?? []), 401);
    $check('a device', $api(Fx::token($owner))->json($case['method'], $thing['uri'], $thing['body'] ?? []), 401);
    // Nobody is signed in there: things that do not belong together are not found, whoever's they are.
    $mixes = isset($case['mixes']) ? $case['mixes']($owner, $stranger) : [];
    $nobodys = (bool) ($case['nobodys'] ?? false);
    if ($nobodys && (isset($thing['body']) || parse_url($thing['uri'], PHP_URL_QUERY) !== null)) {
        $faults[] = 'is sent something, so it is not nobody\'s: its case needs a flag and mixes';
    }
    if ($mixes === [] && ! $nobodys) {
        $faults[] = 'its case has no mixes: ids that do not belong together';
    }
    if (isset($case['refused_in'])) {
        return [...$faults, ...madadManyFaults($case, $thing, $mixes, $signed)];
    }
    foreach ($mixes as $n => $mix) {
        $check('the relay with things that do not belong together ('.($n + 1).')', $signed($mix), 404);
    }
    if (! $nobodys) {
        $faults = [...$faults, ...madadOffFaults('the relay', $case, static fn (): TestResponse => $signed($thing))];
    }
    $check('the relay', $signed($thing), $case['answer']);

    return $faults;
}

/**
 * A relay address that is asked about many things at once and answers for each: what would be a 404 for one thing stands in
 * the list `refused_in` of its answer, and what is fine does not.
 *
 * @param  array<string, mixed>  $case
 * @param  array<string, mixed>  $thing
 * @param  list<array<string, mixed>>  $mixes
 * @param  Closure(array<string, mixed>): TestResponse  $signed
 * @return list<string>
 */
function madadManyFaults(array $case, array $thing, array $mixes, Closure $signed): array
{
    $list = $case['refused_in'];
    $faults = [];
    $check = static function (string $who, array $call, bool $refused) use ($signed, $case, $list, &$faults): void {
        $answer = $signed($call);
        $ids = array_filter(Arr::flatten($call['body'] ?? []), is_string(...));
        $named = array_filter($ids, static fn (string $id): bool => str_contains((string) json_encode($answer->json($list)), json_encode($id)));
        if ($answer->getStatusCode() !== $case['answer']) {
            $faults[] = "{$who} gets {$answer->getStatusCode()}, not {$case['answer']}";
        } elseif ($ids === [] || ! is_array($answer->json($list)) || count($named) !== ($refused ? count($ids) : 0)) {
            $faults[] = $refused ? "{$who} is not told every one of them in {$list}" : "{$who} is told in {$list} what is fine";
        }
    };
    foreach ($mixes as $n => $mix) {
        $check('the relay with things that do not belong together ('.($n + 1).')', $mix, true);
    }
    madadFlag($case['flag'], false);
    $check('the relay while '.implode(', ', (array) $case['flag']).' is off', $thing, true);
    madadFlag($case['flag'], true);
    $check('the relay', $thing, false);

    return $faults;
}

/**
 * A page opened by a link: an unknown link, one that ended, one that was taken back, one of no link's form and any link
 * while the flag is off give the same status, headers and body in about the same time; opening changes nothing; and the
 * link's secret is nowhere in the clear. Every call comes from a network of its own, so none meets the limit.
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function madadLinkFaults(TestCase $test, Closure $api, string $name, array $case, Device $owner): array
{
    $faults = [];
    $asked = $logged = [];
    Event::listen(static function (QueryExecuted $query) use (&$asked): void {
        $asked[] = $query;
    });
    Event::listen(static function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.' '.implode(' ', array_map(static fn (mixed $part): string => $part instanceof Throwable ? (string) $part : (string) json_encode($part), $line->context));
    });
    // Whoever the case before this one signed in is gone, as above.
    Auth::forgetGuards();
    $links = $case['links']($owner);
    $missing = array_diff(['right', 'ended', 'taken back'], array_keys($links));
    if ($missing !== []) {
        return ['its case has no link that is '.implode(', ', $missing)];
    }
    if (count(array_unique($links)) !== count($links) || preg_grep(MadadPublicPage::TOKEN, $links, PREG_GREP_INVERT) !== []) {
        $faults[] = 'a link\'s secret is not 43 characters of its own';
    }
    $address = '/'.(string) Route::getRoutes()->getByName($name)?->uri();
    $open = static function (string $token) use ($test, $api, $case, $address): TestResponse {
        $api();

        // What is sent can name the thing behind the links, which is there only after they were made. It is the same for every link.
        $body = $case['body'] ?? [];

        return $test->call($case['method'], str_replace('{token}', $token, $address), $body instanceof Closure ? $body() : $body, [], [],
            ['REMOTE_ADDR' => sprintf('2001:db8:%x:%x::1', random_int(1, 65535), random_int(1, 65535))]);
    };
    // As a reader sees it: without the clock and this answer's own nonce.
    $seen = static function (TestResponse $answer): array {
        $headers = $answer->headers->all();
        unset($headers['date']);
        preg_match("/'nonce-([^']+)'/", (string) $answer->headers->get('Content-Security-Policy'), $nonce);
        $plain = static fn (string $text): string => isset($nonce[1]) ? str_replace($nonce[1], 'NONCE', $text) : $text;

        return ['status' => $answer->getStatusCode(), 'headers' => $plain((string) json_encode($headers)), 'body' => $plain((string) $answer->getContent())];
    };
    $kept = static function (string $which, TestResponse $answer) use (&$faults): void {
        foreach (MadadPublicPage::HEADERS as $header => $value) {
            $given = array_map(trim(...), explode(',', (string) $answer->headers->get($header)));
            if (array_diff(array_map(trim(...), explode(',', $value)), $given) !== []) {
                $faults[] = "{$which}: its answer is without {$header}: {$value}";
            }
        }
        if ($answer->headers->getCookies() !== []) {
            $faults[] = "{$which}: its answer sets a cookie";
        }
    };

    $unknown = static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $none = $open($unknown());
    $kept('an unknown link', $none);
    if ($none->getStatusCode() !== 404) {
        $faults[] = "an unknown link gets {$none->getStatusCode()}, not 404";
    }
    madadFlag($case['flag'], false);
    $off = $open($links['right']);
    madadFlag($case['flag'], true);
    foreach (['a link of no link\'s form' => $open('1'), 'a link that ended' => $open($links['ended']), 'a link that was taken back' => $open($links['taken back']), 'a link while '.implode(', ', (array) $case['flag']).' is off' => $off] as $which => $answer) {
        $kept($which, $answer);
        foreach (array_diff_assoc($seen($answer), $seen($none)) as $part => $value) {
            $faults[] = "{$which} has another {$part} than an unknown one";
        }
    }

    // About the same time: the quickest of twelve turns each, taken one after the other, so a busy machine slows all alike.
    $quickest = [];
    for ($turn = 0; $turn < 12; $turn++) {
        foreach (['unknown' => $unknown(), 'ended' => $links['ended'], 'taken back' => $links['taken back']] as $which => $token) {
            $start = hrtime(true);
            $open($token);
            $quickest[$which] = min($quickest[$which] ?? INF, (hrtime(true) - $start) / 1e6);
        }
    }
    if (max($quickest) - min($quickest) > 15) {
        $faults[] = 'a link that does not open takes longer when it is '.array_search(max($quickest), $quickest, true).' (more than 15 ms)';
    }

    $before = count($asked);
    $answer = $open($links['right']);
    $kept('a right link', $answer);
    if ($answer->getStatusCode() !== $case['answer']) {
        $faults[] = "a right link gets {$answer->getStatusCode()}, not {$case['answer']}";
    }
    if ($case['method'] === 'GET' && preg_grep('/^\s*(insert|update|delete|replace)\b/i', array_map(static fn (QueryExecuted $query): string => $query->sql, array_slice($asked, $before))) !== []) {
        $faults[] = 'opening a link changes something';
    }
    foreach ($asked as $query) {
        if (array_intersect(array_filter($query->bindings, is_string(...)), $links) !== []) {
            $faults[] = 'the database gets a link\'s secret in the clear; store and look up its SHA-256';
            break;
        }
    }
    foreach ($links as $token) {
        if (str_contains(implode("\n", $logged), $token)) {
            $faults[] = 'a line of the log holds a link\'s secret';
            break;
        }
    }

    return $faults;
}
