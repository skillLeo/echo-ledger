<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Support\Shell;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\LabelList;
use App\Models\LabelListUndo;
use App\Models\SessionLabel;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\SignUp;
use App\Services\InterfaceFlags;
use App\Services\Lists\DefaultLabels;
use App\Services\Lists\LabelLists;
use App\Services\Workspaces\Workspaces;
use App\Support\IconsAndColours;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
 * docs/API.md "Labels v2 (since 2.0.0-ce)" and "Icons and colours (since 2.0.0-ce)": a list has an icon and any #rrggbb
 * colour, always; while labels_v2 is on for the person, a new name or label is at most 30 characters, a person has at
 * most 100 lists in a workspace, the default labels can be added, and a deleted list comes back within a minute. A label
 * never crosses people or workspaces: every read, write, restore and default is the signed-in person's own, in the
 * device's workspace.
 */

const LV2_THIRTY_FIVE = 'Long name xxxxxxxxxxxxxxxxxxxxxxxxx';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
    $this->me = Fx::user(['name' => 'Amina Khan', 'email' => 'amina.labels@example.test']);
    $this->token = Fx::token(Fx::device($this->me));
    $this->workspace = Workspace::query()->findOrFail($this->me->current_workspace_id);
    // On for this person (the admin's lists); a test of the flag off turns it off.
    app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, false, 0, [], [$this->me->id]);
});

/** labels_v2 off for everyone. */
function lv2Off(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, false, 0, [], []);
}

/** labels_v2 on for everyone. */
function lv2Everyone(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, true, 0, [], []);
}

/** A teammate in my workspace with a device there: [user, token]. */
function lv2Mate(object $test, WorkspaceRole $role = WorkspaceRole::Member): array
{
    $mate = Fx::user(['name' => 'Bilal Ahmed', 'email' => 'bilal.labels@example.test']);
    app(Workspaces::class)->addMember($test->workspace, $mate, $role);
    $mate->forceFill(['current_workspace_id' => $test->workspace->id])->save();

    return [$mate, Fx::token(Fx::device($mate, ['workspace_id' => $test->workspace->id]))];
}

/** A team of someone else's that I belong to too, with a device of mine there: [workspace, token]. */
function lv2SecondWorkspace(object $test): array
{
    $owner = Fx::user(['name' => 'Sana Malik', 'email' => 'sana.labels@example.test']);
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    app(Workspaces::class)->addMember($team, $test->me);

    return [$team, Fx::token(Fx::device($test->me, ['workspace_id' => $team->id]))];
}

/** A recording of [$owner] (in their current workspace unless given) with these labels, written straight in. */
function lv2Labelled(User $owner, array $labels, array $state = []): CaptureSession
{
    $session = CaptureSession::factory()->create(['user_id' => $owner->id, ...$state]);
    foreach ($labels as $label) {
        SessionLabel::query()->create(['capture_session_id' => $session->id, 'label' => $label]);
    }

    return $session;
}

/** @return list<string> the recording's labels as stored, whoever asks */
function lv2LabelsOf(string $id): array
{
    return SessionLabel::query()->where('capture_session_id', $id)->orderBy('id')->pluck('label')->all();
}

/** [$count] lists of [$user]'s, "List 1" to "List n", written straight in (in their current workspace unless given). */
function lv2Lists(User $user, int $count, ?int $workspaceId = null): void
{
    $now = now();
    foreach (array_chunk(range(1, $count), 100) as $chunk) {
        DB::table('label_lists')->insert(array_map(fn (int $i): array => ['workspace_id' => $workspaceId ?? $user->current_workspace_id, 'user_id' => $user->id,
            'label_key' => "list {$i}", 'name' => "List {$i}", 'color' => null, 'position' => $i - 1, 'created_at' => $now, 'updated_at' => $now], $chunk));
    }
}

/** @return list<array<string, mixed>> the person's lists as the apps read them */
function lv2ListsOf(object $test, string $token): array
{
    app('auth')->forgetGuards();

    return $test->flushHeaders()->withHeaders(['Accept' => 'application/json'])->withToken($token)->getJson('/api/lists')->assertOk()->json('data');
}

/** @return list<string> the names of [$user]'s lists in [$workspaceId], in their order */
function lv2Names(User $user, int $workspaceId): array
{
    return LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $user->id)->orderBy('position')->pluck('name')->all();
}

