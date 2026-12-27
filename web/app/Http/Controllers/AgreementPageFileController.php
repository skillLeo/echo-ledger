<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageFiles;
use App\Services\Madad\PageLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A file that somebody adds to their changes on a page after a call (docs/MADAD_API.md, AG-08), behind Madad's public door. Only
 * the page's own script comes here: first it says which file comes, then it sends its parts one after the other. Nothing is said
 * to anybody and no line changes; a file is part of an answer only when that is sent (AgreementPageController).
 *
 * The address holds nothing but the link's key. What a file is called, and which part this is, stands in the form and the headers.
 */
final class AgreementPageFileController extends Controller
{
    public function __construct(private readonly PageLinks $pages, private readonly PageFiles $files) {}

    /** Without `Upload-Id`: a file begins. With it: one of its parts, as raw bytes. The last one makes it whole. */
    public function store(Request $request, string $token): JsonResponse
    {
        ['link' => $link, 'page' => $page] = PageLinks::isOne($token) ? $this->pages->open($token) ?? abort(404) : abort(404);
        try {
            $this->mustBeTheirs($request, $link);
            $file = $request->headers->has('Upload-Id') ? $this->part($request, $link) : $this->start($request, $link, $page);

            return response()->json(['id' => $file->id, 'part_bytes' => $file->chunk_size_bytes, 'missing' => $this->files->finish($file)]);
        } catch (NotClear $notClear) {
            $note = $notClear->note;
        } catch (Refused) {
            $note = 'file_again';
        }

        return response()->json(['note' => $note, 'say' => AgreementPageController::sentence($note, $request, $link, $page)], 422);
    }

    private function start(Request $request, ClientAgreementLink $link, PageOnLink $page): ClientAgreementFile
    {
        [$name, $type, $size, $sha256] = array_map(static fn (string $field): string => is_string($request->post($field)) ? $request->post($field) : '', ['name', 'type', 'size', 'sha256']);
        if (preg_match('/\A[0-9]{1,12}\z/', $size) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new NotClear('file_again');
        }

        return $this->files->start($link, $page, substr($name, 0, 4_000), substr($type, 0, 200), (int) $size, $sha256);
    }

    private function part(Request $request, ClientAgreementLink $link): ClientAgreementFile
    {
        $file = $this->files->find($link, (string) $request->header('Upload-Id'));
        $index = (string) $request->header('Upload-Chunk-Index');
        $body = $request->getContent(true);
        if ($file === null || preg_match('/\A[0-9]{1,5}\z/', $index) !== 1 || ! is_resource($body)) {
            throw new NotClear('file_again');
        }
        $this->files->part($file, (int) $index, (string) $request->header('Upload-Chunk-Sha256'), $body);

        return $file;
    }

    /** From our own page, opened by this person through the lock, and not by its owner. */
    private function mustBeTheirs(Request $request, ClientAgreementLink $link): void
    {
        $code = $request->header('Upload-Code') ?? $request->post('code');
        if (! AgreementPageController::isOurs($request) || AgreementPageController::signedInAs($request, $link->user_id)
            || $this->pages->lock($link, $request) !== LockState::Open || AgreementLinks::pressOf($link, is_string($code) ? $code : '') === null) {
            throw new NotClear('file_again');
        }
    }
}
