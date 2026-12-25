<?php

declare(strict_types=1);

use App\Http\Middleware\LimitRequestSends;
use App\Jobs\FileRequestSubmissionJob;
use App\Models\Plan;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSends;
use App\Stt\Audio\AudioPrep;
use App\Stt\Support\WavFile;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), POST /r/{token}/submissions: the message, cleaned and counted
 * against the link's limit, and the finished uploads of one send, sent together as one submission. A retry with the
 * same uploads is the first answer again; anything else on that send is 409 already_sent.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['message_max_chars' => 1000])->assertCreated()->json('data.url'), PHP_URL_PATH);
    $this->sendToken = submitNewSend($this);
});

function submitNewSend(object $test): string
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($test->path.'/sends')->assertCreated()->json('data.send_token');
}

function submitPost(object $test, array $body, ?string $sendToken = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $sendToken ?? $test->sendToken])->postJson($test->path.'/submissions', $body);
}

/** A whole file through the page with the send's token; its upload id once finished. */
function submitUpload(object $test, string $bytes, string $name, array $extra = [], bool $finish = true): string
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $test->sendToken]);
    $start = $page->postJson($test->path.'/files', ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), ...$extra])->assertCreated();
    if ($finish) {
        foreach ($start->json('missing_chunks') as $index) {
            $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));
            $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $test->sendToken], $chunk)->assertOk();
        }
        $page->postJson($test->path.'/files/'.$start->json('upload_id').'/complete')->assertOk();
    }

    return (string) $start->json('upload_id');
}

it('takes a message alone: cleaned, counted and answered with the maker\'s name', function () {
    $answer = submitPost($this, ['message_html' => '<p>Here are the <strong>invoices</strong>.</p><script>alert(1)</script>', 'sender_name' => '  Ahmed '])
        ->assertCreated()->assertJsonPath('data.files', 0)->assertJsonPath('data.voice_notes', 0)
        ->assertJsonPath('data.owner_name', User::query()->findOrFail($this->device->user_id)->name);

    $submission = RequestSubmission::acrossPeople()->sole();
    expect($submission->id)->toBe($answer->json('data.id'))
        ->and($submission->message_html)->toBe('<p>Here are the <strong>invoices</strong>.</p>')
        ->and($submission->message_text)->toBe('Here are the invoices.')->and($submission->message_chars)->toBe(22)
        ->and($submission->sender_name)->toBe('Ahmed')->and($submission->sender_email)->toBeNull()
        ->and($submission->user_id)->toBe($this->device->user_id)
        ->and(RequestLink::acrossPeople()->sole()->submissions)->toBe(1);
    // A stranger's words are kept encrypted.
    expect((string) DB::table('request_submissions')->value('message_text'))->not->toContain('invoices');
});

it('sends the finished uploads of its send with the message, counted by part', function () {
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $note = submitUpload($this, WavFile::header(1, 16000, 16, 300_000).random_bytes(300_000), 'note.wav', ['part' => 'voice_note']);
    $doc = submitUpload($this, 'Scope of work', 'scope.txt');

    submitPost($this, ['message_html' => '<p>Both</p>', 'upload_ids' => [$doc, $note]])
        ->assertCreated()->assertJsonPath('data.files', 2)->assertJsonPath('data.voice_notes', 1);

    $submission = RequestSubmission::acrossPeople()->sole();
    expect($submission->only(['voice_notes', 'recordings', 'screenshots', 'files']))->toBe(['voice_notes' => 1, 'recordings' => 0, 'screenshots' => 0, 'files' => 1])
        ->and(RequestUpload::query()->pluck('request_submission_id')->unique()->all())->toBe([$submission->id])
        ->and(RequestLink::acrossPeople()->sole()->received)->toBe(2);
});

