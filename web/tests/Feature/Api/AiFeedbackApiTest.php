<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\AiFeedback;
use App\Services\Accounts\AccountEraser;
use App\Services\Feedback\AiFeedbacks;
use App\Services\Workspaces\Workspaces;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| PR-H08: POST /api/v1/ai-feedback, a thumbs up or down on an AI answer or a report of a bad one, from the apps.
| 201 {id}; 422 on bad input; 30 a minute per person; the row is the token's person's, its text encrypted at rest; it
| goes after 90 days and with its person.
*/

uses(ApiClient::class);

beforeEach(function () {
    $this->person = Fx::user(['email' => 'sana@example.test']);
    $this->token = Fx::token(Fx::device($this->person));
});

it('keeps a report with its reason, note and the answer\'s text, and answers 201 with its id', function () {
    $response = $this->api($this->token)->postJson('/api/v1/ai-feedback', [
        'surface' => 'live_assist', 'rating' => 'down', 'reason' => 'harmful', 'note' => '  It told me to lie.  ',
        'answer_excerpt' => 'Say you have five years of experience.', 'client' => 'desktop',
    ])->assertCreated();

    expect(array_keys($response->json()))->toBe(['id']);
    $row = AiFeedback::query()->findOrFail($response->json('id'));
    expect($row->user_id)->toBe($this->person->id)
        ->and([$row->surface, $row->rating, $row->reason, $row->client])->toBe(['live_assist', 'down', 'harmful', 'desktop'])
        ->and($row->note)->toBe('It told me to lie.')
        ->and($row->answer_excerpt)->toBe('Say you have five years of experience.')
        ->and($row->reviewed_at)->toBeNull();
    // The note and the answer are never stored as plain text. Whole phrases: a short word can turn up in encrypted
    // text by chance, a space never does.
    $raw = DB::table('ai_feedback')->where('id', $row->id)->first();
    expect($raw->note)->not->toContain('told me to lie')->and($raw->answer_excerpt)->not->toContain('five years of experience');
});

it('never keeps the answer\'s text with a thumbs up alone', function () {
    $id = $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android', 'answer_excerpt' => 'A fine answer.'])
        ->assertCreated()->json('id');
    $down = $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'down', 'client' => 'android', 'answer_excerpt' => 'A poor answer.'])
        ->assertCreated()->json('id');

    expect(AiFeedback::query()->findOrFail($id)->answer_excerpt)->toBeNull()
        ->and(AiFeedback::query()->findOrFail($down)->answer_excerpt)->toBe('A poor answer.');
});

it('takes a rating alone, and a report alone', function () {
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertCreated();
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'practice', 'reason' => 'other', 'client' => 'web', 'rating' => null])->assertCreated();

    expect(AiFeedback::query()->where('user_id', $this->person->id)->orderBy('id')->get(['rating', 'reason'])->toArray())
        ->toEqualCanonicalizing([['rating' => 'up', 'reason' => null], ['rating' => null, 'reason' => 'other']]);
});

it('refuses bad input with 422', function (array $body, string $field) {
    $this->api($this->token)->postJson('/api/v1/ai-feedback', $body)->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
    expect(AiFeedback::query()->count())->toBe(0);
})->with([
    'no surface' => [['rating' => 'up', 'client' => 'android'], 'surface'],
    'an unknown surface' => [['surface' => 'library', 'rating' => 'up', 'client' => 'android'], 'surface'],
    'no client' => [['surface' => 'ask', 'rating' => 'up'], 'client'],
    'an unknown client' => [['surface' => 'ask', 'rating' => 'up', 'client' => 'ios'], 'client'],
    'an unknown rating' => [['surface' => 'ask', 'rating' => 'meh', 'client' => 'android'], 'rating'],
    'an unknown reason' => [['surface' => 'ask', 'reason' => 'boring', 'client' => 'android'], 'reason'],
    'neither a rating nor a reason' => [['surface' => 'ask', 'client' => 'android', 'note' => 'Hmm'], 'rating'],
    'a note over 500 characters' => [['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android', 'note' => str_repeat('a', 501)], 'note'],
    'an excerpt over 2000 characters' => [['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android', 'answer_excerpt' => str_repeat('a', 2001)], 'answer_excerpt'],
    'a note that is not text' => [['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android', 'note' => ['a']], 'note'],
]);

