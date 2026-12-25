<?php

declare(strict_types=1);

use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestSends;
use App\Stt\Support\WavFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), from the page a visitor is shown to a file the server has: GET
 * /r/{token}, then the calls the page's own scripts make with the settings it was given. With request_messages on for
 * the link's maker that is the message page, which gets a send token first and sends it with every file call; off, the
 * files page sends files without one, as before.
 */

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->path = parse_url($this->asToken($this->token)->postJson('/api/request-links', [])->assertCreated()->json('data.url'), PHP_URL_PATH);
});

/** GET /r/{token} as a visitor (signed out), and the settings its scripts read (the root's data-config). */
function endToEndPage(object $test): array
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => ''])->get($test->path)->assertOk();
    expect(preg_match('/<div class="card[^"]*" id="request" data-config=\'([^\']*)\'/', (string) $page->getContent(), $m))->toBe(1);

    return [$page, json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR)];
}

/** A call from the page to [$url] as its scripts make it (JSON, or one chunk's bytes), with [$sendToken] when given. */
function endToEndCall(object $test, string $url, ?string $sendToken, array|string $body): TestResponse
{
    app('auth')->forgetGuards();
    $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => '', 'HTTP_'.strtoupper(str_replace('-', '_', RequestSends::HEADER)) => (string) $sendToken];
    if (is_string($body)) {
        return $test->call('POST', parse_url($url, PHP_URL_PATH) ?: $url, [], [], [], [...$server, 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $body)], $body);
    }

    return $test->call('POST', parse_url($url, PHP_URL_PATH) ?: $url, [], [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/** Uploads one short recording (both pages take audio) through [$store] (the page's config.store) with [$sendToken]; the answer of `complete`. */
function endToEndUpload(object $test, string $store, ?string $sendToken): TestResponse
{
    $bytes = WavFile::header(1, 16000, 16, 64_000).str_repeat("\0", 64_000);
    $start = endToEndCall($test, $store, $sendToken, ['name' => 'call.wav', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'type' => 'audio/wav'])->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        endToEndCall($test, $store.'/'.$start->json('upload_id').'/chunks/'.$index, $sendToken, substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size')))->assertOk();
    }

    return endToEndCall($test, $store.'/'.$start->json('upload_id').'/complete', $sendToken, []);
}

it('shows the message page while the flag is on, and a file sent the page\'s way arrives; without the send token it is refused', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);

    [$page, $config] = endToEndPage($this);
    $page->assertViewIs('share.request-message');
    // The page's script (resources/js/request/send.js) asks for its send next to config.store: `base + '/sends'`.
    expect(file_get_contents(resource_path('js/request/send.js')))->toContain("config.store.replace(/\\/files$/, '')")->toContain("base + '/sends'")
        ->and(file_get_contents(resource_path('js/request/page.js')))->toContain("from './send.js'");

    $sendToken = endToEndCall($this, preg_replace('#/files$#', '', $config['store']).'/sends', null, ['turnstile' => null])->assertCreated()->json('data.send_token');
    expect($sendToken)->toBeString()->not->toBeEmpty();

    endToEndUpload($this, $config['store'], $sendToken)->assertOk()->assertExactJson(['status' => 'ready']);
    endToEndCall($this, $config['store'], null, ['name' => 'other.wav', 'size' => 1000, 'sha256' => str_repeat('b', 64)])
        ->assertForbidden()->assertJsonPath('code', 'send_token_invalid');
    expect(RequestUpload::query()->count())->toBe(1)->and(RequestUpload::query()->value('request_send_id'))->not->toBeNull();
});

it('shows the files page while the flag is off, where a file arrives without a send token as before', function () {
    [$page, $config] = endToEndPage($this);
    $page->assertViewIs('share.request');
    expect($config)->not->toHaveKey('messageMaxChars');

    endToEndUpload($this, $config['store'], null)->assertOk()->assertExactJson(['status' => 'ready']);
    endToEndCall($this, preg_replace('#/files$#', '', $config['store']).'/sends', null, ['turnstile' => null])->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(RequestUpload::query()->count())->toBe(1)->and(RequestUpload::query()->value('request_send_id'))->toBeNull();
});
