<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallsThatMustStop;
use App\Services\Madad\CallTicket;
use App\Services\Madad\Engines;
use App\Services\Workspaces\Workspaces;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The relay names its running calls and hears which must stop (docs/MADAD_API.md), and never why: each reason alone, in the middle of a
| call, while everybody else's call goes on; many calls in a few questions; and the plans read at once (Entitlements::
| prime) answer as they do one by one.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
});

/**
 * A person of a team, in a call with a ticket that gives everything. [$of]: more about the device.
 *
 * @param  array<string, mixed>  $of
 * @return array{Device, CaptureSession}
 */
function callInATeam(array $of = []): array
{
    $team = Workspace::query()->findOrFail(Fx::user()->current_workspace_id);
    $person = Fx::user();
    app(Workspaces::class)->addMember($team, $person);
    app(Workspaces::class)->switchTo($person, $team);
    $device = Fx::device($person->refresh(), ['workspace_id' => $team->id, ...$of]);
    Fx::token($device);
    callChecksFor($device);
    $call = Fx::session($person, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $team->id, 'title' => 'SECRET-TITLE', 'created_at' => now()]);
    app(CallTicket::class)->for($device, $call->id);

    return [$device->fresh(), $call];
}

/** @param  array<mixed>  $body */
function mustStop(array $body): TestResponse
{
    return callQuestion('POST', '/api/internal/madad/calls/must-stop', (string) json_encode($body));
}

it('stops nothing while everything is as it was', function (): void {
    [, $call] = callInATeam();
    [, $other] = callInATeam();

    mustStop(['calls' => [$call->id, $other->id]])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['stop' => [], 'without' => []]);
    mustStop(['calls' => []])->assertOk()->assertExactJson(['stop' => [], 'without' => []]);
});

it('stops a call for each reason alone, and nobody else\'s', function (Closure $because): void {
    [$device, $call] = callInATeam();
    [, $other] = callInATeam();
    $because($device, $call);

    $answer = mustStop(['calls' => [$other->id, $call->id]])->assertOk()->assertExactJson(['stop' => [$call->id], 'without' => []]);
    foreach (['SECRET-TITLE', $device->user->name, $device->user->email] as $private) {
        expect($answer->getContent())->not->toContain($private);
    }
})->with([
    'the person was removed' => [fn (Device $d) => app(Workspaces::class)->removeMember($d->workspace, $d->user)],
    'the person may only view now' => [fn (Device $d) => DB::table('workspace_user')->where(['workspace_id' => $d->workspace_id, 'user_id' => $d->user_id])->update(['role' => WorkspaceRole::Viewer->value])],
    'the account is blocked' => [fn (Device $d) => $d->user->forceFill(['suspended_at' => now()])->save()],
    'the device is signed out' => [fn (Device $d) => $d->signOut('self')],
    'the device is removed' => [fn (Device $d) => $d->delete()],
    'its sign-in ran out' => [fn (Device $d) => $d->tokens()->update(['expires_at' => now()->subSecond()])],
    'the device was moved to another workspace' => [fn (Device $d) => $d->forceFill(['workspace_id' => Fx::user()->current_workspace_id])->save()],
    'the recording is over' => [fn (Device $d, CaptureSession $c) => $c->forceFill(['status' => SessionStatus::Uploading])->save()],
    'the recording is in the trash' => [fn (Device $d, CaptureSession $c) => $c->delete()],
    'the recording was left open for four hours' => [fn (Device $d, CaptureSession $c) => $c->forceFill(['created_at' => now()->subHours(4)])->save()],
    'the recording is gone' => [fn (Device $d, CaptureSession $c) => DB::table('capture_sessions')->where('id', $c->id)->delete()],
    'the account is gone' => [fn (Device $d, CaptureSession $c) => DB::table('madad_calls')->where('capture_session_id', $c->id)->delete()],
    'every flag is off' => [fn (Device $d) => callChecksFor($d, [])],
    'the plan does not give it any more' => [fn (Device $d) => callChecksFor($d, CALL_FLAGS, 'free')],
    'the plan ended' => [function (Device $d): void {
        Plan::query()->where('is_default', true)->update(['is_default' => false]);
        Plan::query()->where('key', 'free')->update(['is_default' => true]);
        Workspace::query()->whereKey($d->workspace_id)->update(['plan_expires_at' => now()->subSecond()]);
    }],
    'the feature was taken from the person' => [fn (Device $d) => $d->user->forceFill(['entitlement_overrides' => ['features' => ['call_translate' => false]]])->save()],
]);

