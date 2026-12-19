<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * GET /api/config/call-sites (CA-A6): the web calling sites (and AI chat sites) the desktop's "Record?" prompt names,
 * from resources/data/call-sites.json, the one copy (the desktop app ships the same file as its fallback and uses the
 * newer of the two). Served as GET /api/config/share-bars is: a strong ETag of the file's bytes, a matching
 * If-None-Match answered 304, a private cache. The answer needs a device token with config:read.
 */
final class CallSitesController extends Controller
{
    public const FILE = 'data/call-sites.json';

    public function __invoke(Request $request): Response
    {
        $raw = self::raw();
        $etag = ShareBarsController::etag($raw);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'max-age=300, private'];

        if (ShareBarsController::matches($request->header('If-None-Match'), $etag)) {
            return response('', 304, $headers);
        }

        /** @var array{version: int, updated_at: string, sites: list<array<string, mixed>>} $file */
        $file = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $body = json_encode([
            'version' => $file['version'],
            'updated_at' => $file['updated_at'],
            'sites' => $file['sites'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return response($body, 200, ['Content-Type' => 'application/json', ...$headers]);
    }

    public static function raw(): string
    {
        $raw = @file_get_contents(resource_path(self::FILE));
        if ($raw === false) {
            throw new RuntimeException('resources/'.self::FILE.' is missing.');
        }

        return $raw;
    }
}