it('names the uploads that are not finished uploads of this send', function () {
    $earlier = submitUpload($this, 'Scope of work', 'scope.txt');
    $coming = submitUpload($this, 'Still coming', 'coming.txt', finish: false);
    $this->sendToken = submitNewSend($this);
    $ready = submitUpload($this, 'This send', 'this.txt');
    $notReady = [$earlier, $coming, '01JFNOTANUPLOAD0000000000'];
    sort($notReady);

    submitPost($this, ['upload_ids' => [$ready, ...$notReady]])->assertStatus(422)
        ->assertJsonPath('code', 'uploads_not_ready')->assertJsonPath('upload_ids', $notReady);
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);

    submitPost($this, ['upload_ids' => [$ready]])->assertCreated()->assertJsonPath('data.files', 1);
});

it('refuses nothing to send, a message past the link\'s limit and HTML too large to read', function () {
    submitPost($this, ['message_html' => '<p>  </p><p></p>'])->assertStatus(422)->assertJsonPath('code', 'empty_submission');
    submitPost($this, [])->assertStatus(422)->assertJsonPath('code', 'empty_submission');
    submitPost($this, ['message_html' => '<p>'.str_repeat('a', 1001).'</p>'])->assertStatus(422)
        ->assertJsonPath('code', 'message_too_long')->assertJsonPath('limit', 1000)->assertJsonPath('length', 1001);
    submitPost($this, ['message_html' => str_repeat('<b>', 10_001)])->assertStatus(422)
        ->assertJsonPath('code', 'message_too_long')->assertJsonPath('limit', 1000);
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);

    submitPost($this, ['message_html' => '<p>'.str_repeat('a', 1000).'</p>'])->assertCreated();
});

it('keeps a message only as large as its characters allow: markup past that is message_too_long, and at it is kept and shown as it was', function () {
    // 1,000 characters may take 206,000 bytes. A span of a size and a colour with nothing in it is all markup: no character counts it.
    $span = '<span data-size="small" data-color="purple"></span>';
    $spans = intdiv(6 * 1000 + 200_000 - strlen('<p>x</p>'), strlen($span));
    expect($spans)->toBeLessThan(RequestMessage::MAX_ELEMENTS - 1);

    submitPost($this, ['message_html' => '<p>x'.str_repeat($span, $spans + 1).'</p>'])->assertStatus(422)
        ->assertJsonPath('code', 'message_too_long')->assertJsonPath('limit', 1000)->assertJsonPath('length', 1);
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);

    submitPost($this, ['message_html' => $kept = '<p>x'.str_repeat($span, $spans).'</p>'])->assertCreated();
    $stored = (string) RequestSubmission::acrossPeople()->sole()->message_html;
    expect($stored)->toBe($kept)->and(app(RequestMessage::class)->shown($stored))->toBe($stored);
});

it('keeps white space as it is counted: a run of it is one space, whatever the page sent', function () {
    submitPost($this, ['message_html' => '<p>a'.str_repeat(' ', 880_000)."b</p>\n\n<p>c\td</p>"])->assertCreated();
    expect(RequestSubmission::acrossPeople()->sole())->message_html->toBe('<p>a b</p> <p>c d</p>')->message_chars->toBe(7);
});

it('keeps no more elements than a stored message may have once cleaned: past it is message_too_long, and at it is kept and shown as it was', function () {
    RequestLink::acrossPeople()->update(['message_max_chars' => 50_000]);
    // Each cell is read into a table body and a row of its own: three elements for every one the page sent.
    $cells = intdiv(RequestMessage::MAX_STORED_ELEMENTS - 1, 3);
    expect(app(RequestMessage::class)->fits('<table>'.str_repeat('<td>a</tbody>', $cells + 1)))->toBeTrue();
    submitPost($this, ['message_html' => '<table>'.str_repeat('<td>a</tbody>', $cells + 1)])->assertStatus(422)
        ->assertJsonPath('code', 'message_too_long')->assertJsonPath('limit', 50_000);
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);

    submitPost($this, ['message_html' => '<table>'.str_repeat('<td>a</tbody>', $cells)])->assertCreated();
    $stored = (string) RequestSubmission::acrossPeople()->sole()->message_html;
    expect(substr_count($stored, '<tbody><tr><td>a</td></tr></tbody>'))->toBe($cells)
        ->and(app(RequestMessage::class)->shown($stored))->toBe($stored);

    // The most elements a page may send, each made twice by cleaning (a paragraph's end tag), still fit.
    submitPost($this, ['message_html' => str_repeat('<p>a', RequestMessage::MAX_ELEMENTS)], submitNewSend($this))->assertCreated();
    expect(RequestSubmission::acrossPeople()->count())->toBe(2);
});