it('names what a call goes on without, and only what its ticket gave', function (): void {
    [$device, $call] = callInATeam();
    callChecksFor($device, ['md_ear2', 'md_agreed']);
    $gone = fn (string ...$rights): array => ['stop' => [], 'without' => array_map(fn (string $right): array => ['call' => $call->id, 'right' => $right], $rights)];
    mustStop(['calls' => [$call->id]])->assertExactJson($gone('again', 'checks', 'sentences', 'web'));

    // The next ticket does not give them, so there is nothing to take away; a flag that comes on later gives nothing by itself.
    callTicketsSetUp();
    app(CallTicket::class)->for($device, $call->id);
    mustStop(['calls' => [$call->id]])->assertExactJson($gone());
    callChecksFor($device);
    mustStop(['calls' => [$call->id]])->assertExactJson($gone());
    // What is left of the ticket is off now.
    callChecksFor($device, ['gt_doubt', 'md_check']);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [$call->id], 'without' => []]);
});

it('takes the hearing of all our user\'s lines back in the middle of a call, and the call goes on', function (): void {
    madadFlag('md_ear2_me', true);
    [$device, $call] = callInATeam();
    app(CallTicket::class)->for($device, $call->id);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);

    madadFlag('md_ear2_me', false);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => [['call' => $call->id, 'right' => 'ear2_me']]]);
    app(CallTicket::class)->for($device, $call->id);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);
});

it('takes the model for every line back in the middle of a call, and the call goes on with its captions', function (): void {
    madadFlag(['gt_captions', 'md_every_line'], true);
    config(['madad.MX-59.translates' => 'claude-sonnet-5-6']);
    app(Engines::class)->set('claude-sonnet-5-6', true, 4000, 1);
    [$device, $call] = callInATeam(['platform' => DevicePlatform::MacOs]);
    expect(MadadCall::acrossPeople()->findOrFail($call->id)->rights)->toContain('translate', 'every_line');
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);

    madadFlag('md_every_line', false);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => [['call' => $call->id, 'right' => 'every_line']]]);
    app(CallTicket::class)->for($device, $call->id);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);
});

it('takes the right to translate away with the translated captions, and stops a call that had nothing else', function (): void {
    madadFlag('gt_captions', true);
    [$device, $call] = callInATeam();
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);
    madadFlag('gt_captions', false);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => [['call' => $call->id, 'right' => 'translate']]]);

    madadFlag('gt_captions', true);
    callChecksFor($device, []);
    app(CallTicket::class)->for($device, $call->id);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [], 'without' => []]);
    madadFlag('gt_captions', false);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [$call->id], 'without' => []]);
});

it('takes the file away from a call whose project was deleted, and the call goes on', function (): void {
    [$device, $call] = callInATeam();
    $file = Client::factory()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'name' => 'SECRET-NAME']);
    $says = fn (string ...$rights): array => ['stop' => [], 'without' => array_map(fn (string $right): array => ['call' => $call->id, 'right' => $right], $rights)];
    app(CallTicket::class)->for($device, $call->id, ['file_id' => $file->id]);
    mustStop(['calls' => [$call->id]])->assertExactJson($says());

    $file->delete();
    mustStop(['calls' => [$call->id]])->assertExactJson($says('file'));
    // Beside a right that is gone; a call that must stop is only named once.
    callChecksFor($device, ['md_ear2']);
    mustStop(['calls' => [$call->id]])->assertExactJson($says('again', 'checks', 'sentences', 'web', 'agreed', 'file'));
    callChecksFor($device, []);
    mustStop(['calls' => [$call->id]])->assertExactJson(['stop' => [$call->id], 'without' => []]);
});