describe('the icon and the colour (always)', function () {
    it('takes an icon from the shared list on POST and PATCH, null takes it off, and refuses a name not in the list', function () {
        lv2Off();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Clients', 'icon' => 'briefcase'])->assertCreated()
            ->assertJsonPath('data.icon', 'briefcase');
        $this->api($this->token)->patchJson('/api/lists/clients', ['icon' => 'flame'])->assertOk()->assertJsonPath('data.icon', 'flame');
        expect(lv2ListsOf($this, $this->token)[0])->toMatchArray(['key' => 'clients', 'icon' => 'flame']);

        foreach (['not-an-icon', 'FLAME', 'flame-2', 'brand-unknown'] as $bad) {
            $this->api($this->token)->patchJson('/api/lists/clients', ['icon' => $bad])->assertStatus(422)
                ->assertJson(['code' => 'validation_failed', 'errors' => ['icon' => ['Choose an icon from the list.']]]);
            $this->api($this->token)->postJson('/api/lists', ['name' => 'Other', 'icon' => $bad])->assertStatus(422)->assertJsonValidationErrors('icon');
        }
        expect(LabelList::query()->pluck('icon', 'label_key')->all())->toBe(['clients' => 'flame']);

        $this->api($this->token)->patchJson('/api/lists/clients', ['icon' => null])->assertOk()->assertJsonPath('data.icon', null);
        // Without `icon`, PATCH leaves it as it is.
        $this->api($this->token)->patchJson('/api/lists/clients', ['icon' => 'star'])->assertOk();
        $this->api($this->token)->patchJson('/api/lists/clients', ['color' => '#2d9a63'])->assertOk()->assertJsonPath('data.icon', 'star');
    });

    it('tells the other devices when only the icon changed: the recordings in the list get a new updated_at', function () {
        lv2Off();
        $session = lv2Labelled($this->me, ['Clients']);
        lv2ListsOf($this, $this->token);
        $before = CaptureSession::query()->withoutGlobalScopes()->findOrFail($session->id)->updated_at;
        $this->travel(5)->seconds();

        $this->api($this->token)->patchJson('/api/lists/clients', ['icon' => 'briefcase'])->assertOk();

        expect(CaptureSession::query()->withoutGlobalScopes()->findOrFail($session->id)->updated_at->gt($before))->toBeTrue();
    });

    it('takes any #rrggbb, a preset or a custom colour, kept in lower case, and still picks one of the eight without a colour', function () {
        lv2Off();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Custom', 'color' => '#123ABC'])->assertCreated()->assertJsonPath('data.color', '#123abc');
        // A custom colour takes none of the eight: the first of them in the picker's order, grey.
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Picked'])->assertCreated()->assertJsonPath('data.color', '#8e8a80');
        foreach (IconsAndColours::COLOURS as $hex) {
            $this->api($this->token)->patchJson('/api/lists/custom', ['color' => strtoupper($hex)])->assertOk()->assertJsonPath('data.color', $hex);
        }
        foreach (['red', '#12345', '#1234567', '#12345g', '123abc'] as $bad) {
            $this->api($this->token)->patchJson('/api/lists/custom', ['color' => $bad])->assertStatus(422)->assertJsonValidationErrors('color');
        }
        expect(LabelList::query()->where('label_key', 'custom')->value('color'))->toBe('#8e8a80');
    });

    it('keeps the contract\'s icons, groups, search words and colours, word for word', function () {
        $doc = (string) file_get_contents(dirname(__DIR__, 4).'/docs/API.md');
        $start = (int) strpos($doc, '### Icons and colours (since 2.0.0-ce)');
        $end = strpos($doc, "\n### ", $start + 10);
        $section = substr($doc, $start, $end === false ? null : $end - $start);
        $groups = [];
        $group = null;
        foreach (explode("\n", substr($section, (int) strpos($section, '**Icons**'))) as $line) {
            if (preg_match('/^\*\*(.+?)\*\*$/u', trim($line), $m) === 1 && $m[1] !== 'Icons') {
                $group = $m[1];
                $groups[$group] = [];
            } elseif ($group !== null && preg_match('/^\| `([a-z0-9-]+)` \| (.+?) \| (.+?) \|$/u', trim($line), $m) === 1) {
                $groups[$group][] = ['name' => $m[1], 'en' => array_map('trim', explode(',', $m[2])), 'ur' => array_map('trim', explode('،', $m[3]))];
            }
        }
        preg_match_all('/`([a-z]+)` \| `(#[0-9a-f]{6})`/', $section, $colours, PREG_SET_ORDER);
        $kept = [];
        foreach (IconsAndColours::groups() as $g) {
            $kept[$g['name']] = $g['icons'];
        }

        expect($kept)->toBe($groups)
            ->and(count(IconsAndColours::icons()))->toBe(201)->and(array_unique(IconsAndColours::icons()))->toBe(IconsAndColours::icons())
            ->and(collect($colours)->mapWithKeys(fn (array $c): array => [$c[1] => $c[2]])->sortKeys()->all())->toBe(collect(IconsAndColours::COLOURS)->sortKeys()->all());
        foreach (LabelLists::DEFAULTS as $default) {
            expect(IconsAndColours::isIcon($default['icon']))->toBeTrue()->and(IconsAndColours::COLOURS)->toHaveKey($default['color']);
        }
    });
});