it('asks for the sender\'s name and email when the link says so, and checks them', function () {
    RequestLink::acrossPeople()->sole()->update(['name_required' => true, 'email_required' => true]);

    submitPost($this, ['message_html' => '<p>Hi</p>', 'sender_name' => ' '])->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.sender_name.0', 'Add your name.')->assertJsonPath('errors.sender_email.0', 'Add your email address.');
    submitPost($this, ['message_html' => '<p>Hi</p>', 'sender_name' => str_repeat('a', 121), 'sender_email' => 'not an address'])->assertStatus(422)
        ->assertJsonValidationErrors(['sender_name', 'sender_email']);
    submitPost($this, ['message_html' => '<p>Hi</p>', 'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.com'])->assertCreated();
    expect(RequestSubmission::acrossPeople()->sole()->sender_email)->toBe('ahmed@example.com');
});

it('answers a retry of the same send with the first submission, and anything else on it with 409', function () {
    $doc = submitUpload($this, 'Scope of work', 'scope.txt');
    $first = submitPost($this, ['message_html' => '<p>Once</p>', 'upload_ids' => [$doc]])->assertCreated();

    // Sent again once its filing is long done, nothing is filed again: a part its maker moved back stays where it is.
    $this->travel(2)->hours();
    submitPost($this, ['message_html' => '<p>Once</p>', 'upload_ids' => [$doc]])->assertOk()->assertJsonPath('data.id', $first->json('data.id'))
        ->assertJsonPath('data.files', 1);
    Queue::assertPushed(FileRequestSubmissionJob::class, 1);
    submitPost($this, ['message_html' => '<p>Twice</p>'])->assertStatus(409)->assertJsonPath('code', 'already_sent');
    expect(RequestSubmission::acrossPeople()->count())->toBe(1)->and(RequestLink::acrossPeople()->sole()->submissions)->toBe(1);

    $this->sendToken = submitNewSend($this);
    submitPost($this, ['message_html' => '<p>Send more</p>'])->assertCreated();
    expect(RequestLink::acrossPeople()->sole()->submissions)->toBe(2);
});

it('takes no more files on a send once it made its submission, and still answers its retry', function () {
    $sent = submitUpload($this, 'Scope of work', 'scope.txt');
    $waiting = submitUpload($this, 'Invoice', 'invoice.txt', finish: false);
    submitPost($this, ['upload_ids' => [$sent]])->assertCreated();

    // A new file, a chunk or a finish on that send: "Send more" starts a new send.
    app('auth')->forgetGuards();
    $page = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $this->sendToken]);
    $page->postJson($this->path.'/files', ['name' => 'more.txt', 'size' => 4, 'sha256' => hash('sha256', 'more')])
        ->assertStatus(409)->assertJsonPath('code', 'already_sent');
    $this->call('POST', $this->path.'/files/'.$waiting.'/chunks/0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', 'Invoice'), 'HTTP_SEND_TOKEN' => $this->sendToken], 'Invoice')
        ->assertStatus(409)->assertJsonPath('code', 'already_sent');
    $page->postJson($this->path.'/files/'.$waiting.'/complete')->assertStatus(409)->assertJsonPath('code', 'already_sent');
    expect(RequestUpload::query()->count())->toBe(2)->and(RequestUpload::query()->findOrFail($waiting)->received_chunks)->toBe([]);

    submitPost($this, ['upload_ids' => [$sent]])->assertOk();
    $this->sendToken = submitNewSend($this);
    submitUpload($this, 'more', 'more.txt');
});

