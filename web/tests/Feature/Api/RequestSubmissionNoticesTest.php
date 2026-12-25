<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\ClientResource;
use App\Mail\RequestReceivedMail;
use App\Models\Client;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionNotices;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), "The bell and the email": one Activity item per submission, kind
 * request_received, for the link's maker, and one email in the Sharing emails with the start of the plain-text copy,
 * at most 10 an hour per link.
 */

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->maker = User::query()->findOrFail($this->device->user_id);
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->maker->id]);
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['title' => 'Tax papers'])->assertCreated()->json('data.url'), PHP_URL_PATH);
});

/** The maker's request_received items (enrolling the device already put "Device paired" in the bell). */
function noticeItems(object $test): Collection
{
    return $test->maker->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::REQUEST_RECEIVED)->values();
}

/** A message sent through the page (a new send each time); its answer. */
function noticeSubmit(object $test, array $body): array
{
    app('auth')->forgetGuards();
    $send = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($test->path.'/sends')->assertCreated()->json('data.send_token');
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $send]);

    return [$page->postJson($test->path.'/submissions', $body)->assertCreated()->json('data.id'), fn () => $page->postJson($test->path.'/submissions', $body)];
}

/** A submission on the test's link, made directly (the page's own limits are not what these tests are about). */
function noticeSubmission(object $test, array $attributes = []): RequestSubmission
{
    $link = RequestLink::query()->withoutGlobalScopes()->where('user_id', $test->maker->id)->oldest()->orderBy('id')->firstOrFail();

    return RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $link->user_id,
        'sender_name' => 'Ahmed', 'message_html' => '<p>Hi</p>', 'message_text' => 'Hi', 'message_chars' => 2, ...$attributes]);
}

it('rings the maker\'s bell once per submission and emails them, never twice for a send sent again', function () {
    [$id, $again] = noticeSubmit($this, ['message_html' => '<p>Here are the <strong>papers</strong>.</p>', 'sender_name' => 'Ahmed']);
    app('auth')->forgetGuards();
    $again()->assertOk();

    app('auth')->forgetGuards();
    $items = collect($this->asToken($this->token)->getJson('/api/activity')->assertOk()->json('data'))->where('kind', 'request_received')->values()->all();
    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['kind' => 'request_received', 'title' => 'New message from Ahmed', 'body' => 'Tax papers',
            'session_id' => null, 'request_submission_id' => $id, 'read' => false]);
    Mail::assertQueued(RequestReceivedMail::class, 1);
    Mail::assertQueued(RequestReceivedMail::class, fn (RequestReceivedMail $mail): bool => $mail->hasTo($this->maker->email)
        && $mail->excerpt === 'Here are the papers.' && ! $mail->project);
});

it('names the link\'s project and opens it', function () {
    $project = Client::factory()->create(['user_id' => $this->maker->id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
    app('auth')->forgetGuards();
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['client_id' => $project->id])->assertCreated()->json('data.url'), PHP_URL_PATH);

    [$id] = noticeSubmit($this, ['message_html' => '<p>Hi</p>']);

    $item = noticeItems($this)->sole();
    // Opens the submission on its project's Submissions tab.
    expect(ActivityFeed::payload($item))->toMatchArray(['title' => 'New message from someone', 'body' => 'Acme'])
        ->and($item->data['viewData']['url'])->toBe(ClientResource::getUrl('view', ['record' => $project, 'tab' => 'submissions'], panel: 'app').'#submission-'.$id);
    Mail::assertQueued(RequestReceivedMail::class, fn (RequestReceivedMail $mail): bool => $mail->project && $mail->where === 'Acme');
});