describe('names while labels_v2 is on', function () {
    it('takes a new name of at most 30 characters on POST and PATCH; one made longer before stays and keeps working', function () {
        $this->api($this->token)->postJson('/api/lists', ['name' => str_repeat('x', 31)])->assertStatus(422)
            ->assertExactJson(['message' => 'Use at most 30 characters.', 'code' => 'validation_failed', 'errors' => ['name' => ['Use at most 30 characters.']]]);
        $this->api($this->token)->postJson('/api/lists', ['name' => str_repeat('ب', 30)])->assertCreated();
        LabelList::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'label_key' => mb_strtolower(LV2_THIRTY_FIVE),
            'name' => LV2_THIRTY_FIVE, 'position' => 1]);
        $key = rawurlencode(mb_strtolower(LV2_THIRTY_FIVE));

        $this->api($this->token)->patchJson("/api/lists/{$key}", ['name' => LV2_THIRTY_FIVE, 'color' => '#458cde', 'icon' => 'star'])->assertOk()
            ->assertJson(['data' => ['name' => LV2_THIRTY_FIVE, 'color' => '#458cde', 'icon' => 'star']]);
        $this->api($this->token)->patchJson("/api/lists/{$key}", ['name' => str_repeat('y', 31)])->assertStatus(422)->assertJsonPath('errors.name.0', 'Use at most 30 characters.');
        $this->api($this->token)->patchJson("/api/lists/{$key}", ['name' => 'Short again'])->assertOk()->assertJsonPath('data.key', 'short again');

        expect(lv2Names($this->me, $this->workspace->id))->toBe([str_repeat('ب', 30), 'Short again']);
    });

    it('takes a new label of at most 30 characters on a recording and in the bulk label, and any label the person has already', function () {
        $session = lv2Labelled($this->me, [LV2_THIRTY_FIVE]);
        $other = lv2Labelled($this->me, []);

        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => [str_repeat('z', 31)]])->assertStatus(422)
            ->assertJson(['code' => 'validation_failed', 'errors' => ['labels' => ['Use at most 30 characters.']]]);
        $this->api($this->token)->postJson('/api/sessions/bulk', ['ids' => [$other->id], 'action' => 'label', 'label' => str_repeat('z', 31)])->assertStatus(422)
            ->assertJson(['errors' => ['label' => ['Use at most 30 characters.']]]);
        expect(lv2LabelsOf($session->id))->toBe([LV2_THIRTY_FIVE])->and(lv2LabelsOf($other->id))->toBe([]);

        // The 35 characters made before are the person's: they keep working everywhere.
        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => [LV2_THIRTY_FIVE, str_repeat('z', 30)]])->assertOk();
        $this->api($this->token)->postJson('/api/sessions/bulk', ['ids' => [$other->id], 'action' => 'label', 'label' => mb_strtoupper(LV2_THIRTY_FIVE)])->assertOk();
        expect(lv2LabelsOf($session->id))->toBe([LV2_THIRTY_FIVE, str_repeat('z', 30)])->and(lv2LabelsOf($other->id))->toBe([mb_strtoupper(LV2_THIRTY_FIVE)]);
    });

    it('keeps names up to 40 characters while labels_v2 is off', function () {
        lv2Off();
        $session = lv2Labelled($this->me, []);

        $this->api($this->token)->postJson('/api/lists', ['name' => str_repeat('x', 40)])->assertCreated();
        $this->api($this->token)->postJson('/api/lists', ['name' => str_repeat('x', 41)])->assertStatus(422)->assertJsonPath('errors.name.0', 'The name is at most 40 characters.');
        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => [str_repeat('w', 40)]])->assertOk();

        expect(lv2LabelsOf($session->id))->toBe([str_repeat('w', 40)]);
    });
});

describe('at most 100 lists while labels_v2 is on', function () {
    it('refuses the 101st list from POST /api/lists, a new label on a recording or the bulk label, and nothing changes', function () {
        lv2Lists($this->me, 99);
        $session = lv2Labelled($this->me, ['List 1']);
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Hundredth'])->assertCreated()->assertJsonPath('data.position', 99);

        $this->api($this->token)->postJson('/api/lists', ['name' => 'One more'])->assertStatus(409)
            ->assertExactJson(['message' => 'You can have at most 100 labels.', 'code' => 'label_limit_reached']);
        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => ['List 1', 'Brand new']])->assertStatus(409)->assertJsonPath('code', 'label_limit_reached');
        $this->api($this->token)->postJson('/api/sessions/bulk', ['ids' => [$session->id], 'action' => 'label', 'label' => 'Brand new'])->assertStatus(409)
            ->assertJsonPath('code', 'label_limit_reached');
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(100)->and(lv2LabelsOf($session->id))->toBe(['List 1']);

        // Labels the person has, and a fixed chip's word (never a list), still go on.
        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => ['List 1', 'list 2', 'Important']])->assertOk();
        $this->api($this->token)->postJson('/api/sessions/bulk', ['ids' => [$session->id], 'action' => 'label', 'label' => 'HUNDREDTH'])->assertOk();
        expect(lv2LabelsOf($session->id))->toBe(['List 1', 'list 2', 'Important', 'HUNDREDTH'])
            ->and(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(100);
    });

    it('counts the 100 again under the lock: a list another device made after the first check still stops the 101st, and nothing changes', function () {
        lv2Lists($this->me, 99);
        $session = lv2Labelled($this->me, ['List 1']);
        $writes = 0;
        // Another device's new list comes in just after this request's first check, as this request writes its first label.
        SessionLabel::creating(function () use (&$writes): void {
            if ($writes++ === 0) {
                DB::table('label_lists')->insert(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'label_key' => 'from another device',
                    'name' => 'From another device', 'position' => 99, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => ['List 1', 'Brand new']])->assertStatus(409)
            ->assertExactJson(['message' => 'You can have at most 100 labels.', 'code' => 'label_limit_reached']);
        // Refused after both labels were written (past the first check), and rolled back.
        expect($writes)->toBe(2)->and(lv2LabelsOf($session->id))->toBe(['List 1'])->and(LabelList::query()->where('label_key', 'brand new')->exists())->toBeFalse();

        $writes = 0;
        $this->api($this->token)->postJson('/api/sessions/bulk', ['ids' => [$session->id], 'action' => 'label', 'label' => 'Brand new'])->assertStatus(409)
            ->assertJsonPath('code', 'label_limit_reached');
        expect(lv2LabelsOf($session->id))->toBe(['List 1'])->and(LabelList::query()->where('label_key', 'brand new')->exists())->toBeFalse()
            ->and($writes)->toBe(1);
    });

    it('counts a label a recording carries without a list yet as one of the 100', function () {
        lv2Lists($this->me, 99);
        lv2Labelled($this->me, ['Carried']);

        $this->api($this->token)->postJson('/api/lists', ['name' => 'Newcomer'])->assertStatus(409)->assertJsonPath('code', 'label_limit_reached');
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(100);
    });

    it('lets someone with more than 100 keep them all, rename them and add none', function () {
        lv2Lists($this->me, 105);
        $session = lv2Labelled($this->me, []);

        expect(lv2ListsOf($this, $this->token))->toHaveCount(105);
        $this->api($this->token)->patchJson('/api/lists/list%201', ['name' => 'First'])->assertOk();
        $this->api($this->token)->deleteJson('/api/lists/list%202')->assertOk();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Another'])->assertStatus(409)->assertJsonPath('code', 'label_limit_reached');
        $this->api($this->token)->patchJson("/api/sessions/{$session->id}", ['labels' => ['Another']])->assertStatus(409);

        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(104);
    });

    it('has no limit while labels_v2 is off', function () {
        lv2Off();
        lv2Lists($this->me, 100);

        $this->api($this->token)->postJson('/api/lists', ['name' => 'One more'])->assertCreated();
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(101);
    });

    it('counts each person\'s lists in each workspace on their own', function () {
        [, $mateToken] = lv2Mate($this);
        [$team, $teamToken] = lv2SecondWorkspace($this);
        lv2Everyone();
        lv2Lists($this->me, 100);

        $this->api($this->token)->postJson('/api/lists', ['name' => 'Too many'])->assertStatus(409);
        $this->api($teamToken)->postJson('/api/lists', ['name' => 'Fine here'])->assertCreated();
        $this->api($mateToken)->postJson('/api/lists', ['name' => 'Fine for me'])->assertCreated();

        expect(lv2Names($this->me, $team->id))->toBe(['Fine here']);
    });
});

