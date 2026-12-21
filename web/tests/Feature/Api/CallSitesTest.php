<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CallSitesController;
use App\Http\Controllers\Api\ShareBarsController;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
| GET /api/config/call-sites (CA-A6): the web calling sites the desktop's "Record?" prompt names, served from
| resources/data/call-sites.json as GET /api/config/share-bars serves its file. The desktop ships the same list
| (built from this file) and reads the server's with src/detect/web_calls.rs.
*/

/** @return array<string, mixed> */
function callSitesFile(): array
{
    return json_decode(CallSitesController::raw(), true, 32, JSON_THROW_ON_ERROR);
}

it('serves the one file with a strong ETag and a private cache', function () {
    $file = callSitesFile();
    $response = $this->api(Fx::token(Fx::device()))->getJson('/api/config/call-sites')->assertOk();

    expect($response->json())->toBe(['version' => $file['version'], 'updated_at' => $file['updated_at'], 'sites' => $file['sites']])
        ->and($response->headers->get('ETag'))->toBe(ShareBarsController::etag(CallSitesController::raw()))->toMatch('/^"[0-9a-f]{32}"$/')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300')->not->toContain('public');
});

it('answers 304 to the same tag, and the whole file to another', function () {
    $token = Fx::token(Fx::device());
    $etag = $this->api($token)->getJson('/api/config/call-sites')->assertOk()->headers->get('ETag');

    foreach ([$etag, 'W/'.$etag, '"other", '.$etag, '*'] as $header) {
        $notModified = $this->api($token)->withHeader('If-None-Match', $header)->getJson('/api/config/call-sites');
        expect($notModified->status())->toBe(304, $header)->and($notModified->getContent())->toBe('')
            ->and($notModified->headers->get('ETag'))->toBe($etag);
    }
    $this->api($token)->withHeader('If-None-Match', '"stale"')->getJson('/api/config/call-sites')->assertOk()->assertJsonPath('version', callSitesFile()['version']);
});

it('needs a device with config:read', function () {
    $this->getJson('/api/config/call-sites')->assertUnauthorized();
    $this->api(Fx::token(Fx::device(), ['stt:token']))->getJson('/api/config/call-sites')->assertForbidden();
});

it('keeps the file in the shape the desktop reads, every site whole', function () {
    $file = callSitesFile();
    expect(array_keys($file))->toBe(['version', 'updated_at', 'sites'])
        ->and($file['version'])->toBeInt()->toBeGreaterThan(0)
        ->and($file['updated_at'])->toBeString()->and(strtotime($file['updated_at']))->not->toBeFalse()
        ->and($file['sites'])->toBeArray()->not->toBeEmpty();

    $ids = [];
    $domains = [];
    foreach ($file['sites'] as $i => $site) {
        $where = 'site '.($site['id'] ?? $i);
        expect(array_keys($site))->toBe(['id', 'kind', 'name', 'domains', 'titles', 'source_app'], $where)
            ->and($site['id'])->toBeString()->toMatch('/^[a-z0-9_]+$/', $where)
            ->and($site['kind'])->toBeIn(['call', 'ai', 'assessment'], $where)
            ->and($site['name'] === null || (is_string($site['name']) && $site['name'] !== ''))->toBeTrue($where.': name')
            ->and($site['source_app'] === null || (is_string($site['source_app']) && preg_match('/^[a-z0-9_]+$/', $site['source_app']) === 1))->toBeTrue($where.': source_app')
            ->and($site['domains'])->toBeArray()->not->toBeEmpty($where)
            ->and($site['titles'])->toBeArray($where);
        // The desktop leaves out a site with a domain it can't read: every one has a dot and no capitals; only the
        // assessment group may name a path (leetcode.com/assessment).
        foreach ($site['domains'] as $domain) {
            $pattern = $site['kind'] === 'assessment' ? '/^([a-z0-9-]+\.)+[a-z]{2,}(\/[a-z0-9-]+)*$/' : '/^([a-z0-9-]+\.)+[a-z]{2,}$/';
            expect($domain)->toBeString()->toMatch($pattern, $where);
            $domains[] = $domain;
        }
        foreach ($site['titles'] as $title) {
            expect($title)->toBeString()->not->toBe('', $where);
        }
        $ids[] = $site['id'];
    }
    expect(count(array_unique($ids)))->toBe(count($ids))
        ->and(count(array_unique($domains)))->toBe(count($domains));
});