it('stops a call it does not know, once', function (): void {
    [, $call] = callInATeam();
    // A recording that never got a ticket is not known either.
    $plain = Fx::session(Fx::user());

    mustStop(['calls' => [Fx::MISSING_ID, $call->id, $plain->id, Fx::MISSING_ID]])->assertOk()
        ->assertExactJson(['stop' => [Fx::MISSING_ID, $plain->id], 'without' => []]);
});

it('refuses anything but a list of at most 1,000 ids', function (mixed $calls): void {
    mustStop(['calls' => $calls])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
})->with([
    'nothing' => [null], 'a word' => ['01JZ'], 'names' => [['a' => '01JZ']], 'numbers' => [[1, 2]], 'lists' => [[['01JZ']]], 'an empty id' => [['']],
    'an id with a line' => [["01JZ\n01JZ"]], 'an id with a sign' => [["01JZ' or 1"]], '1,001 ids' => [fn (): array => array_fill(0, 1001, Fx::MISSING_ID)],
]);

it('is only for the relay', function (): void {
    [$device] = callInATeam();
    $uri = '/api/internal/madad/calls/must-stop';
    $this->api()->postJson($uri, ['calls' => []])->assertUnauthorized();
    $this->api(Fx::token($device))->postJson($uri, ['calls' => []])->assertUnauthorized();
    callQuestion('POST', $uri, '{"calls":[]}', str_repeat('x', 40))->assertUnauthorized();
});

/** [$count] running calls of as many people, each in a workspace of their own, written straight to the tables. */
function manyCalls(int $count): array
{
    [$device, $call] = callInATeam();
    $copy = function (string $table, array $row, Closure $change) use ($count): void {
        foreach (array_chunk(range(1, $count), 200) as $part) {
            DB::table($table)->insert(array_map(fn (int $n): array => [...$row, ...$change($n)], $part));
        }
    };
    $row = fn (string $table, string $key, mixed $id): array => (array) DB::table($table)->where($key, $id)->first();
    $base = 1_000_000;
    $id = fn (int $n): string => 'CALL'.str_pad((string) $n, 22, '0', STR_PAD_LEFT);
    $plans = Plan::query()->whereIn('key', ['pro', 'business'])->pluck('id')->all();
    $copy('users', $row('users', 'id', $device->user_id), fn (int $n): array => ['id' => $base + $n, 'email' => "many{$n}@example.test", 'current_workspace_id' => null, 'google_id' => null,
        'entitlement_overrides' => $n % 10 === 0 ? json_encode(['features' => ['call_translate' => $n % 20 !== 0]]) : null]);
    $copy('workspaces', $row('workspaces', 'id', $device->workspace_id), fn (int $n): array => ['id' => $base + $n, 'plan_id' => $plans[$n % 2],
        ...(array_key_exists('slug', $row('workspaces', 'id', $device->workspace_id)) ? ['slug' => "many-{$n}"] : [])]);
    $member = $row('workspace_user', 'user_id', $device->user_id);
    $copy('workspace_user', array_diff_key($member, ['id' => 1]), fn (int $n): array => ['user_id' => $base + $n, 'workspace_id' => $base + $n]);
    $copy('devices', $row('devices', 'id', $device->id), fn (int $n): array => ['id' => is_int($device->id) ? $base + $n : 'DEVI'.str_pad((string) $n, 22, '0', STR_PAD_LEFT), 'user_id' => $base + $n, 'workspace_id' => $base + $n, 'install_id' => null]);
    $token = (array) DB::table('personal_access_tokens')->where('tokenable_id', $device->id)->first();
    $copy('personal_access_tokens', array_diff_key($token, ['id' => 1]), fn (int $n): array => ['token' => hash('sha256', "many{$n}"),
        'tokenable_id' => is_int($device->id) ? $base + $n : 'DEVI'.str_pad((string) $n, 22, '0', STR_PAD_LEFT)]);
    $copy('capture_sessions', $row('capture_sessions', 'id', $call->id), fn (int $n): array => ['id' => $id($n), 'user_id' => $base + $n, 'workspace_id' => $base + $n, 'client_ref' => (string) Str::uuid(),
        'device_id' => is_int($device->id) ? $base + $n : 'DEVI'.str_pad((string) $n, 22, '0', STR_PAD_LEFT)]);
    $copy('madad_calls', $row('madad_calls', 'capture_session_id', $call->id), fn (int $n): array => ['capture_session_id' => $id($n), 'user_id' => $base + $n, 'workspace_id' => $base + $n]);
    foreach (CALL_FLAGS as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], []);
    }
    app(InterfaceFlags::class)->forget();

    return array_map($id, range(1, $count));
}

