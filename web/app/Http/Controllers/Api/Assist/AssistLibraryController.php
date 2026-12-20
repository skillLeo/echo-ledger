<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Http\Controllers\Controller;
use App\Models\AssistLibraryFile;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "My documents" (V23-14, docs/API_ASSIST.md "Preps"): the person's saved CVs, in every workspace of theirs. Reads
 * need `library:read`, writes `sessions:write`.
 */
final class AssistLibraryController extends Controller
{
    public function __construct(private readonly AssistPrepWork $work) {}

    /** GET /api/assist/library */
    public function index(Request $request): JsonResponse
    {
        $files = AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $this->device($request)->user_id)->orderBy('created_at')->get();

        return response()->json(['data' => $files->map(fn (AssistLibraryFile $f): array => self::payload($f))->values()->all()]);
    }

    /** POST /api/assist/library multipart {file} */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file']]);
        $device = $this->device($request);

        return response()->json(self::payload($this->work->addLibraryFile($device->workspace_id, $device->user_id, $request->file('file'))), 201);
    }

    /** DELETE /api/assist/library/{id} */
    public function destroy(Request $request, string $id): Response
    {
        $file = AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $this->device($request)->user_id)->find($id);
        if (! $file instanceof AssistLibraryFile) {
            throw new NotFoundHttpException;
        }
        $this->work->deleteLibraryFile($file);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    public static function payload(AssistLibraryFile $file): array
    {
        return [
            'id' => $file->id, 'kind' => $file->kind, 'name' => $file->name, 'mime' => $file->mime, 'size_bytes' => $file->size_bytes,
            'pages' => $file->pages, 'language' => $file->language, 'status' => $file->status, 'error' => $file->error,
            'created_at' => $file->created_at?->toAtomString(),
        ];
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