describe('POST /api/lists/defaults', function () {
    it('is not there while labels_v2 is off', function () {
        lv2Off();

        $this->api($this->token)->postJson('/api/lists/defaults')->assertNotFound()->assertJson(['code' => 'not_found']);
        expect(LabelList::query()->count())->toBe(0);
    });

    it('adds the five at the end of the row in the table\'s order, with their colours and icons, and only once', function () {
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Clients', 'color' => '#123abc'])->assertCreated();

        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertExactJson([
            'data' => [
                ['key' => 'clients', 'name' => 'Clients', 'color' => '#123abc', 'icon' => null, 'position' => 0, 'count' => 0],
                ['key' => 'urgent', 'name' => 'Urgent', 'color' => '#e15f56', 'icon' => 'flame', 'position' => 1, 'count' => 0],
                ['key' => 'pending', 'name' => 'Pending', 'color' => '#b3820f', 'icon' => 'clock-hour-4', 'position' => 2, 'count' => 0],
                ['key' => 'in progress', 'name' => 'In progress', 'color' => '#458cde', 'icon' => 'progress', 'position' => 3, 'count' => 0],
                ['key' => 'follow up', 'name' => 'Follow up', 'color' => '#9159d6', 'icon' => 'arrow-back-up', 'position' => 4, 'count' => 0],
                ['key' => 'done', 'name' => 'Done', 'color' => '#2d9a63', 'icon' => 'circle-check', 'position' => 5, 'count' => 0],
            ],
            'added' => ['urgent', 'pending', 'in progress', 'follow up', 'done'],
        ]);
        expect(AuditEvent::query()->where('event', 'list_created')->where('user_id', $this->me->id)->pluck('summary')->all())
            ->toBe(['List made: Clients', 'List made: Urgent', 'List made: Pending', 'List made: In progress', 'List made: Follow up', 'List made: Done']);

        // "Restore default labels" after one was deleted brings back that one, at the end.
        $this->api($this->token)->deleteJson('/api/lists/pending')->assertOk();
        $again = $this->api($this->token)->postJson('/api/lists/defaults')->assertOk();
        expect($again->json('added'))->toBe(['pending'])
            ->and(array_column($again->json('data'), 'name'))->toBe(['Clients', 'Urgent', 'In progress', 'Follow up', 'Done', 'Pending']);
        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonPath('added', []);
    });

    it('names them in the account\'s language, Urdu, with the same keys in `added`', function () {
        Shell::remember($this->me, 'app_language', 'ur');

        $answer = $this->api($this->token)->postJson('/api/lists/defaults')->assertOk();

        expect($answer->json('added'))->toBe(['urgent', 'pending', 'in progress', 'follow up', 'done'])
            ->and(array_column($answer->json('data'), 'name'))->toBe(['فوری', 'زیر التوا', 'جاری', 'فالو اپ', 'مکمل'])
            ->and(array_column($answer->json('data'), 'icon'))->toBe(['flame', 'clock-hour-4', 'progress', 'arrow-back-up', 'circle-check']);
    });

    it('finds a default by its English or its Urdu name, capitals and spaces ignored', function () {
        foreach (['URGENT', 'followup', 'زیر التوا', 'D o n e'] as $name) {
            $this->api($this->token)->postJson('/api/lists', ['name' => $name])->assertCreated();
        }

        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonPath('added', ['in progress']);
        expect(lv2Names($this->me, $this->workspace->id))->toBe(['URGENT', 'followup', 'زیر التوا', 'D o n e', 'In progress']);
    });

    it('counts a label carried without a list as a list of that name', function () {
        lv2Labelled($this->me, ['urgent']);

        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonPath('added', ['pending', 'in progress', 'follow up', 'done']);
        expect(lv2Names($this->me, $this->workspace->id))->toBe(['urgent', 'Pending', 'In progress', 'Follow up', 'Done']);
    });

    it('adds only as many as fit under the 100', function () {
        lv2Lists($this->me, 97);

        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonPath('added', ['urgent', 'pending', 'in progress']);
        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonPath('added', []);
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(100);
    });

    it('adds them to the person\'s own lists in the device\'s workspace only', function () {
        [$mate] = lv2Mate($this);
        [$team] = lv2SecondWorkspace($this);
        lv2Labelled($mate, ['Their label'], ['workspace_id' => $this->workspace->id]);

        $this->api($this->token)->postJson('/api/lists/defaults')->assertOk()->assertJsonCount(5, 'added');

        expect(LabelList::query()->where('user_id', $mate->id)->count())->toBe(0)
            ->and(lv2Names($this->me, $team->id))->toBe([])
            ->and(LabelList::query()->where('user_id', $this->me->id)->where('workspace_id', $this->workspace->id)->count())->toBe(5);
    });

    it('is refused to a viewer, as every change of lists is', function () {
        [$viewer, $viewerToken] = lv2Mate($this, WorkspaceRole::Viewer);
        lv2Everyone();

        $this->api($viewerToken)->postJson('/api/lists/defaults')->assertForbidden()->assertJson(['code' => 'not_allowed']);
        $this->api($viewerToken)->postJson('/api/lists/anything/restore')->assertForbidden()->assertJson(['code' => 'not_allowed']);
        expect(LabelList::query()->where('user_id', $viewer->id)->count())->toBe(0);
    });
});

