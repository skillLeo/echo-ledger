<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Services\Documents\PopplerTool;
use App\Services\Storage\RecordingFiles;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `GET /api/madad/projects/{project}/files/{file}/pages/{page}` (docs/MADAD_API.md): a page of a PDF as a person sees it, for
 * "Check this". Made for this answer only, for the person who added the file, and kept nowhere.
 */
final class PagePictureController extends Controller
{
    private const PER_MINUTE = 20;

    /** Longer than any page takes; only a server that stopped in the middle leaves a person waiting for so many seconds. */
    private const LONGEST = 60;

    public function __invoke(Request $request, RecordingFiles $files, PopplerTool $poppler, string $project, string $file, string $page): Response
    {
        /** @var Device $device */
        $device = $request->user();
        // Each one opens the whole file and draws a page, so the limit is the person's, whatever device they ask from.
        $limit = 'madad-page-picture:'.$device->user_id;
        if (! RateLimiter::attempt($limit, self::PER_MINUTE, static fn (): bool => true)) {
            throw new ApiError(429, 'rate_limited', 'Too many pages. Try again in a minute.', headers: ['Retry-After' => (string) max(1, RateLimiter::availableIn($limit))]);
        }
        // Each may hold the whole file in memory, and twenty can come in one second.
        $turn = Cache::lock('madad-page-picture-now:'.$device->user_id, self::LONGEST);
        if (! $turn->get()) {
            throw new ApiError(429, 'rate_limited', 'Another page is being made. Try again in a moment.', headers: ['Retry-After' => '1']);
        }
        try {
            $picture = $this->picture($device, $files, $poppler, $project, $file, (int) $page);
        } finally {
            $turn->release();
        }

        return response($picture, 200, [
            'Content-Type' => 'image/png',
            'Content-Length' => (string) strlen($picture),
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function picture(Device $device, RecordingFiles $files, PopplerTool $poppler, string $project, string $file, int $page): string
    {
        $own = ['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id];
        $found = Client::query()->where($own)->whereKey($project)->exists()
            ? ClientFile::query()->where($own)->where('client_id', $project)->where('mime', 'application/pdf')->find($file) : null;
        if (! $found instanceof ClientFile || $found->path === null || ! $files->exists($found->path)) {
            throw self::unknown();
        }
        if (! $poppler->available()) {
            throw new ApiError(503, 'not_available', 'Pages cannot be shown at the moment.');
        }
        $pdf = '';
        // No arrow function around it: that one would fill a copy of $pdf.
        $files->readDecrypted($found->path, $found->id, static function (callable $decrypt) use (&$pdf): int {
            return $decrypt(static function (string $part) use (&$pdf): void {
                $pdf .= $part;
            });
        });

        return $poppler->picture($pdf, $page) ?? throw self::unknown();
    }

    /** One answer for everything that is not there or not theirs. */
    private static function unknown(): ApiError
    {
        return new ApiError(404, 'page_not_found', 'Page not found.');
    }
}
