<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Enums\WorkspaceRole;
use App\Models\AppFeedback;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| PR-H09: POST /api/v1/feedback, "Send feedback" from the apps. 201 {id}; 422 on bad input; 10 an hour per person,
| across their devices and the console (429 too_many_attempts with Retry-After). The row is the token's person's, with
| the device's platform, the app version, the kind and the words (encrypted at rest). The audit log keeps that feedback
| was sent, never its words.
*/

uses(ApiClient::class);

beforeEach(function () {
    $this->person = Fx::user(['email' => 'sana@example.test']);
    $this->device = Fx::device($this->person, ['platform' => DevicePlatform::Android, 'app_version' => '2.2.0']);
    $this->token = Fx::token($this->device);
});

it('keeps feedback with its kind, the device\'s platform and the app version, and answers 201 with its id', function () {
    $response = $this->api($this->token)->postJson('/api/v1/feedback', [
        'message' => "  The Library's search could find words in notes too.  ", 'kind' => 'idea', 'app_version' => '2.2.1',
    ])->assertCreated();

    expect(array_keys($response->json()))->toBe(['id']);
    $row = AppFeedback::query()->findOrFail($response->json('id'));
    expect($row->user_id)->toBe($this->person->id)
        ->and($row->workspace_id)->toBe($this->device->workspace_id)
        ->and($row->device_id)->toBe($this->device->id)
        ->and([$row->platform, $row->app_version, $row->kind])->toBe(['android', '2.2.1', 'idea'])
        ->and($row->message)->toBe("The Library's search could find words in notes too.")
        ->and($row->read_at)->toBeNull();
    // The words are never stored as plain text.
    expect((string) DB::table('app_feedback')->where('id', $row->id)->value('message'))->not->toContain('search');
});

it('takes "other" when no kind is sent, and the device\'s own app version when none is sent', function () {
    $id = $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'Thank you.'])->assertCreated()->json('id');

    $row = AppFeedback::query()->findOrFail($id);
    expect([$row->kind, $row->app_version, $row->platform])->toBe(['other', '2.2.0', 'android']);
});

it('records that feedback was sent in the audit log, never its words', function () {
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'My secret plan is great.', 'kind' => 'problem'])->assertCreated();

    $event = AuditEvent::query()->where('event', 'feedback_sent')->sole();
    expect($event->user_id)->toBe($this->person->id)
        ->and(json_encode($event->toArray()))->not->toContain('secret');
});

it('refuses bad input with 422', function (array $body, string $field) {
    $this->api($this->token)->postJson('/api/v1/feedback', $body)->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
    expect(AppFeedback::query()->count())->toBe(0);
})->with([
    'no message' => [['kind' => 'idea'], 'message'],
    'only spaces' => [['message' => "   \n  "], 'message'],
    'a message over 2000 characters' => [['message' => str_repeat('a', 2001)], 'message'],
    'a message that is not text' => [['message' => ['a']], 'message'],
    'an unknown kind' => [['message' => 'Hi', 'kind' => 'praise'], 'kind'],
    'an app version over 40 characters' => [['message' => 'Hi', 'app_version' => str_repeat('1', 41)], 'app_version'],
]);

it('counts 2000 Urdu letters as 2000 characters', function () {
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => str_repeat('غ', 2000)])->assertCreated();
});

it('needs a device token with sessions:write', function () {
    $this->api()->postJson('/api/v1/feedback', ['message' => 'Hi'])->assertUnauthorized();
    $this->api(Fx::token($this->device, ['config:read']))->postJson('/api/v1/feedback', ['message' => 'Hi'])->assertForbidden();
});

it('allows 10 an hour per person, across their devices, then 429 too_many_attempts with Retry-After', function () {
    $other = Fx::token(Fx::device($this->person, ['platform' => DevicePlatform::Windows]));
    foreach (range(1, 10) as $i) {
        $this->api($i % 2 === 0 ? $this->token : $other)->postJson('/api/v1/feedback', ['message' => "Note {$i}"])->assertCreated();
    }
    $refused = $this->api($other)->postJson('/api/v1/feedback', ['message' => 'One more'])->assertStatus(429)
        ->assertJsonPath('code', 'too_many_attempts');
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600)
        ->and(AppFeedback::query()->count())->toBe(10);
    // Someone else is not slowed down.
    $this->api(Fx::token(Fx::device(Fx::user())))->postJson('/api/v1/feedback', ['message' => 'Hello'])->assertCreated();
    $this->travel(61)->minutes();
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'Later'])->assertCreated();
});

it('is open to a viewer of a team too', function () {
    $owner = Fx::user();
    $viewer = Fx::user();
    app(Workspaces::class)->addMember($owner->currentWorkspace, $viewer, WorkspaceRole::Viewer);
    $viewer->forceFill(['current_workspace_id' => $owner->current_workspace_id])->save();

    $this->api(Fx::token(Fx::device($viewer->fresh())))->postJson('/api/v1/feedback', ['message' => 'Works well.'])->assertCreated();
});

it('goes with its person', function () {
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'Bye'])->assertCreated();
    $this->person->delete();

    expect(AppFeedback::query()->count())->toBe(0);
});

it('goes when the account is erased, before the person row does, and only theirs', function () {
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'Mine'])->assertCreated();
    $other = Fx::user();
    $this->api(Fx::token(Fx::device($other)))->postJson('/api/v1/feedback', ['message' => 'Theirs'])->assertCreated();

    // The eraser removes it itself, not only the foreign key when the person row goes last.
    $leftWhenPersonGoes = null;
    User::deleting(function (User $user) use (&$leftWhenPersonGoes): void {
        $leftWhenPersonGoes = AppFeedback::query()->where('user_id', $user->id)->count();
    });

    app(AccountEraser::class)->erase($this->person);

    expect($leftWhenPersonGoes)->toBe(0)
        ->and(AppFeedback::query()->where('user_id', $this->person->id)->exists())->toBeFalse()
        ->and(AppFeedback::query()->where('user_id', $other->id)->count())->toBe(1);
});
