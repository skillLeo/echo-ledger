<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Http\Controllers\Controller;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Get ready's bubbles and preparing (V23-14, docs/API_ASSIST.md "Preps"): the device's own person's prep, in the
 * device's workspace; anyone else's answers 404. Writes need `sessions:write`. Limits and errors are codes.
 */
final class AssistPrepItemController extends Controller
{
    public function __construct(private readonly AssistPrepWork $work) {}

    /** POST /api/assist/preps/{id}/items {section, text} */
    public function store(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate([
            'section' => ['required', Rule::in(AssistPrepItem::SECTIONS)],
            'text' => ['required', 'string', 'max:'.(int) config('assist_prep.item_chars', 20000), 'regex:/\S/u'],
        ]);

        return response()->json(self::item($this->work->addText($prep, (string) $data['section'], trim((string) $data['text']))), 201);
    }

    /** POST /api/assist/preps/{id}/items/file multipart {section, file} */
    public function file(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate(['section' => ['required', Rule::in(AssistPrepItem::SECTIONS)], 'file' => ['required', 'file']]);

        return response()->json(self::item($this->work->addFile($prep, (string) $data['section'], $request->file('file'))), 201);
    }

    /** POST /api/assist/preps/{id}/items/voice multipart {section, audio} */
    public function voice(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate(['section' => ['required', Rule::in(AssistPrepItem::SECTIONS)], 'audio' => ['required', 'file', 'max:51200']]);

        return response()->json(self::item($this->work->addVoice($prep, (string) $data['section'], $request->file('audio'), $this->device($request))), 201);
    }

    /**
     * POST /api/assist/preps/{id}/voice-words multipart {audio} → `{"text"}`: words spoken into a field (a composer box
     * or a quick question's answer), heard as a voice note is, for the person to read first; nothing is added to the prep.
     */
    public function voiceWords(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $request->validate(['audio' => ['required', 'file', 'max:51200']]);

        return response()->json(['text' => $this->work->voiceWords($prep, $request->file('audio'), $this->device($request))]);
    }

    /** POST /api/assist/preps/{id}/items/saved {section, library_file_id} */
    public function saved(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate(['section' => ['required', Rule::in(AssistPrepItem::SECTIONS)], 'library_file_id' => ['required', 'string', 'max:26']]);
        $device = $this->device($request);
        $file = AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $device->user_id)->find($data['library_file_id']);
        if (! $file instanceof AssistLibraryFile) {
            throw new NotFoundHttpException;
        }

        return response()->json(self::item($this->work->addSaved($prep, (string) $data['section'], $file)), 201);
    }

    /** PATCH /api/assist/preps/{id}/items/{item} {text} | {section} | {position} */
    public function update(Request $request, string $id, string $itemId): JsonResponse
    {
        $item = $this->findItem($request, $id, $itemId);
        $data = $request->validate([
            'text' => ['sometimes', 'string', 'max:'.(int) config('assist_prep.item_chars', 20000), 'regex:/\S/u'],
            'section' => ['sometimes', Rule::in(AssistPrepItem::SECTIONS)],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);

        return response()->json(self::item($this->work->updateItem($item, $data)));
    }

    /** DELETE /api/assist/preps/{id}/items/{item} */
    public function destroy(Request $request, string $id, string $itemId): Response
    {
        $this->work->deleteItem($this->findItem($request, $id, $itemId));

        return response()->noContent();
    }

    /** POST /api/assist/preps/{id}/prepare {tier?} → 202 */
    public function prepare(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate(['tier' => ['sometimes', 'nullable', Rule::in(['light', 'standard', 'best'])]]);
        $this->work->prepare($prep, $data['tier'] ?? null);

        return response()->json(AssistPrepController::payload($prep->refresh()->load('documents')), 202);
    }

    /** POST /api/assist/preps/{id}/correct {text} → 202 ("Something wrong? Tell me") */
    public function correct(Request $request, string $id): JsonResponse
    {
        $prep = $this->prep($request, $id);
        $data = $request->validate(['text' => ['required', 'string', 'max:2000', 'regex:/\S/u']]);
        $this->work->correct($prep, (string) $data['text']);

        return response()->json(AssistPrepController::payload($prep->refresh()->load('documents')), 202);
    }

    /** POST /api/assist/preps/{id}/answers/{n} {text}: one prepared answer in the person's own words */
    public function answer(Request $request, string $id, string $index): JsonResponse
    {
        $prep = $this->prep($request, $id);
        if (! ctype_digit($index)) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate(['text' => ['required', 'string', 'max:900', 'regex:/\S/u']]);
        $this->work->editAnswer($prep, (int) $index, (string) $data['text']);

        return response()->json(AssistPrepController::payload($prep->refresh()->load('documents'), withText: true));
    }

    /** POST /api/assist/preps/{id}/copy → the new prep ("Use again for the next round") */
    public function copy(Request $request, string $id): JsonResponse
    {
        return response()->json(AssistPrepController::payload($this->work->copy($this->prep($request, $id))->load('documents')), 201);
    }

    /** @return array<string, mixed> a bubble as the apps read it; its text on the prep's single read and here */
    public static function item(AssistPrepItem $item, bool $withText = true): array
    {
        return [
            'id' => $item->id,
            'section' => $item->section,
            'kind' => $item->kind,
            'name' => $item->name,
            'mime' => $item->mime,
            'size_bytes' => $item->size_bytes,
            'pages' => $item->pages,
            'duration_ms' => $item->duration_ms,
            'library_file_id' => $item->library_file_id,
            'language' => $item->language,
            'status' => $item->status,
            'error' => $item->error,
            'edited' => $item->edited,
            'position' => $item->position,
            ...($withText ? ['text' => $item->text] : []),
            'created_at' => $item->created_at?->toAtomString(),
        ];
    }

    private function prep(Request $request, string $id): AssistPrep
    {
        $device = $this->device($request);
        $prep = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)
            ->where('user_id', $device->user_id)->find($id);
        if (! $prep instanceof AssistPrep) {
            throw new NotFoundHttpException;
        }

        return $prep;
    }

    private function findItem(Request $request, string $id, string $itemId): AssistPrepItem
    {
        $prep = $this->prep($request, $id);
        $item = AssistPrepItem::query()->withoutGlobalScope(WorkspaceScope::class)->where('assist_prep_id', $prep->id)->find($itemId);
        if (! $item instanceof AssistPrepItem) {
            throw new NotFoundHttpException;
        }

        return $item;
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