it('counts 500 Urdu letters as 500 characters', function () {
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android', 'note' => str_repeat('غ', 500)])->assertCreated();
});

it('needs a device token', function () {
    $this->api()->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertUnauthorized();
});

it('allows 30 a minute per person, across their devices', function () {
    $other = Fx::token(Fx::device($this->person));
    foreach (range(1, 30) as $i) {
        $this->api($i % 2 === 0 ? $this->token : $other)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertCreated();
    }
    $this->api($other)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertTooManyRequests();
    // Someone else is not slowed down.
    $this->api(Fx::token(Fx::device(Fx::user())))->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertCreated();
    $this->travel(61)->seconds();
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertCreated();
});

it('is open to a viewer of a team too', function () {
    $owner = Fx::user();
    $viewer = Fx::user();
    app(Workspaces::class)->addMember($owner->currentWorkspace, $viewer, WorkspaceRole::Viewer);
    $viewer->forceFill(['current_workspace_id' => $owner->current_workspace_id])->save();

    $this->api(Fx::token(Fx::device($viewer->fresh())))->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'offensive', 'client' => 'android'])->assertCreated();
});

it('forgets ratings and reports after 90 days', function () {
    $old = app(AiFeedbacks::class)->record($this->person, ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android']);
    $this->travel(AiFeedback::KEEP_DAYS - 1)->days();
    $recent = app(AiFeedbacks::class)->record($this->person, ['surface' => 'ask', 'rating' => 'up', 'client' => 'android']);
    $this->travel(2)->days();

    $this->artisan('model:prune', ['--model' => [AiFeedback::class]])->assertSuccessful();

    expect(AiFeedback::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(AiFeedback::query()->whereKey($recent->id)->exists())->toBeTrue();
});

it('goes with its person when the account is erased, and only theirs', function () {
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android'])->assertCreated();
    $other = Fx::user();
    $this->api(Fx::token(Fx::device($other)))->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android'])->assertCreated();

    app(AccountEraser::class)->erase($this->person);

    expect(AiFeedback::query()->where('user_id', $this->person->id)->exists())->toBeFalse()
        ->and(AiFeedback::query()->where('user_id', $other->id)->count())->toBe(1);
});

it('schedules the prune of this model on its own line', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e): bool => str_contains((string) $e->command, 'model:prune') && str_contains((string) $e->command, 'AiFeedback'));
    expect($events)->toHaveCount(1);
});

it('says in the Privacy Policy that a reported answer is kept 90 days for review', function () {
    $this->get('/privacy')->assertOk()->assertSee('Answers you rate or report')
        ->assertSee('so our staff can review it')->assertSee('never to train an AI model')->assertSee('deleted after 90 days');
});

it('trims the note and the answer before their length is checked', function () {
    $note = str_repeat('a', 500);
    $answer = str_repeat('b', 2000);
    $id = $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android',
        'note' => "\n  \u{00A0}\u{200B}{$note}\u{00A0}\u{200B} \n", 'answer_excerpt' => "\u{200B}\t{$answer}\u{FEFF}\u{200B}\n"])->assertCreated()->json('id');

    $row = AiFeedback::query()->findOrFail($id);
    expect($row->note)->toBe($note)->and($row->answer_excerpt)->toBe($answer);
    // Over the limit once trimmed is still too long.
    $this->api($this->token)->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'reason' => 'wrong', 'client' => 'android', 'note' => " {$note}a "])
        ->assertStatus(422)->assertJsonValidationErrors(['note']);
});