it('answers for 1,000 calls of 1,000 people with at most 10 questions, without the work growing faster than the calls, and writes nothing', function (): void {
    $calls = manyCalls(1000);
    // One in twenty has the feature taken away by hand, one is signed out, one is removed.
    DB::table('personal_access_tokens')->where('token', hash('sha256', 'many1'))->delete();
    DB::table('workspace_user')->where('user_id', 1_000_002)->delete();
    app(CallsThatMustStop::class)->among(array_slice($calls, 0, 1)); // the classes are loaded
    app(Entitlements::class)->forget();
    $asked = [];
    $said = 0;
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = $query->sql;
    });
    Event::listen(MessageLogged::class, function () use (&$said): void {
        $said++;
    });

    // Working time, not the clock: what counts is the work, not what else this computer does. A list that is searched from
    // its start for every person once made this take minutes.
    $work = function (): float {
        $r = getrusage();

        return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000 + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
    };
    $times = [];
    foreach (range(1, 3) as $try) {
        app()->forgetInstance(Entitlements::class);
        app(InterfaceFlags::class)->forget();
        $asked = [];
        $start = $work();
        $answer = app(CallsThatMustStop::class)->among($calls);
        $times[] = $work() - $start;
    }

    expect(count($asked))->toBeLessThanOrEqual(10, implode("\n", $asked))
        ->and(array_filter($asked, fn (string $sql): bool => ! str_starts_with(strtolower(ltrim($sql, '( ')), 'select')))->toBe([])
        ->and(min($times))->toBeLessThan(1000.0)->and($said)->toBe(0)
        // The one signed out, the one removed, and every twentieth without the feature.
        ->and($answer)->toBe(['stop' => array_values(array_filter($calls, fn (string $call): bool => in_array((int) substr($call, 4), [1, 2], true) || (int) substr($call, 4) % 20 === 0)), 'without' => []]);
});

