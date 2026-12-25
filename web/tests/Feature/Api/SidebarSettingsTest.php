<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Sidebar\SidebarLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The person's own sidebar (contract 2.0.0-cg, docs/API.md "Customizing the sidebar"): GET and PUT
 * /api/settings/sidebar keep its order, hidden items, names under the icons, the items already seen and the phone's
 * bottom-bar tabs for the person, the same on every device, normalized by the server. Behind sidebar_custom, off by
 * default: then the routes are not there and GET /api/config has no sidebar.
 */

uses(InteractsWithDeviceApi::class);

function sidebarOn(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::SIDEBAR_CUSTOM, true, 0, [], []);
    app(InterfaceFlags::class)->forget();
}

/** The default order in this run: with the Call Assistant's names in the flags-on run (ca_names on), without otherwise. @return list<string> */
function sidebarDefaultOrder(): array
{
    return flagsOnRun() ? SidebarLayout::NAMED_IDS : SidebarLayout::IDS;
}

/** A device's token for a new person with the flag on. @return array{0: User, 1: string} */
function sidebarPerson(object $test): array
{
    sidebarOn();
    $user = Fx::user();
    [, $token] = $test->enroll($user);

    return [$user, $token];
}

/** What the person has stored (null: nothing). @return array<string, mixed>|null */
function sidebarStored(User $user): ?array
{
    $raw = DB::table('users')->where('id', $user->id)->value('sidebar');

    return $raw === null ? null : json_decode((string) $raw, true);
}

it('is off by default: no routes, no sidebar in the config, the flag false', function () {
    expect(InterfaceFlags::names())->toContain(InterfaceFlags::SIDEBAR_CUSTOM)
        ->and(InterfaceFlags::defaultAvailability(InterfaceFlags::SIDEBAR_CUSTOM))->toBe('off')
        ->and(InterfaceFlags::hasOptIn(InterfaceFlags::SIDEBAR_CUSTOM))->toBeFalse()
        ->and(InterfaceFlags::LABELS[InterfaceFlags::SIDEBAR_CUSTOM] ?? '')->not->toBe('');

    $user = Fx::user();
    [, $token] = $this->enroll($user);
    $config = $this->asToken($token)->getJson('/api/config')->assertOk();
    expect($config->json('ui_flags.'.InterfaceFlags::SIDEBAR_CUSTOM))->toBeFalse()
        ->and($config->json())->not->toHaveKey('sidebar');
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->asToken($token)->putJson('/api/settings/sidebar', ['names' => false])->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(sidebarStored($user))->toBeNull();
});

it('answers the default to a person who changed nothing, with nothing new', function () {
    [, $token] = sidebarPerson($this);

    $this->asToken($token)->getJson('/api/config')->assertOk()
        ->assertJsonPath('ui_flags.'.InterfaceFlags::SIDEBAR_CUSTOM, true)->assertJsonPath('sidebar', ['version' => 0]);
    $default = ['order' => sidebarDefaultOrder(), 'hidden' => [], 'names' => true, 'phone_tabs' => ['library', 'projects', 'live', 'ask']];
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()->assertExactJson([
        ...$default, 'seen' => SidebarLayout::IDS, 'new' => [], 'is_default' => true, 'version' => 0, 'updated_at' => null, 'default' => $default,
    ]);
});

it('reorders: unknown ids and repeats dropped, missing ones back in their default place, Record first, Settings and the account last', function () {
    [$user, $token] = sidebarPerson($this);

    $answer = $this->asToken($token)->putJson('/api/settings/sidebar', [
        'order' => ['settings', 'ask', 'library', 'zoom_calls', 'ask', 'record', 'activity', 'account', 'projects'],
    ])->assertOk();

    // live, coach and help were left out: each goes right after the nearest item before it in the default order.
    $expected = flagsOnRun()
        ? ['record', 'ask', 'live', 'library', 'activity', 'help', 'projects', 'coach', 'settings', 'account']
        : ['record', 'ask', 'library', 'activity', 'help', 'projects', 'live', 'coach', 'settings', 'account'];
    expect($answer->json('order'))->toBe($expected)
        ->and($answer->json('is_default'))->toBeFalse()
        ->and($answer->json('version'))->toBe(1)
        ->and($answer->json('updated_at'))->not->toBeNull()
        ->and(sidebarStored($user)['order'])->toBe($expected);
    $this->asToken($token)->getJson('/api/config')->assertOk()->assertJsonPath('sidebar.version', 1);
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('order', $expected);
});