describe('Undo after a delete', function () {
    it('keeps a deleted list a minute and brings it back with its name, colour, icon and place, on the recordings that lost it', function () {
        [$mate] = lv2Mate($this);
        $a = lv2Labelled($this->me, ['Clients', 'Other']);
        $b = lv2Labelled($this->me, ['clients']);
        $binned = lv2Labelled($this->me, ['CLIENTS']);
        $binned->delete();
        $theirs = lv2Labelled($mate, ['Clients'], ['workspace_id' => $this->workspace->id]);
        lv2ListsOf($this, $this->token);
        $this->api($this->token)->patchJson('/api/lists/clients', ['color' => '#123abc', 'icon' => 'briefcase'])->assertOk();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Home'])->assertCreated();

        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()
            ->assertExactJson(['key' => 'clients', 'changed' => 3, 'restore_until' => '2026-12-24T10:01:00+00:00']);
        expect(lv2LabelsOf($a->id))->toBe(['Other'])->and(lv2LabelsOf($binned->id))->toBe([])
            ->and(lv2Names($this->me, $this->workspace->id))->toBe(['Other', 'Home']);
        $before = CaptureSession::query()->withoutGlobalScopes()->findOrFail($b->id)->updated_at;
        $this->travel(59)->seconds();

        // From another device of mine.
        $this->api(Fx::token(Fx::device($this->me)))->postJson('/api/lists/clients/restore')->assertOk()->assertExactJson([
            'data' => ['key' => 'clients', 'name' => 'Clients', 'color' => '#123abc', 'icon' => 'briefcase', 'position' => 0, 'count' => 2],
            'changed' => 3,
        ]);

        expect(lv2LabelsOf($a->id))->toBe(['Other', 'Clients'])
            ->and(lv2LabelsOf($b->id))->toBe(['clients'])
            ->and(lv2LabelsOf($binned->id))->toBe(['CLIENTS'])
            ->and(lv2LabelsOf($theirs->id))->toBe(['Clients'])
            ->and(lv2Names($this->me, $this->workspace->id))->toBe(['Clients', 'Other', 'Home'])
            ->and(CaptureSession::query()->withoutGlobalScopes()->findOrFail($b->id)->updated_at->gt($before))->toBeTrue()
            ->and(AuditEvent::query()->where('event', 'list_restored')->where('user_id', $this->me->id)->value('summary'))->toBe('List brought back: Clients')
            ->and(LabelListUndo::query()->count())->toBe(0);
        // Once only.
        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertStatus(410)
            ->assertExactJson(['message' => 'This label can no longer be brought back.', 'code' => 'restore_expired']);
    });

    it('answers 410 restore_expired after the minute, and nothing comes back', function () {
        $session = lv2Labelled($this->me, ['Clients']);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk();
        $this->travel(60)->seconds();

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertStatus(410)->assertJson(['code' => 'restore_expired']);
        $this->api($this->token)->postJson('/api/lists/never-made/restore')->assertStatus(410)->assertJson(['code' => 'restore_expired']);

        expect(lv2LabelsOf($session->id))->toBe([])->and(LabelList::query()->count())->toBe(0)->and(LabelListUndo::query()->count())->toBe(0);
    });

    it('answers 409 list_exists when a list of that name was made in the meantime, and changes nothing', function () {
        $a = lv2Labelled($this->me, ['Clients']);
        $b = lv2Labelled($this->me, []);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'CLIENTS'])->assertCreated();

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertStatus(409)->assertJson(['code' => 'list_exists', 'name' => 'CLIENTS']);
        expect(lv2LabelsOf($a->id))->toBe([])->and(lv2Names($this->me, $this->workspace->id))->toBe(['CLIENTS']);

        // A label typed on a recording makes the list as well.
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk();
        $this->api($this->token)->patchJson("/api/sessions/{$b->id}", ['labels' => ['Clients']])->assertOk();
        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertStatus(409)->assertJson(['code' => 'list_exists']);
    });

    it('puts the label back only on the recordings still there, with room for it', function () {
        $a = lv2Labelled($this->me, ['Clients']);
        $gone = lv2Labelled($this->me, ['Clients']);
        $full = lv2Labelled($this->me, ['Clients']);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()->assertJsonPath('changed', 3);
        $gone->forceDelete();
        $twenty = array_map(fn (int $i): string => "Label {$i}", range(1, 20));
        $this->api($this->token)->patchJson("/api/sessions/{$full->id}", ['labels' => $twenty])->assertOk();

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJson(['changed' => 1, 'data' => ['count' => 1]]);
        expect(lv2LabelsOf($a->id))->toBe(['Clients'])->and(lv2LabelsOf($full->id))->toBe($twenty);
    });

    it('keeps the first delete\'s Undo when two devices delete the same list at once', function () {
        $session = lv2Labelled($this->me, ['Clients']);
        lv2ListsOf($this, $this->token);
        $lists = app(LabelLists::class);
        $first = null;
        LabelList::retrieved(function () use (&$first, $lists): void {
            if ($first === null) {
                $first = false;
                // The other device's delete goes through just after this one read the list.
                $first = $lists->delete($this->workspace->id, $this->me->id, 'clients');
            }
        });

        expect(fn () => $lists->delete($this->workspace->id, $this->me->id, 'clients'))->toThrow(ApiError::class, 'List not found.');
        expect($first)->toMatchArray(['key' => 'clients', 'changed' => 1])
            ->and(LabelListUndo::query()->sole()->labels)->toBe(['Clients' => [$session->id]]);
        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJsonPath('changed', 1);
        expect(lv2LabelsOf($session->id))->toBe(['Clients']);
    });

    it('works within its minute for someone with more than 100 lists: it brings back what was there', function () {
        lv2Lists($this->me, 120);
        $session = lv2Labelled($this->me, ['List 7']);
        $this->api($this->token)->deleteJson('/api/lists/list%207')->assertOk()->assertJsonPath('changed', 1);

        $this->api($this->token)->postJson('/api/lists/list%207/restore')->assertOk()->assertJson(['changed' => 1, 'data' => ['name' => 'List 7', 'position' => 6]]);
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(120)->and(lv2LabelsOf($session->id))->toBe(['List 7']);
    });

    it('works within its minute even after a new list took the place under the 100, and then no list can be added', function () {
        lv2Lists($this->me, 99);
        $session = lv2Labelled($this->me, ['Clients']);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk();
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Newcomer'])->assertCreated();

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJsonPath('changed', 1);
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(101)->and(lv2LabelsOf($session->id))->toBe(['Clients']);
        $this->api($this->token)->postJson('/api/lists', ['name' => 'One more'])->assertStatus(409)->assertJsonPath('code', 'label_limit_reached');
    });

    it('takes the new name off the recordings when another device renamed the list as it was deleted', function () {
        $session = lv2Labelled($this->me, ['Clients', 'Other']);
        lv2ListsOf($this, $this->token);
        $lists = app(LabelLists::class);
        $renamed = false;
        LabelList::retrieved(function () use (&$renamed, $lists): void {
            if (! $renamed) {
                $renamed = true;
                // The other device's rename goes through just after this delete read the list.
                $lists->update($this->workspace->id, $this->me->id, 'clients', true, 'Customers', false, null);
            }
        });

        expect($lists->delete($this->workspace->id, $this->me->id, 'clients'))->toMatchArray(['key' => 'customers', 'changed' => 1])
            ->and(lv2LabelsOf($session->id))->toBe(['Other'])
            ->and(lv2Names($this->me, $this->workspace->id))->toBe(['Other'])
            ->and(LabelListUndo::query()->sole()->only(['label_key', 'name', 'labels']))->toBe(['label_key' => 'customers', 'name' => 'Customers', 'labels' => ['Customers' => [$session->id]]]);
    });

    it('keeps one name on the list and its recordings when two devices rename it in the same moment', function () {
        $session = lv2Labelled($this->me, ['Clients', 'Other']);
        lv2ListsOf($this, $this->token);
        $lists = app(LabelLists::class);
        $renamed = false;
        LabelList::retrieved(function () use (&$renamed, $lists): void {
            if (! $renamed) {
                $renamed = true;
                // The other device's rename goes through just after this rename read the list.
                $lists->update($this->workspace->id, $this->me->id, 'clients', true, 'Customers', false, null);
            }
        });

        expect($lists->update($this->workspace->id, $this->me->id, 'clients', true, 'Buyers', false, null))->toMatchArray(['key' => 'buyers', 'name' => 'Buyers', 'count' => 1])
            ->and(lv2LabelsOf($session->id))->toBe(['Buyers', 'Other'])
            ->and(lv2Names($this->me, $this->workspace->id))->toBe(['Buyers', 'Other'])
            ->and(AuditEvent::query()->where('event', 'list_renamed')->orderBy('id')->pluck('summary')->all())
            ->toBe(['List renamed: Clients → Customers', 'List renamed: Customers → Buyers']);
    });

    it('brings back the latest delete of a name', function () {
        lv2Labelled($this->me, ['Clients']);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()->assertJsonPath('changed', 1);
        $this->api($this->token)->postJson('/api/lists', ['name' => 'Clients', 'icon' => 'star'])->assertCreated();
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()->assertJsonPath('changed', 0);

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJson(['changed' => 0, 'data' => ['icon' => 'star', 'count' => 0]]);
        expect(LabelListUndo::query()->count())->toBe(0);
    });

    it('keeps nothing while labels_v2 is off: the delete answers as before and there is no Undo', function () {
        lv2Off();
        lv2Labelled($this->me, ['Clients']);

        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()->assertExactJson(['key' => 'clients', 'changed' => 1]);
        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertNotFound()->assertJson(['code' => 'not_found']);
        expect(LabelListUndo::query()->count())->toBe(0);
    });

    it('lets the daily clean-up remove what nobody brought back', function () {
        $row = ['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'name' => 'Old', 'position' => 0, 'labels' => []];
        LabelListUndo::query()->create([...$row, 'label_key' => 'old', 'restore_until' => now()->subSecond()]);
        LabelListUndo::query()->create([...$row, 'label_key' => 'fresh', 'name' => 'Fresh', 'restore_until' => now()->addSeconds(30)]);

        Artisan::call('model:prune', ['--model' => [LabelListUndo::class]]);

        expect(LabelListUndo::query()->pluck('label_key')->all())->toBe(['fresh']);
    });

    it('goes with the account when it is deleted', function () {
        lv2Labelled($this->me, ['Clients']);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk();
        expect(LabelListUndo::query()->where('user_id', $this->me->id)->count())->toBe(1);

        app(AccountEraser::class)->erase($this->me->fresh());

        expect(LabelListUndo::query()->where('user_id', $this->me->id)->count())->toBe(0);
    });
});