it('takes messages only while their maker\'s storage has room for them, with the messages kept before', function () {
    Plan::personal()->update(['storage_bytes' => 10]);
    $message = ['message_html' => '<p>Here are the invoices for March.</p>'];
    submitPost($this, $message)->assertStatus(507)
        ->assertJsonPath('code', 'storage_full')->assertJsonPath('message', 'This link cannot take messages right now.');
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);

    Plan::personal()->update(['storage_bytes' => 1000]);
    submitPost($this, $message)->assertCreated();
    // As stored (encrypted): room for one more as large, so the third does not fit with the two kept.
    $bytes = (int) DB::table('request_submissions')->selectRaw('LENGTH(message_html) + LENGTH(message_text) AS bytes')->value('bytes');
    Plan::personal()->update(['storage_bytes' => 2 * $bytes + 10]);
    $this->sendToken = submitNewSend($this);
    submitPost($this, $message)->assertCreated();
    $this->sendToken = submitNewSend($this);
    submitPost($this, $message)->assertStatus(507)->assertJsonPath('code', 'storage_full');
    expect(RequestSubmission::acrossPeople()->count())->toBe(2);
});

it('reads and cleans a message before it locks anything', function () {
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });
    submitPost($this, ['message_html' => '<p>'.str_repeat('x', 1001).'</p>'])->assertUnprocessable()->assertJsonPath('code', 'message_too_long');

    expect($begun)->toBe(0);
});

it('needs the flag and the send token', function () {
    submitPost($this, ['message_html' => '<p>Hi</p>'], 'not-a-send-token')->assertForbidden()->assertJsonPath('code', 'send_token_invalid');

    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    submitPost($this, ['message_html' => '<p>Hi</p>'])->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(RequestSubmission::acrossPeople()->count())->toBe(0);
});

it('takes 10 messages an hour on one link from one network, counted apart from the 10 sends it may start', function () {
    // The send of beforeEach was the first of the hour.
    $sends = [$this->sendToken, ...array_map(fn (): string => submitNewSend($this), range(2, LimitRequestSends::LINK))];
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1']);
    $sends[] = submitNewSend($this);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    foreach (array_slice($sends, 0, LimitRequestSends::LINK) as $n => $send) {
        submitPost($this, ['message_html' => "<p>Message {$n}</p>"], $send)->assertCreated();
    }
    $refused = submitPost($this, ['message_html' => '<p>One more</p>'], $sends[10])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(LimitRequestSends::SECONDS);
    // Another network still sends on the same link, and this one again an hour later.
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1']);
    submitPost($this, ['message_html' => '<p>One more</p>'], $sends[10])->assertCreated();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->travel(LimitRequestSends::SECONDS + 1)->seconds();
    submitPost($this, ['message_html' => '<p>Later</p>'], submitNewSend($this))->assertCreated();
});

it('takes 60 messages an hour from one network over all links, an IPv6 network by its /64', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:1::5']);
    $first = submitNewSend($this);
    $second = submitNewSend($this);
    RateLimiter::increment('request-send:2001:db8:7:1::/64', LimitRequestSends::SECONDS, LimitRequestSends::NETWORK - 1);

    submitPost($this, ['message_html' => '<p>The sixtieth</p>'], $first)->assertCreated();
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:1:ffff::6']);
    submitPost($this, ['message_html' => '<p>One more</p>'], $second)->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:2::5']);
    submitPost($this, ['message_html' => '<p>One more</p>'], $second)->assertCreated();
});