it('hides and shows items, never Record, Settings or the account, and keeps the hidden ones in their places', function () {
    [, $token] = sidebarPerson($this);

    $hidden = $this->asToken($token)->putJson('/api/settings/sidebar', ['hidden' => ['help', 'record', 'activity', 'help', 'settings', 'account', 'nope']])->assertOk();
    expect($hidden->json('hidden'))->toBe(['activity', 'help'])
        ->and($hidden->json('order'))->toBe(sidebarDefaultOrder())
        ->and($hidden->json('is_default'))->toBeFalse();

    $shown = $this->asToken($token)->putJson('/api/settings/sidebar', ['hidden' => ['help']])->assertOk();
    expect($shown->json('hidden'))->toBe(['help'])->and($shown->json('version'))->toBe(2);

    $all = $this->asToken($token)->putJson('/api/settings/sidebar', ['hidden' => []])->assertOk();
    expect($all->json('hidden'))->toBe([])->and($all->json('is_default'))->toBeTrue()->and($all->json('version'))->toBe(3);
});

it('keeps names under the icons, and up to four phone tabs the phone has', function () {
    [, $token] = sidebarPerson($this);

    $this->asToken($token)->putJson('/api/settings/sidebar', ['names' => false])->assertOk()
        ->assertJsonPath('names', false)->assertJsonPath('is_default', false)->assertJsonPath('order', sidebarDefaultOrder());

    $this->asToken($token)->putJson('/api/settings/sidebar', ['phone_tabs' => ['ask', 'help', 'ask', 'settings', 'activity', 'zoom', 'library', 'coach', 'projects']])->assertOk()
        ->assertJsonPath('phone_tabs', ['ask', 'activity', 'library', 'coach'])
        // The phone's tabs never change the rail.
        ->assertJsonPath('order', sidebarDefaultOrder())->assertJsonPath('hidden', []);
    $this->asToken($token)->putJson('/api/settings/sidebar', ['phone_tabs' => ['help', 'record']])->assertOk()
        ->assertJsonPath('phone_tabs', ['library', 'projects', 'live', 'ask']);
});

it('resets to the default in one PUT and keeps what was seen', function () {
    [$user, $token] = sidebarPerson($this);
    $this->asToken($token)->putJson('/api/settings/sidebar', ['order' => ['record', 'activity', 'library'], 'hidden' => ['help'], 'names' => false, 'phone_tabs' => ['activity']])->assertOk();

    $reset = $this->asToken($token)->putJson('/api/settings/sidebar', ['reset' => true])->assertOk();

    expect($reset->json('order'))->toBe(sidebarDefaultOrder())
        ->and($reset->json('hidden'))->toBe([])->and($reset->json('names'))->toBeTrue()
        ->and($reset->json('phone_tabs'))->toBe(['library', 'projects', 'live', 'ask'])
        ->and($reset->json('seen'))->toBe(SidebarLayout::IDS)
        ->and($reset->json('is_default'))->toBeTrue()->and($reset->json('version'))->toBe(2)
        // Only what was seen is kept: the order follows the default again.
        ->and(sidebarStored($user))->toBe(['seen' => SidebarLayout::IDS]);
});

it('is the same on two devices of the person: the other one sees the new version, and the last PUT wins', function () {
    [$user, $mac] = sidebarPerson($this);
    [, $windows] = $this->enroll($user);
    $someoneElse = Fx::user();
    [, $theirs] = $this->enroll($someoneElse);

    $mine = ['record', 'activity', 'library', 'projects', 'live', 'coach', 'ask', 'help', 'settings', 'account'];
    $this->asToken($mac)->putJson('/api/settings/sidebar', ['hidden' => ['coach'], 'order' => $mine])->assertOk();

    $this->asToken($windows)->getJson('/api/config')->assertOk()->assertJsonPath('sidebar.version', 1);
    $onWindows = $this->asToken($windows)->getJson('/api/settings/sidebar')->assertOk();
    expect($onWindows->json('hidden'))->toBe(['coach'])->and($onWindows->json('order'))->toBe($mine);

    $this->asToken($windows)->putJson('/api/settings/sidebar', ['hidden' => []])->assertOk()->assertJsonPath('version', 2);
    $this->asToken($mac)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('hidden', [])->assertJsonPath('order.1', 'activity');
    // Someone else's sidebar is their own.
    $this->asToken($theirs)->getJson('/api/config')->assertOk()->assertJsonPath('sidebar.version', 0);
    $this->asToken($theirs)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('is_default', true);
});

it('puts an item added later in its default place with a New dot, once for the person', function () {
    [$user, $token] = sidebarPerson($this);
    // A layout kept before Coach and Help were items: neither is in its order, nor seen.
    $before = ['record', 'activity', 'library', 'projects', 'live', 'ask', 'settings', 'account'];
    DB::table('users')->where('id', $user->id)->update(['sidebar' => json_encode(['order' => $before, 'hidden' => ['ask'],
        'seen' => array_values(array_diff(SidebarLayout::IDS, ['coach', 'help']))]), 'sidebar_version' => 3]);

    $answer = $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk();
    // Each comes right after the nearest item before it in the default order: Coach after Live (after Projects with the
    // Call Assistant's names), Help after Activity.
    expect($answer->json('order'))->toBe(flagsOnRun()
        ? ['record', 'activity', 'help', 'library', 'projects', 'coach', 'live', 'ask', 'settings', 'account']
        : ['record', 'activity', 'help', 'library', 'projects', 'live', 'coach', 'ask', 'settings', 'account'])
        ->and($answer->json('new'))->toBe(['help', 'coach'])
        ->and($answer->json('hidden'))->toBe(['ask']);

    // Seen on one device: never new again, on any device.
    $this->asToken($token)->putJson('/api/settings/sidebar', ['seen' => ['coach']])->assertOk()->assertJsonPath('new', ['help']);
    [, $phone] = $this->enroll($user);
    $this->asToken($phone)->putJson('/api/settings/sidebar', ['seen' => ['help']])->assertOk()->assertJsonPath('new', []);
    $this->asToken($token)->putJson('/api/settings/sidebar', ['seen' => []])->assertOk()->assertJsonPath('new', [])->assertJsonPath('version', 6);
});