describe('a label never crosses people or workspaces', function () {
    it('never brings back another person\'s deleted list, in the same workspace', function () {
        [$mate, $mateToken] = lv2Mate($this);
        lv2Everyone();
        $theirs = lv2Labelled($mate, ['Clients'], ['workspace_id' => $this->workspace->id]);
        $mine = lv2Labelled($this->me, []);
        $this->api($mateToken)->deleteJson('/api/lists/clients')->assertOk()->assertJsonPath('changed', 1);

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertStatus(410)->assertJson(['code' => 'restore_expired']);
        expect(lv2LabelsOf($theirs->id))->toBe([])->and(lv2LabelsOf($mine->id))->toBe([])
            ->and(LabelList::query()->count())->toBe(0)->and(LabelListUndo::query()->where('user_id', $mate->id)->count())->toBe(1);

        // It is still theirs to bring back.
        $this->api($mateToken)->postJson('/api/lists/clients/restore')->assertOk()->assertJsonPath('changed', 1);
        expect(lv2LabelsOf($theirs->id))->toBe(['Clients'])->and(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(0);
    });

    it('never brings back a list deleted in another workspace of the same person', function () {
        [$team, $teamToken] = lv2SecondWorkspace($this);
        lv2Everyone();
        $here = lv2Labelled($this->me, ['Clients']);
        $there = lv2Labelled($this->me, ['Clients'], ['workspace_id' => $team->id]);
        $this->api($this->token)->deleteJson('/api/lists/clients')->assertOk()->assertJsonPath('changed', 1);

        $this->api($teamToken)->postJson('/api/lists/clients/restore')->assertStatus(410);
        expect(lv2LabelsOf($there->id))->toBe(['Clients'])->and(lv2LabelsOf($here->id))->toBe([]);

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJsonPath('changed', 1);
        expect(lv2LabelsOf($here->id))->toBe(['Clients'])->and(lv2LabelsOf($there->id))->toBe(['Clients'])
            ->and(LabelList::query()->where('user_id', $this->me->id)->where('workspace_id', $team->id)->pluck('label_key')->all())->toBe(['clients']);
    });

    it('never labels another person\'s recording on a restore, whatever the kept row names', function () {
        [$mate] = lv2Mate($this);
        $mine = lv2Labelled($this->me, []);
        $theirs = lv2Labelled($mate, [], ['workspace_id' => $this->workspace->id]);
        $elsewhere = lv2Labelled(Fx::user(['name' => 'Omar Farooq', 'email' => 'omar.labels@example.test']), []);
        LabelListUndo::query()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->me->id, 'label_key' => 'clients', 'name' => 'Clients',
            'position' => 0, 'labels' => ['Clients' => [$mine->id, $theirs->id, $elsewhere->id]], 'restore_until' => now()->addSeconds(30)]);

        $this->api($this->token)->postJson('/api/lists/clients/restore')->assertOk()->assertJsonPath('changed', 1);

        expect(lv2LabelsOf($mine->id))->toBe(['Clients'])->and(lv2LabelsOf($theirs->id))->toBe([])->and(lv2LabelsOf($elsewhere->id))->toBe([]);
    });

    it('never deletes, renames or keeps an Undo of another person\'s list', function () {
        [$mate, $mateToken] = lv2Mate($this);
        lv2Everyone();
        $this->api($mateToken)->postJson('/api/lists', ['name' => 'Private'])->assertCreated();

        $this->api($this->token)->deleteJson('/api/lists/private')->assertNotFound()->assertJson(['code' => 'list_not_found']);
        $this->api($this->token)->patchJson('/api/lists/private', ['icon' => 'star'])->assertNotFound();

        expect(lv2Names($mate, $this->workspace->id))->toBe(['Private'])->and(LabelList::query()->where('user_id', $mate->id)->value('icon'))->toBeNull()
            ->and(LabelListUndo::query()->count())->toBe(0);
    });
});