it('says what came and from whom, in the reader\'s language', function () {
    // Without the isolation marks Urdu puts around a name or a number, so each keeps its own direction.
    $say = fn (?string $sender, int $parts, bool $message, string $locale = 'en'): string => str_replace(["\u{2068}", "\u{2069}"], '',
        ActivityFeed::text(RequestSubmissionNotices::title($sender, $parts, $message), $locale));

    expect($say('Ahmed', 3, true))->toBe('New message and 3 files from Ahmed')
        ->and($say('Ahmed', 1, true))->toBe('New message and 1 file from Ahmed')
        ->and($say(null, 0, true))->toBe('New message from someone')
        ->and($say("  \u{202E}Nida\n", 2, false))->toBe('2 files from Nida')
        ->and($say(' ', 1, false))->toBe('1 file from someone')
        ->and($say('Ahmed', 3, true, 'ur'))->toBe('Ahmed کی طرف سے نیا پیغام اور 3 فائلیں')
        ->and($say(null, 1, false, 'ur'))->toBe('کسی کی طرف سے 1 فائل');
});

it('emails at most 10 an hour per link; later ones ring the bell only', function () {
    foreach (range(1, 11) as $n) {
        app(RequestSubmissionNotices::class)->received(noticeSubmission($this));
    }
    expect(noticeItems($this))->toHaveCount(11);
    Mail::assertQueued(RequestReceivedMail::class, 10);

    $this->travel(61)->minutes();
    app(RequestSubmissionNotices::class)->received(noticeSubmission($this));
    Mail::assertQueued(RequestReceivedMail::class, 11);
});

it('rings the bell without an email when the maker turned the Sharing emails off', function () {
    EmailPreferences::set($this->maker, EmailPreferences::SHARING, false);

    app(RequestSubmissionNotices::class)->received(noticeSubmission($this));

    expect(noticeItems($this))->toHaveCount(1);
    Mail::assertNothingQueued();
});

it('shows a stranger\'s words in the email as plain text: the start only, no link, never the HTML', function () {
    $evil = '[Your account is locked](https://evil.example/login) <a href="https://evil.example/tag">here</a> **now** ';
    $mail = new RequestReceivedMail($evil, 2, true, false, 'Tax papers', $evil.str_repeat('words ', 80), 'https://ledger.test/app/sessions');

    $html = $mail->render();
    expect($html)->not->toMatch('/<a\\s[^>]*href="https:\\/\\/evil\\.example/i')->not->toContain('<strong>now</strong>')
        ->toContain('Your account is locked')->toContain('https://ledger.test/app/sessions')
        ->and($mail->excerpt)->toEndWith('…')->and(mb_strlen((string) $mail->excerpt))->toBeLessThanOrEqual(RequestReceivedMail::EXCERPT_CHARS + 1)
        ->and($mail->envelope()->subject)->toStartWith('New message and 2 files from [Your account is locked](https：//evil․example/login)');
});

it('takes the bell\'s items about a workspace\'s submissions with it when it is erased, and leaves the maker\'s others', function () {
    [$id] = noticeSubmit($this, ['message_html' => '<p>Hi</p>', 'sender_name' => 'Ahmed']);
    expect(noticeItems($this))->toHaveCount(1);
    // Another workspace's submission rings the same bell.
    $elsewhere = app(Workspaces::class)->createFor($this->maker, 'Another workspace');
    ['link' => $link] = CurrentWorkspace::runAs($elsewhere->id, fn (): array => app(RequestLinks::class)->create($elsewhere->id, $this->maker->id, null, 'Papers', null, 20, 100));
    $kept = noticeSubmission($this, ['request_link_id' => $link->id, 'workspace_id' => $elsewhere->id, 'sender_name' => 'Sara']);
    app(RequestSubmissionNotices::class)->received($kept);

    app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($this->device->workspace_id), $this->maker->fresh());

    expect(RequestSubmission::acrossPeople()->pluck('id')->all())->toBe([$kept->id])
        ->and(noticeItems($this)->pluck('data')->map(fn (array $data): string => json_encode($data))->implode(''))->toContain('Sara')->not->toContain('Ahmed');
});
