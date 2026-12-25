<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestUpload;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestSends;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), the send: while request_messages is on for the link's maker, the
 * page passes the anti-bot check once and gets a send token, and every file call carries it. Off, the page is the files
 * page of "Request links" and nothing changes.
 */

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['client_id' => $this->project->id])->assertCreated()->json('data.url'), PHP_URL_PATH);
});

/** Turns request messages on for the link's maker only. */
function sendsFlagOn(object $test): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$test->device->user_id]);
}

/** A call from the page, signed out, with [$sendToken] when given. */
function sendsPage(object $test, ?string $sendToken = null): object
{
    app('auth')->forgetGuards();

    return $test->withHeaders(['Authorization' => '', RequestSends::HEADER => (string) $sendToken]);
}

function sendsStart(object $test, ?string $turnstile = null): TestResponse
{
    return sendsPage($test)->postJson($test->path.'/sends', ['turnstile' => $turnstile]);
}

function sendsFile(object $test, ?string $sendToken, ?string $path = null): TestResponse
{
    $bytes = 'Scope of work';

    return sendsPage($test, $sendToken)->postJson(($path ?? $test->path).'/files', ['name' => 'scope.txt', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
}

describe('with the flag off', function () {
    it('has no sends, and the files page takes files without a token as before', function () {
        sendsStart($this)->assertNotFound()->assertJsonPath('code', 'not_found');
        sendsFile($this, null)->assertCreated();
        expect(RequestSend::query()->count())->toBe(0)->and(RequestUpload::query()->value('request_send_id'))->toBeNull();
    });
});

describe('with the flag on for the link\'s maker', function () {
    beforeEach(fn () => sendsFlagOn($this));

    it('gives a send token that works for 24 hours, keeping only its hash', function () {
        $this->freezeTime();
        $data = sendsStart($this)->assertCreated()->json('data');

        expect($data['send_token'])->toBeString()->toHaveLength(43)
            ->and($data['expires_at'])->toBe(now()->addHours(RequestSends::HOURS)->toAtomString())
            ->and(RequestSend::query()->sole()->token_hash)->toBe(hash('sha256', $data['send_token']));
    });

    it('refuses every file call without its send token, and takes them with it', function () {
        sendsFile($this, null)->assertForbidden()->assertJsonPath('code', 'send_token_invalid')->assertJsonPath('message', 'Open the page again to send.');
        sendsFile($this, 'not-a-token')->assertForbidden()->assertJsonPath('code', 'send_token_invalid');
        expect(RequestUpload::query()->count())->toBe(0);

        $sendToken = sendsStart($this)->assertCreated()->json('data.send_token');
        $upload = sendsFile($this, $sendToken)->assertCreated()->json('upload_id');

        expect(RequestUpload::query()->findOrFail($upload)->request_send_id)->toBe(RequestSend::query()->sole()->id);
        sendsPage($this)->postJson("{$this->path}/files/{$upload}/complete")->assertForbidden()->assertJsonPath('code', 'send_token_invalid');
    });

    it('keeps an upload to its send: another send neither resumes nor finishes it', function () {
        $first = sendsStart($this)->json('data.send_token');
        $second = sendsStart($this)->json('data.send_token');
        $upload = sendsFile($this, $first)->assertCreated()->json('upload_id');

        expect(sendsFile($this, $second)->assertCreated()->json('upload_id'))->not->toBe($upload);
        sendsPage($this, $second)->postJson("{$this->path}/files/{$upload}/complete")->assertNotFound()->assertJsonPath('code', 'not_found');
    });

    it('refuses a token older than 24 hours and one of another link', function () {
        $sendToken = sendsStart($this)->json('data.send_token');
        $otherPath = parse_url($this->asToken($this->token)->postJson('/api/request-links', ['client_id' => $this->project->id])->json('data.url'), PHP_URL_PATH);

        sendsFile($this, $sendToken, $otherPath)->assertForbidden()->assertJsonPath('code', 'send_token_invalid');
        $this->travel(RequestSends::HOURS)->hours();
        $this->travel(1)->minutes();
        sendsFile($this, $sendToken)->assertForbidden()->assertJsonPath('code', 'send_token_invalid');
    });

    it('asks for the anti-bot check while its keys are set, so no file comes in before it', function () {
        app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAA-site');
        app(CredentialVault::class)->put('turnstile', 'secret_key', '0x4AAAA-secret');
        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()->push(['success' => false])->push(['success' => true])]);

        sendsStart($this)->assertStatus(422)->assertJsonPath('code', 'turnstile_failed');
        sendsStart($this, 'bad-answer')->assertStatus(422)->assertJsonPath('code', 'turnstile_failed');
        sendsStart($this, 'good-answer')->assertCreated();
        expect(RequestSend::query()->count())->toBe(1);
    });

    it('gives an address at most 10 sends an hour', function () {
        foreach (range(1, 10) as $ignored) {
            sendsStart($this)->assertCreated();
        }
        sendsStart($this)->assertStatus(429);
    });

    it('is decided for the link\'s maker, not for whoever opens the page', function () {
        app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
        [$other] = $this->enroll();
        app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$other->user_id]);

        sendsStart($this)->assertNotFound();
        sendsFile($this, null)->assertCreated();
    });

    it('counts a send\'s files toward the link\'s number only for that send until it is sent, never for another send', function () {
        RequestLink::query()->update(['max_files' => 2]);
        $file = fn (?string $sendToken, string $bytes): TestResponse => sendsPage($this, $sendToken)->postJson($this->path.'/files', ['name' => $bytes.'.txt', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        $first = sendsStart($this)->assertCreated()->json('data.send_token');
        $file($first, 'one')->assertCreated();
        $file($first, 'two')->assertCreated();
        $file($first, 'three')->assertUnprocessable()->assertJsonPath('code', 'too_many_files');

        // A send left unsent (the page closed after a failure) holds none of the link's two files for the next one.
        $second = sendsStart($this)->assertCreated()->json('data.send_token');
        $file($second, 'four')->assertCreated();

        // Once the first send is sent, its two files are the link's two.
        $send = RequestSend::query()->oldest('created_at')->oldest('id')->firstOrFail();
        $id = (string) Str::ulid();
        DB::table('request_submissions')->insert(['id' => $id, 'request_link_id' => $send->request_link_id, 'request_send_id' => $send->id, 'workspace_id' => $this->device->user->current_workspace_id,
            'user_id' => $this->device->user_id, 'created_at' => now(), 'updated_at' => now()]);
        RequestUpload::query()->where('request_send_id', $send->id)->update(['request_submission_id' => $id]);
        $third = sendsStart($this)->assertCreated()->json('data.send_token');
        $file($third, 'five')->assertUnprocessable()->assertJsonPath('code', 'too_many_files');
    });
});
