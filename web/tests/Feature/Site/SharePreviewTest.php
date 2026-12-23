<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\InterfaceFlags;
use App\Support\Brand;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The preview a chat app shows for a link. A website page gives its own title and description over the product's
 * picture. A share link (/s/, /p/, /r/), whatever state it is in, gives the same "Shared on" preview and picture: chat
 * apps fetch these pages, so the preview holds no recording or project title, no name and no transcript, and no address
 * (it holds the link's token).
 */

/** The page's preview: its description, Open Graph and Twitter card tags, by name. @return array<string, string> */
function sharePreviewTags(string $html): array
{
    preg_match_all('/<meta (?:name|property)="(description|og:[a-z:_]+|twitter:[a-z:_]+)" content="([^"]*)">/', $html, $found, PREG_SET_ORDER);

    return collect($found)->mapWithKeys(fn (array $tag): array => [$tag[1] => html_entity_decode($tag[2], ENT_QUOTES)])->all();
}

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->device->user->forceFill(['name' => 'Zara Ahmed'])->save();
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme Holdings']);
    $this->session = CaptureSession::factory()->create([
        'user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'client_id' => $this->project->id,
        'title' => 'Budget review with Jane', 'status' => SessionStatus::Completed, 'speaker_names' => ['Client' => 'Jane Doe'],
    ]);
    $this->session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
        'segments' => [['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price is fine for the second quarter']]]);
    $this->asToken($this->token);
});

/** [$body]'s link from the device API, and its path. */
function sharePreviewLink(object $test, string $path, array $body): string
{
    return (string) parse_url((string) $test->asToken($test->token)->postJson($path, $body)->assertCreated()->json('url'), PHP_URL_PATH);
}

/** The page at [$path] for someone with no account, as a chat app fetches it. */
function sharePreviewFetch(object $test, string $path): string
{
    app('auth')->forgetGuards();

    return (string) $test->withHeaders(['Authorization' => ''])->get($path)->getContent();
}

it('shows the same Shared on preview for every share link, with nothing from what was shared', function () {
    $public = sharePreviewLink($this, "/api/sessions/{$this->session->id}/shares", ['audience' => 'public']);
    $locked = sharePreviewLink($this, "/api/sessions/{$this->session->id}/shares", ['audience' => 'password', 'password' => 'correct horse']);
    $project = sharePreviewLink($this, "/api/clients/{$this->project->id}/shares", ['audience' => 'public']);
    $request = (string) parse_url((string) $this->asToken($this->token)->postJson('/api/request-links', ['title' => 'Send me your voice notes', 'client_id' => $this->project->id])
        ->assertCreated()->json('data.url'), PHP_URL_PATH);
    $pages = ['a recording link' => $public, 'a link with a password' => $locked, 'a project link' => $project,
        'a recording in a project link' => $project.'/'.$this->session->id, 'a request link' => $request, 'a link that is gone' => '/s/no-such-link'];

    foreach ($pages as $what => $path) {
        $html = sharePreviewFetch($this, $path);
        $tags = sharePreviewTags($html);
        expect($tags)->toMatchArray([
            'description' => 'Someone shared this link with you on '.Brand::name().'.',
            'og:type' => 'website', 'og:site_name' => Brand::name(),
            'og:title' => 'Shared on '.Brand::name(), 'og:description' => 'Someone shared this link with you on '.Brand::name().'.',
            'og:image' => asset('og-share.png'), 'og:image:width' => '1200', 'og:image:height' => '630',
            'twitter:card' => 'summary_large_image', 'twitter:title' => 'Shared on '.Brand::name(), 'twitter:image' => asset('og-share.png'),
        ], $what)
            ->not->toHaveKey('og:url')
            ->and($html)->not->toContain('rel="canonical"');
        $preview = implode(' ', $tags);
        foreach (['Budget review', 'Jane', 'Zara', 'Ahmed', 'Acme', 'price is fine', 'voice notes', basename($path)] as $private) {
            expect($preview)->not->toContain($private, "{$what}: {$private}");
        }
    }

    // The pages themselves still show what was shared to the person who opens them.
    expect(sharePreviewFetch($this, $public))->toContain('Budget review with Jane')->toContain('The price is fine for the second quarter')
        ->and(sharePreviewFetch($this, $project))->toContain('Acme Holdings')
        ->and(sharePreviewFetch($this, $request))->toContain('Send me your voice notes');
});

it('keeps the share links\' preview picture at the size chat apps show', function () {
    expect(file_exists(public_path('og-share.png')))->toBeTrue()
        ->and(getimagesize(public_path('og-share.png')))->toMatchArray([0 => 1200, 1 => 630, 'mime' => 'image/png']);
});

it('gives every website page a description of its own', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    $descriptions = [];
    foreach (['/', '/downloads', '/pricing', '/interview-coach', '/security', '/contact', '/refund', '/about', '/terms', '/privacy'] as $url) {
        $tags = sharePreviewTags((string) $this->get($url.'?lang=en')->assertOk()->getContent());
        expect($tags['og:description'] ?? '')->toBe($tags['description'] ?? null, $url)
            ->and($tags['twitter:description'] ?? '')->toBe($tags['description'] ?? null, $url)
            ->and($tags['og:image'] ?? '')->toBe(asset('og-image.png'), $url)
            ->and(mb_strlen($tags['description'] ?? ''))->toBeGreaterThan(40, $url)->toBeLessThan(200, $url);
        $descriptions[$url] = $tags['description'];
    }

    expect(array_unique($descriptions))->toHaveCount(count($descriptions), json_encode($descriptions, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '');
})->with(['classic site' => false, 'new design' => true]);
