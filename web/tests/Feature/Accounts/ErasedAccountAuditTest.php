<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountDeletion;
use App\Services\AuditLog;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| An erased account's audit log: the entries stay for the log's year with what happened and when, without the person
| (their account, device, address, browser, details), and entries by others that named them show the event's name.
*/

function auditRow(array $attributes): AuditEvent
{
    return AuditEvent::query()->create($attributes + ['actor' => 'web']);
}

function eraseNow(User $user): void
{
    app(AccountDeletion::class)->schedule($user->fresh());
    test()->travel(7)->days();
    test()->travel(1)->minutes();
    expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);
}

it('keeps the person\'s own entries without who, where from or details', function () {
    $user = Fx::user(['email' => 'Gone_Person@example.test']);
    $own = auditRow([
        'user_id' => $user->id, 'event' => 'login', 'device_id' => str_repeat('A', 26), 'subject_type' => 'user', 'subject_id' => (string) $user->id,
        'summary' => 'Signed in on Gone Person\'s laptop', 'ip' => '203.0.113.7', 'user_agent' => 'Firefox/140', 'meta' => ['email' => 'gone_person@example.test'],
    ]);
    $at = $own->created_at->toDateTimeString();

    eraseNow($user);

    expect(User::query()->find($user->id))->toBeNull();
    $kept = AuditEvent::query()->find($own->id);
    expect($kept)->not->toBeNull()
        ->and($kept->event)->toBe('login')
        ->and($kept->actor)->toBe('web')
        ->and($kept->created_at->toDateTimeString())->toBe($at)
        ->and($kept->summary)->toBe(AuditLog::label('login'))
        ->and($kept->user_id)->toBeNull()
        ->and($kept->device_id)->toBeNull()
        ->and($kept->subject_id)->toBeNull()
        ->and($kept->ip)->toBeNull()
        ->and($kept->user_agent)->toBeNull()
        ->and($kept->meta)->toBeNull();
    // The request to delete, written by the person, is kept the same way.
    expect(AuditEvent::query()->where('event', 'account_deletion_requested')->whereNull('user_id')->count())->toBe(1);
});

it('takes the person out of entries by others that named them, and leaves the rest alone', function () {
    $user = Fx::user(['email' => 'gone_person@example.test']);
    $staff = Fx::user();
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Team');
    $solo = Workspace::query()->findOrFail($user->current_workspace_id);

    $byStaff = auditRow([
        'user_id' => $staff->id, 'event' => 'entitlements_changed', 'subject_type' => 'user', 'subject_id' => (string) $user->id,
        'summary' => 'Features and limits changed for gone_person@example.test', 'ip' => '198.51.100.2',
    ]);
    $byTeam = auditRow([
        'user_id' => $owner->id, 'event' => 'member_removed', 'subject_type' => 'workspace', 'subject_id' => (string) $team->id,
        'summary' => 'Removed GONE_PERSON@example.test from Team', 'meta' => ['email' => 'gone_person@example.test'],
    ]);
    $aboutSolo = auditRow([
        'user_id' => null, 'actor' => 'system', 'event' => 'plan_assigned', 'subject_type' => 'workspace', 'subject_id' => (string) $solo->id,
        'summary' => 'Gone Person Studio\'s plan ended: back on Free',
    ]);
    // "_" matches any character in LIKE: an address that only looks alike stays as it was.
    $lookalike = auditRow([
        'user_id' => $owner->id, 'event' => 'member_removed', 'subject_type' => 'workspace', 'subject_id' => (string) $team->id,
        'summary' => 'Removed goneXperson@example.test from Team', 'ip' => '198.51.100.3',
    ]);

    eraseNow($user);

    $byStaff->refresh();
    expect($byStaff->user_id)->toBe($staff->id)
        ->and($byStaff->ip)->toBe('198.51.100.2')
        ->and($byStaff->summary)->toBe(AuditLog::label('entitlements_changed'))
        ->and($byStaff->subject_type)->toBe('user')
        ->and($byStaff->subject_id)->toBeNull();
    $byTeam->refresh();
    expect($byTeam->user_id)->toBe($owner->id)
        ->and($byTeam->summary)->toBe(AuditLog::label('member_removed'))
        ->and($byTeam->meta)->toBeNull();
    expect($aboutSolo->refresh()->summary)->toBe(AuditLog::label('plan_assigned'));
    $lookalike->refresh();
    expect($lookalike->summary)->toBe('Removed goneXperson@example.test from Team')
        ->and($lookalike->ip)->toBe('198.51.100.3');

    expect(mb_strtolower((string) json_encode(AuditEvent::query()->get())))->not->toContain('gone_person')->not->toContain('gone person');
});