it('answers the default for a row it cannot read, logs it by the person only, and replaces it at the next PUT', function (string $broken) {
    [$user, $token] = sidebarPerson($this);
    DB::table('users')->where('id', $user->id)->update(['sidebar' => $broken, 'sidebar_version' => 7]);
    Log::spy();

    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()
        ->assertJsonPath('order', sidebarDefaultOrder())->assertJsonPath('hidden', [])->assertJsonPath('new', [])->assertJsonPath('version', 7);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['user_id' => $user->id])->once();

    $this->asToken($token)->putJson('/api/settings/sidebar', ['hidden' => ['help']])->assertOk()->assertJsonPath('hidden', ['help'])->assertJsonPath('version', 8);
    expect(sidebarStored($user))->toHaveKey('hidden', ['help']);
})->with([
    'not JSON' => ['{"order": ["record", '],
    'a list' => ['["record", "library"]'],
    'order not a list' => ['{"order": "record"}'],
    'an id that is not a string' => ['{"hidden": ["help", 7]}'],
    'names not true or false' => ['{"names": "yes"}'],
]);

it('refuses a body of the wrong shape, and takes unknown ids', function (array $body, string $field, string $code) {
    [$user, $token] = sidebarPerson($this);

    $refused = $this->asToken($token)->putJson('/api/settings/sidebar', $body)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    // A list's item is named with its place ("hidden.1"): read the key as it is, not as a path.
    expect($refused->json('error_codes')[$field][0]['code'] ?? null)->toBe($code);
    expect(sidebarStored($user))->toBeNull();
})->with([
    'order not a list' => [['order' => ['a' => 'library']], 'order', 'invalid'],
    'order a string' => [['order' => 'library'], 'order', 'invalid'],
    'an id not a string' => [['hidden' => ['help', 3]], 'hidden.1', 'invalid'],
    'more than 50 ids' => [['seen' => array_fill(0, 51, 'library')], 'seen', 'too_long'],
    'an id over 40 characters' => [['phone_tabs' => [str_repeat('a', 41)]], 'phone_tabs.0', 'too_long'],
    'names not true or false' => [['names' => 'yes'], 'names', 'invalid'],
    'names as 1' => [['names' => 1], 'names', 'invalid'],
    'reset not true or false' => [['reset' => 'please'], 'reset', 'invalid'],
    'nothing to change' => [['colour' => 'teal'], 'order', 'required'],
]);

it('never refuses an id it does not know, so an older app keeps working', function () {
    [, $token] = sidebarPerson($this);

    $this->asToken($token)->putJson('/api/settings/sidebar', ['order' => ['record', 'whiteboard', 'library'], 'hidden' => ['whiteboard'], 'seen' => ['whiteboard']])->assertOk()
        ->assertJsonPath('hidden', [])->assertJsonPath('seen', SidebarLayout::IDS)
        ->assertJsonMissingPath('order.10');
});

it('follows the Call Assistant\'s names in the default until the person reorders', function () {
    [$user, $token] = sidebarPerson($this);
    $flags = app(InterfaceFlags::class);
    $names = fn (bool $on) => [$flags->set(InterfaceFlags::CA_NAMES, $on, 0, [], []), $flags->forget()];

    $names(true);
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('order', SidebarLayout::NAMED_IDS)->assertJsonPath('is_default', true);
    // Only the names changed: the order still follows the default.
    $this->asToken($token)->putJson('/api/settings/sidebar', ['names' => false])->assertOk();
    $names(false);
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('order', SidebarLayout::IDS)->assertJsonPath('names', false);

    // Sending the default's order keeps following it; any other order is the person's from then on.
    $this->asToken($token)->putJson('/api/settings/sidebar', ['order' => SidebarLayout::IDS])->assertOk();
    expect(sidebarStored($user))->not->toHaveKey('order');
    $mine = ['record', 'ask', 'library', 'projects', 'live', 'coach', 'activity', 'help', 'settings', 'account'];
    $this->asToken($token)->putJson('/api/settings/sidebar', ['order' => $mine])->assertOk();
    $names(true);
    $this->asToken($token)->getJson('/api/settings/sidebar')->assertOk()->assertJsonPath('order', $mine)->assertJsonPath('is_default', false);
});
