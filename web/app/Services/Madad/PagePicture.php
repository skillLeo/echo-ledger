<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\ClientFile;
use App\Services\Documents\DocumentText;
use App\Services\Documents\PopplerTool;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * A page of a PDF as a person sees it, or a photo of a paper as its page 1, for the apps (PagePictureController) and the
 * website: made for one look only, for the person who added the file, and kept nowhere.
 */
final readonly class PagePicture
{
    private const PER_MINUTE = 20;

    /** Longer than any page takes; only a server that stopped in the middle leaves a person waiting for so many seconds. */
    private const LONGEST = 60;

    public function __construct(private RecordingFiles $files, private PopplerTool $poppler) {}

    /** @return string a PNG */
    public function of(int $workspace, int $person, string $project, string $file, int $page): string
    {
        // Each one opens the whole file and draws a page, so the limit is the person's, wherever they ask from.
        $limit = 'madad-page-picture:'.$person;
        if (! RateLimiter::attempt($limit, self::PER_MINUTE, static fn (): bool => true)) {
            throw new ApiError(429, 'rate_limited', 'Too many pages. Try again in a minute.', headers: ['Retry-After' => (string) max(1, RateLimiter::availableIn($limit))]);
        }
        // Each may hold the whole file in memory, and twenty can come in one second.
        $turn = Cache::lock('madad-page-picture-now:'.$person, self::LONGEST);
        if (! $turn->get()) {
            throw new ApiError(429, 'rate_limited', 'Another page is being made. Try again in a moment.', headers: ['Retry-After' => '1']);
        }
        try {
            return $this->draw(['workspace_id' => $workspace, 'user_id' => $person], $project, $file, $page);
        } finally {
            $turn->release();
        }
    }

    /** @param  array{workspace_id: int, user_id: int}  $own */
    private function draw(array $own, string $project, string $file, int $page): string
    {
        $found = Client::query()->where($own)->whereKey($project)->exists()
            ? ClientFile::query()->where($own)->where('client_id', $project)->find($file) : null;
        $isPhoto = $found instanceof ClientFile && DocumentText::isImage($found->mime);
        if (! $found instanceof ClientFile || ! ($isPhoto ? $page === 1 : $found->mime === 'application/pdf') || $found->path === null || ! $this->files->exists($found->path)) {
            throw self::unknown();
        }
        if (! $isPhoto && ! $this->poppler->available()) {
            throw new ApiError(503, 'not_available', 'Pages cannot be shown at the moment.');
        }
        $bytes = '';
        // No arrow function around it: that one would fill a copy of $bytes.
        $this->files->readDecrypted($found->path, $found->id, static function (callable $decrypt) use (&$bytes): int {
            return $decrypt(static function (string $part) use (&$bytes): void {
                $bytes .= $part;
            });
        });

        return ($isPhoto ? self::photo($bytes) : $this->poppler->picture($bytes, $page)) ?? throw self::unknown();
    }

    /** A photo upright and in the size its reader saw it, as a PNG: every app expects one here. */
    private static function photo(string $bytes): ?string
    {
        try {
            $image = imagecreatefromstring(DocumentText::scaledPhoto($bytes, DocumentText::PHOTO_EDGE_PX));
        } catch (RuntimeException) {
            return null;
        }
        if ($image === false) {
            return null;
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** One answer for everything that is not there or not theirs. */
    private static function unknown(): ApiError
    {
        return new ApiError(404, 'page_not_found', 'Page not found.');
    }
}
