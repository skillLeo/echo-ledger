<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\PagePicture;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /api/madad/projects/{project}/files/{file}/pages/{page}` (docs/MADAD_API.md): a page of a PDF as a person sees it, or a
 * photo of a paper as its page 1, for "Check this". Made for this answer only, for the person who added the file, and kept nowhere.
 */
final class PagePictureController extends Controller
{
    public function __invoke(Request $request, PagePicture $pictures, string $project, string $file, string $page): Response
    {
        /** @var Device $device */
        $device = $request->user();
        $picture = $pictures->of((int) $device->workspace_id, (int) $device->user_id, $project, $file, (int) $page);

        return response($picture, 200, [
            'Content-Type' => 'image/png',
            'Content-Length' => (string) strlen($picture),
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