describe('the default labels for accounts', function () {
    it('gives a new account the five at sign-up once labels_v2 is on for everyone, in the language it signed up in', function () {
        Mail::fake();
        $signUp = fn (string $email, ?string $language): User => app(SignUp::class)->create(['name' => 'New Person', 'email' => $email, 'password' => 'Long-password-1234'],
            emailVerified: true, via: 'code', acceptedTerms: true, language: $language);

        // On for the admin's lists only: nobody new gets them yet.
        $listed = $signUp('listed.labels@example.test', null);
        expect(LabelList::query()->where('user_id', $listed->id)->count())->toBe(0)->and($listed->fresh()->default_labels_at)->toBeNull();

        lv2Everyone();
        $english = $signUp('english.labels@example.test', 'en');
        $urdu = $signUp('urdu.labels@example.test', 'ur');

        expect(lv2Names($english, (int) $english->current_workspace_id))->toBe(['Urgent', 'Pending', 'In progress', 'Follow up', 'Done'])
            ->and(lv2Names($urdu, (int) $urdu->current_workspace_id))->toBe(['فوری', 'زیر التوا', 'جاری', 'فالو اپ', 'مکمل'])
            ->and(LabelList::query()->where('user_id', $urdu->id)->orderBy('position')->pluck('color')->all())->toBe(['#e15f56', '#b3820f', '#458cde', '#9159d6', '#2d9a63'])
            ->and($english->fresh()->default_labels_at)->not->toBeNull()
            // Made by the server, not by the person: not in their activity.
            ->and(AuditEvent::query()->where('event', 'list_created')->whereIn('user_id', [$english->id, $urdu->id])->count())->toBe(0);
    });

    it('makes no default labels where the person is a viewer, at sign-up or from the fill command', function () {
        lv2Everyone();
        $owner = Fx::user(['name' => 'Sana Malik', 'email' => 'sana.labels@example.test']);
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $invited = Fx::user(['name' => 'Omar Farooq', 'email' => 'omar.labels@example.test']);
        foreach ([$this->me, $invited] as $viewer) {
            app(Workspaces::class)->addMember($team, $viewer, WorkspaceRole::Viewer);
        }

        app(DefaultLabels::class)->atSignUp($invited);
        $this->artisan('echoledger:default-labels')->expectsOutput('Got the default labels: 2 people. Left as they are, with labels of their own: 0.')->assertSuccessful();

        expect(lv2Names($invited, (int) $invited->current_workspace_id))->toHaveCount(5)
            ->and(lv2Names($this->me, $this->workspace->id))->toHaveCount(5)
            ->and(lv2Names($owner, $team->id))->toHaveCount(5)
            ->and(LabelList::query()->where('workspace_id', $team->id)->whereIn('user_id', [$this->me->id, $invited->id])->count())->toBe(0);
    });

    it('refuses to run the fill command until labels_v2 is on for everyone, unless it is a dry run', function () {
        $this->artisan('echoledger:default-labels')->expectsOutputToContain('labels_v2 is not on for everyone')->assertFailed();
        $this->artisan('echoledger:default-labels', ['--dry-run' => true])
            ->expectsOutput('Would get the default labels: 1 person. Left as they are, with labels of their own: 0.')
            ->expectsOutput('Dry run: nothing was changed.')->assertSuccessful();

        expect(LabelList::query()->count())->toBe(0)->and($this->me->fresh()->default_labels_at)->toBeNull();
    });

    it('gives the five once to people with no labels at all, in every workspace of theirs and in their language, and leaves people with labels as they are', function () {
        lv2Everyone();
        [$team] = lv2SecondWorkspace($this);
        $sana = User::query()->where('email', 'sana.labels@example.test')->firstOrFail();
        Shell::remember($sana, 'app_language', 'ur');
        $listed = Fx::user(['name' => 'Listed Person', 'email' => 'listed.fill@example.test']);
        LabelList::query()->create(['workspace_id' => $listed->current_workspace_id, 'user_id' => $listed->id, 'label_key' => 'mine', 'name' => 'Mine', 'position' => 0]);
        $carrier = Fx::user(['name' => 'Carrier Person', 'email' => 'carrier.fill@example.test']);
        lv2Labelled($carrier, ['Own label']);
        $chipsOnly = Fx::user(['name' => 'Chips Person', 'email' => 'chips.fill@example.test']);
        lv2Labelled($chipsOnly, ['Important']);

        $this->artisan('echoledger:default-labels', ['--dry-run' => true])
            ->expectsOutput('Would get the default labels: 3 people. Left as they are, with labels of their own: 2.')->assertSuccessful();
        expect(LabelList::query()->whereIn('user_id', [$this->me->id, $sana->id, $chipsOnly->id])->count())->toBe(0);

        $this->artisan('echoledger:default-labels')->expectsOutput('Got the default labels: 3 people. Left as they are, with labels of their own: 2.')->assertSuccessful();

        expect(lv2Names($this->me, $this->workspace->id))->toBe(['Urgent', 'Pending', 'In progress', 'Follow up', 'Done'])
            ->and(lv2Names($this->me, $team->id))->toBe(['Urgent', 'Pending', 'In progress', 'Follow up', 'Done'])
            ->and(lv2Names($sana, $team->id))->toBe(['فوری', 'زیر التوا', 'جاری', 'فالو اپ', 'مکمل'])
            ->and(lv2Names($chipsOnly, (int) $chipsOnly->current_workspace_id))->toHaveCount(5)
            ->and(lv2Names($listed, (int) $listed->current_workspace_id))->toBe(['Mine'])
            ->and(LabelList::query()->where('user_id', $carrier->id)->count())->toBe(0)
            ->and(User::query()->whereNull('default_labels_at')->count())->toBe(0);

        // Once: a person who deleted them is not given them again.
        LabelList::query()->where('user_id', $this->me->id)->delete();
        $this->artisan('echoledger:default-labels')->expectsOutput('Got the default labels: 0 people. Left as they are, with labels of their own: 0.')->assertSuccessful();
        expect(LabelList::query()->where('user_id', $this->me->id)->count())->toBe(0);
    });
});