it('does not count a message refused for its form or its room, nor one sent again; a wrong send token counts', function () {
    submitPost($this, ['message_html' => '<p>Once</p>'])->assertCreated();
    foreach (range(1, 12) as $ignored) {
        submitPost($this, ['message_html' => '<p>'.str_repeat('x', 1001).'</p>'])->assertStatus(422)->assertJsonPath('code', 'message_too_long');
        submitPost($this, ['message_html' => '<p>Hi</p>', 'sender_email' => 'not an address'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        submitPost($this, ['message_html' => '<p>Once</p>'])->assertOk();
    }
    $kept = Plan::personal()->storage_bytes;
    Plan::personal()->update(['storage_bytes' => 10]);
    $this->sendToken = submitNewSend($this);
    foreach (range(1, 12) as $ignored) {
        submitPost($this, ['message_html' => '<p>No room</p>'])->assertStatus(507);
    }
    Plan::personal()->update(['storage_bytes' => $kept]);
    submitPost($this, ['message_html' => '<p>The second</p>'])->assertCreated();

    // Two messages so far, so eight wrong tokens use up the hour.
    foreach (range(1, 8) as $ignored) {
        submitPost($this, ['message_html' => '<p>Hi</p>'], 'not-a-send-token')->assertForbidden();
    }
    submitPost($this, ['message_html' => '<p>The third</p>'], submitNewSend($this))->assertStatus(429);
});

it('counts a start whose anti-bot check did not pass', function () {
    app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAA-site');
    app(CredentialVault::class)->put('turnstile', 'secret_key', '0x4AAAA-secret');
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);
    app('auth')->forgetGuards();
    $page = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => '']);

    foreach (range(2, LimitRequestSends::LINK) as $ignored) {
        $page->postJson($this->path.'/sends', ['turnstile' => 'wrong'])->assertStatus(422)->assertJsonPath('code', 'turnstile_failed');
    }
    $page->postJson($this->path.'/sends', ['turnstile' => 'wrong'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

it('reads at most 60 refused messages an hour from one network', function () {
    RateLimiter::increment('request-uncounted:127.0.0.1', LimitRequestSends::SECONDS, LimitRequestSends::UNCOUNTED - 1);

    submitPost($this, ['message_html' => '<p>'.str_repeat('x', 1001).'</p>'])->assertStatus(422);
    submitPost($this, ['message_html' => '<p>'.str_repeat('x', 1001).'</p>'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1']);
    submitPost($this, ['message_html' => '<p>Hi</p>'])->assertCreated();
});

it('reads the same message sent again at most 60 times an hour from one network', function () {
    submitPost($this, ['message_html' => '<p>Once</p>'])->assertCreated();
    foreach (range(1, LimitRequestSends::UNCOUNTED) as $ignored) {
        submitPost($this, ['message_html' => '<p>Once</p>'])->assertOk();
    }
    submitPost($this, ['message_html' => '<p>Once</p>'])->assertStatus(429)->assertHeader('Retry-After');
    expect(RequestSubmission::acrossPeople()->count())->toBe(1);
});

it('takes 100 submissions a day on a link, counting only those it made', function () {
    // Refused calls from many addresses never use the link's day.
    foreach (range(1, 120) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.'.intdiv($i, 250).'.'.($i % 250 + 1)]);
        submitPost($this, [], 'not-a-send-token')->assertForbidden();
    }
    $link = RequestLink::acrossPeople()->sole();
    foreach (range(1, 99) as $i) {
        RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $link->user_id, 'message_chars' => 1]);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.1']);
    submitPost($this, ['message_html' => '<p>The hundredth</p>'])->assertCreated();

    $this->sendToken = submitNewSend($this);
    submitPost($this, ['message_html' => '<p>One more</p>'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $this->travel(1)->days();
    $this->travel(1)->minutes();
    $this->sendToken = submitNewSend($this);
    submitPost($this, ['message_html' => '<p>Tomorrow</p>'])->assertCreated();
});

it('bounds what it keeps: link addresses and markup the count leaves out', function () {
    $words = str_repeat('a', 990);
    submitPost($this, ['message_html' => '<p><a href="https://example.com/'.str_repeat('x', 15_000).'">'.$words.'</a></p>'])->assertStatus(422)
        ->assertJsonPath('code', 'message_too_long')->assertJsonPath('length', 990);
    submitPost($this, ['message_html' => '<p><a href="https://example.com/'.str_repeat('x', 500).'">'.$words.'</a></p>'])->assertCreated();
});

it('keeps counting a sent voice note in the maker\'s recordings a day until it is filed', function () {
    $plan = Plan::query()->create(['key' => 'submit-one-a-day', 'name' => 'One a day', 'badge' => 'ONE', 'color' => '#7c3aed', 'on_offer' => true,
        'sort_order' => 0, 'features' => array_fill_keys(Plan::FEATURES, true), 'uploads_per_day' => 1]);
    Workspace::query()->findOrFail($this->device->workspace_id)->forceFill(['plan_id' => $plan->id])->save();
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $note = submitUpload($this, WavFile::header(1, 16000, 16, 300_000).random_bytes(300_000), 'note.wav', ['part' => 'voice_note']);
    submitPost($this, ['upload_ids' => [$note]])->assertCreated();

    $this->sendToken = submitNewSend($this);
    $bytes = WavFile::header(1, 16000, 16, 200_000).random_bytes(200_000);
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $this->sendToken])
        ->postJson($this->path.'/files', ['name' => 'again.wav', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'part' => 'voice_note'])
        ->assertForbidden()->assertJsonPath('limit', 'uploads_per_day');
});

it('sends a send\'s files only while they still fit the link\'s number, since sends not sent yet hold none of it', function () {
    RequestLink::query()->update(['max_files' => 2]);
    $first = $this->sendToken;
    $mine = [submitUpload($this, 'Order one', 'one.txt'), submitUpload($this, 'Order two', 'two.txt')];
    // The first send is not sent yet, so the second can hold the link's two files too.
    $this->sendToken = submitNewSend($this);
    $theirs = [submitUpload($this, 'Order three', 'three.txt'), submitUpload($this, 'Order four', 'four.txt')];

    submitPost($this, ['upload_ids' => $mine], $first)->assertCreated();
    submitPost($this, ['upload_ids' => $theirs])->assertUnprocessable()->assertJsonPath('code', 'too_many_files');
    expect(RequestSubmission::acrossPeople()->count())->toBe(1)
        ->and(RequestUpload::query()->whereIn('id', $theirs)->whereNotNull('request_submission_id')->count())->toBe(0)
        ->and(RequestLink::query()->value('received'))->toBe(2);
    // A message alone still goes.
    submitPost($this, ['message_html' => '<p>The other two are in the post.</p>'])->assertCreated();
});

it('locks the link before any plain read of the send, so the link\'s counts see every submission made before', function () {
    $ids = [submitUpload($this, 'Order one', 'one.txt')];
    // SQLite drops FOR UPDATE: there this grammar marks locking reads, to check the order MariaDB (REPEATABLE READ) needs.
    $connection = DB::connection();
    if (onSqlite()) {
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        });
    }
    $log = [];
    Event::listen(TransactionBeginning::class, function () use (&$log): void {
        $log[] = 'BEGIN';
    });
    DB::listen(function ($query) use (&$log): void {
        $log[] = plainSql($query->sql);
    });

    submitPost($this, ['upload_ids' => $ids])->assertCreated();

    $inTransaction = array_slice($log, (int) array_search('BEGIN', $log, true) + 1);
    $locked = fn (string $sql): bool => str_contains($sql, 'for update');
    $first = fn (callable $match): ?int => array_keys(array_filter($inTransaction, $match))[0] ?? null;
    $linkLock = $first(fn (string $sql): bool => str_contains($sql, 'from request_links') && $locked($sql));
    $plainRead = $first(fn (string $sql): bool => str_starts_with($sql, 'select') && ! $locked($sql));
    expect($linkLock)->not->toBeNull()->and($plainRead)->not->toBeNull()
        ->and($linkLock < $plainRead)->toBeTrue('a plain read came before the link\'s lock: '.($inTransaction[$plainRead] ?? ''));
});