it('takes out only the whole address, never one it is a part of', function () {
    $user = Fx::user(['email' => 'n@example.test']);
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Team');
    $row = fn (string $summary): AuditEvent => auditRow([
        'user_id' => $owner->id, 'event' => 'member_removed', 'subject_type' => 'workspace', 'subject_id' => (string) $team->id, 'summary' => $summary,
    ]);
    $theirs = $row('Removed N@example.test from Team.');
    $longerName = $row('Removed john@example.test from Team');
    $longerDomain = $row('Removed n@example.testing from Team');
    $subdomain = $row('Removed n@example.test.org from Team');

    eraseNow($user);

    expect($theirs->refresh()->summary)->toBe(AuditLog::label('member_removed'))
        ->and($longerName->refresh()->summary)->toBe('Removed john@example.test from Team')
        ->and($longerDomain->refresh()->summary)->toBe('Removed n@example.testing from Team')
        ->and($subdomain->refresh()->summary)->toBe('Removed n@example.test.org from Team');
});

it('takes the device, address and browser out of entries made from the person\'s devices, whoever\'s they are', function () {
    $user = Fx::user();
    $device = Fx::device($user);
    $owner = Fx::user();
    $fromDevice = auditRow([
        'user_id' => $owner->id, 'event' => 'device_renamed', 'actor' => 'device', 'device_id' => $device->id,
        'summary' => 'Device renamed: Office', 'ip' => '203.0.113.9', 'user_agent' => 'EchoLedger/2.0',
    ]);

    eraseNow($user);

    $fromDevice->refresh();
    expect($fromDevice->user_id)->toBe($owner->id)
        ->and($fromDevice->summary)->toBe('Device renamed: Office')
        ->and($fromDevice->device_id)->toBeNull()
        ->and($fromDevice->ip)->toBeNull()
        ->and($fromDevice->user_agent)->toBeNull();
});

it('finishes on the next run when a run stopped after the devices and workspaces went', function () {
    $user = Fx::user(['email' => 'retry@example.test']);
    $solo = (int) $user->current_workspace_id;
    $device = Fx::device($user);
    $owner = Fx::user();
    $aboutSolo = auditRow([
        'user_id' => null, 'actor' => 'system', 'event' => 'plan_assigned', 'subject_type' => 'workspace', 'subject_id' => (string) $solo,
        'summary' => 'Retry Studio\'s plan ended: back on Free',
    ]);
    $fromDevice = auditRow([
        'user_id' => $owner->id, 'event' => 'device_renamed', 'actor' => 'device', 'device_id' => $device->id, 'summary' => 'Device renamed', 'ip' => '203.0.113.9',
    ]);
    // The first run stops once the workspace has gone.
    $stop = true;
    Workspace::deleted(function () use (&$stop): void {
        if ($stop) {
            throw new RuntimeException('stopped');
        }
    });
    app(AccountDeletion::class)->schedule($user->fresh());
    $this->travel(7)->days();
    $this->travel(1)->minutes();
    Artisan::call('echoledger:erase-accounts');
    expect(User::query()->find($user->id))->not->toBeNull()
        ->and(Workspace::query()->find($solo))->toBeNull();

    $stop = false;
    expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);

    expect(User::query()->find($user->id))->toBeNull()
        ->and($aboutSolo->refresh()->summary)->toBe(AuditLog::label('plan_assigned'))
        ->and($fromDevice->refresh()->ip)->toBeNull()
        ->and($fromDevice->device_id)->toBeNull();
});