describe('the plans read at once', function (): void {
    /** Everything Entitlements says of a person in a workspace. */
    $says = fn (Entitlements $e, int $workspace, int $user): array => [
        'plan' => $e->plan($workspace)->key, 'paid' => $e->paidPlan($workspace)->key, 'trial' => $e->trialEndsAt($workspace)?->toAtomString(), 'overrides' => $e->overrides($user),
        'features' => array_map(fn (string $feature): bool => $e->allows($workspace, $user, $feature), array_combine(array_keys(Features::ALL), array_keys(Features::ALL))),
    ];

    it('answers as one by one: every plan, a trial, an end, a change that waits, an override, a removed member, nobody', function () use ($says): void {
        $people = [];
        $add = function (string $name, array $workspace = [], array $user = []) use (&$people): array {
            $person = Fx::user();
            $person->forceFill($user)->save();
            Workspace::query()->whereKey($person->current_workspace_id)->update($workspace);

            return $people[$name] = [(int) $person->current_workspace_id, $person->id];
        };
        $id = fn (string $key): int => (int) Plan::query()->where('key', $key)->value('id');
        foreach (Plan::query()->get() as $plan) {
            $add("plan {$plan->key}", ['plan_id' => $plan->id, 'plan_expires_at' => now()->addMonth()]);
            $add("plan {$plan->key}, ended", ['plan_id' => $plan->id, 'plan_expires_at' => now()->subMinute()]);
            $add("plan {$plan->key}, on trial", ['plan_id' => $plan->id, 'plan_expires_at' => null, 'trial_ends_at' => now()->addDays(3), 'trial_ended_at' => null]);
        }
        $add('a trial that is over', ['plan_id' => $id('free'), 'plan_expires_at' => null, 'trial_ends_at' => now()->subDay()]);
        foreach (['started' => now()->subMinute(), 'later' => now()->addDay()] as $when => $at) {
            [$workspace, $user] = $add("a change that waits, {$when}", ['plan_id' => $id('business'), 'plan_expires_at' => now()->subMinute()]);
            UpgradeRequest::query()->forceCreate(['user_id' => $user, 'workspace_id' => $workspace, 'kind' => UpgradeRequest::KIND_PLAN, 'plan' => 'pro', 'approved_plan' => 'pro',
                'status' => UpgradeRequest::APPROVED, 'starts_at' => $at]);
        }
        $add('given by hand', ['plan_id' => $id('free')], ['entitlement_overrides' => ['features' => ['call_translate' => true, 'views' => false, 'no_such' => true, 'ai_notes' => 'yes'],
            'limits' => ['devices' => '7', 'monthly_minutes' => null, 'ai_usd_month' => '2.5', 'no_such' => 4, 'seats' => 'many']]]);
        $add('taken by hand', ['plan_id' => $id('pro')], ['entitlement_overrides' => ['features' => ['call_translate' => false]]]);
        [$team] = $add('a team', ['plan_id' => $id('business')]);
        $people['a member who was removed'] = [$team, Fx::user()->id];
        $people['no workspace and no person'] = [999_999, 999_999];

        $primed = app()->build(Entitlements::class)->forRequest();
        $primed->prime(array_column($people, 0), array_column($people, 1));
        foreach ($people as $name => [$workspace, $user]) {
            expect($says($primed, $workspace, $user))->toBe($says(app()->build(Entitlements::class)->forRequest(), $workspace, $user), $name);
        }
        expect($says($primed, ...$people['given by hand'])['features']['call_translate'])->toBeTrue()
            ->and($says($primed, ...$people['taken by hand'])['features']['call_translate'])->toBeFalse()
            ->and($says($primed, ...$people['plan free, on trial'])['plan'])->toBe('pro');
    });

    it('fills only what was not read yet, and forgets like the rest', function (): void {
        $person = Fx::user();
        $workspace = (int) $person->current_workspace_id;
        $plan = fn (string $key) => Workspace::query()->whereKey($workspace)->update(['plan_id' => Plan::query()->where('key', $key)->value('id'), 'plan_expires_at' => null]);
        $plan('pro');
        $e = app()->build(Entitlements::class)->forRequest();
        expect($e->plan($workspace)->key)->toBe('pro')->and($e->overrides($person->id)['features'])->toBe([]);

        $plan('free');
        $person->forceFill(['entitlement_overrides' => ['features' => ['views' => true]]])->save();
        $e->prime([$workspace], [$person->id]);
        expect($e->plan($workspace)->key)->toBe('pro')->and($e->overrides($person->id)['features'])->toBe([]);

        $e->forget();
        $e->prime([$workspace], [$person->id]);
        expect($e->plan($workspace)->key)->toBe('free')->and($e->overrides($person->id)['features'])->toBe(['views' => true]);
    });
});
