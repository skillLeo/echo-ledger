<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Enums\SttProviderKey;
use App\Exceptions\ApiError;
use App\Jobs\BuildAssistPrepJob;
use App\Jobs\ReadAssistPrepItemJob;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\Client;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Services\Assist\Http\Pricing;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Documents\DocumentText;
use App\Services\Documents\PdfTool;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlerts;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Get ready's work (V23-14, docs/API_ASSIST.md "Preps"): adding and reading bubbles, the saved CVs, preparing on the
 * prep queue, corrections, edited answers, copies and erasing. The controllers check who asks; this does the rest.
 */
final class AssistPrepWork
{
    public function __construct(private readonly PrepLimits $limits, private readonly RecordingFiles $files) {}

    // ---- Bubbles ---------------------------------------------------------------------------------------------------

    public function addText(AssistPrep $prep, string $section, string $text): AssistPrepItem
    {
        return $this->newItem($prep, $section, 'text', ['text' => $text, 'language' => DocumentText::language($text), 'tokens' => Pricing::estimateTokens($text)]);
    }

    /**
     * A file or photo: kept encrypted. Its first bytes must fit its type; Word and text are read before anything is
     * stored (`422 file_unreadable` / `file_too_large`), a PDF or a photo on the prep queue, after its pages or pixels
     * and its cost are checked.
     */
    public function addFile(AssistPrep $prep, string $section, UploadedFile $upload): AssistPrepItem
    {
        [$type, $size, $bytes] = $this->checkedUpload($upload, $prep->workspace_id, $prep->user_id);
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'files', $prep->items()->where('kind', 'file')->count());
        if ($prep->items()->where('kind', 'file')->where('section', $section)->count() >= (int) config('assist_prep.files_per_box', 5)
            && ! app(AssistPlans::class)->hasNoLimit($prep->user_id)) {
            throw $this->limits->reached('files_per_box', (int) config('assist_prep.files_per_box', 5));
        }
        $text = DocumentText::needsModel($type) ? null : $this->serverText($bytes, $type);
        $pages = $this->checkedForModel($bytes, $type, $prep->workspace_id, $prep->user_id);
        app(StorageAccount::class)->assertRoom($prep->user_id, $size);
        $create = fn (): AssistPrepItem => $this->newItem($prep, $section, 'file', [
            'name' => mb_substr($upload->getClientOriginalName() ?: 'File', 0, 200), 'mime' => $type, 'size_bytes' => $size, 'pages' => $pages,
            'status' => $text === null ? 'reading' : 'ready',
        ]);
        $item = $text === null ? $this->whileFewReading($prep->user_id, $create) : $create();
        $relative = 'assist-prep/'.$prep->id.'/'.$item->id.'.elr';
        try {
            $this->files->encryptInto((string) $upload->getRealPath(), $relative, $item->id);
        } catch (Throwable $e) {
            $this->files->erase($relative);
            $item->delete();
            throw $e;
        }
        $item->forceFill(['path' => $relative])->save();
        if ($text === null) {
            ReadAssistPrepItemJob::dispatch($item->id);
        } else {
            $this->storeText($item, $text);
        }

        return $item->refresh();
    }

    /**
     * Reads a stored PDF or photo (on the prep queue): its text, billed to the prep call by call, within the month's
     * budget before every call; its digest when long follows on the queue.
     */
    public function readItem(AssistPrepItem $item): void
    {
        $bytes = $item->path !== null ? $this->original($item->path, $item->id) : null;
        if ($bytes === null) {
            $item->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();

            return;
        }
        try {
            $pages = $this->checkedForModel($bytes, (string) $item->mime, $item->workspace_id, $item->user_id);
            $read = app(DocumentText::class)->read($bytes, (string) $item->mime, (string) $item->name,
                fn () => $this->limits->assertBudget($item->workspace_id, $item->user_id, self::READ_CENTS_PER_PAGE),
                function (array $used) use ($item): void {
                    PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $used);
                });
            $item->forceFill(['pages' => $pages ?? $item->pages]);
            $this->storeText($item, $read['text']);
        } catch (ApiError $e) {
            $item->forceFill(['status' => 'failed', 'error' => $e->apiCode()])->save();
        } catch (Throwable $e) {
            Log::warning('A prep file could not be read', ['item' => $item->id, 'error' => $e::class]);
            if ($e instanceof AssistPrepFailed && $e->usage !== null) {
                PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $e->usage, 'error');
            }
            $item->forceFill(['status' => 'failed', 'error' => $e instanceof RuntimeException && $e->getMessage() === DocumentText::PDF_PAGES_UNKNOWN ? 'pdf_pages_unknown' : 'file_unreadable'])->save();
        }
    }

    /**
     * The digest of a long bubble (on the prep queue): from the text the build reads at most, within the month's
     * budget; kept only while the bubble still has that text. Without it the build reads the text.
     */
    public function digestItem(AssistPrepItem $item): void
    {
        $text = mb_substr((string) $item->text, 0, (int) config('assist_prep.input_chars', 100000));
        if ($item->digest !== null || $item->status !== 'ready' || Pricing::estimateTokens($text) <= (int) config('assist_prep.digest_over_tokens', 8000)) {
            return;
        }
        try {
            $this->limits->assertBudget($item->workspace_id, $item->user_id, self::DIGEST_CENTS);
            $short = app(AssistPrepAi::class)->digest($text);
        } catch (Throwable $e) {
            if ($e instanceof AssistPrepFailed && $e->usage !== null) {
                PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $e->usage, 'error');
            }

            return;
        }
        PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $short);
        $fresh = AssistPrepItem::query()->withoutGlobalScope(WorkspaceScope::class)->find($item->id);
        if ($fresh instanceof AssistPrepItem && mb_substr((string) $fresh->text, 0, mb_strlen($text)) === $text && $fresh->digest === null) {
            $fresh->forceFill(['digest' => $short['text']])->save();
        }
    }

    /**
     * A voice note's words; the audio is gone when this returns. It takes one of the prep's voice notes and one of the
     * person's month just before the engine is asked (PrepLimits::reserveVoiceNote, atomic; nothing given back). Its
     * minutes count as transcription minutes.
     */
    public function addVoice(AssistPrep $prep, string $section, UploadedFile $audio, ?Device $device): AssistPrepItem
    {
        // A quick refusal before decoding; the reservation below is what counts.
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'voice_notes', $prep->voice_notes_added);
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'voice_notes_month', $this->limits->voiceNotesThisMonth($prep->user_id));
        // The minutes count as transcription minutes; a plan with minutes stops at its limit (403 budget_exceeded). A plan
        // with none (Free) has only its voice notes, at most 3 minutes each.
        $plans = app(PlanLimits::class);
        if ((float) ($plans->limit($prep->workspace_id, 'monthly_minutes', $prep->user_id) ?? 0) > 0) {
            $plans->assertMinutes($prep->workspace_id, $prep->user_id);
        }
        $heard = app(PrepVoice::class)->transcribe($audio, fn () => $this->limits->reserveVoiceNote($prep));
        $item = $this->newItem($prep, $section, 'voice', [
            'text' => $heard['text'], 'duration_ms' => $heard['duration_ms'], 'name' => mb_substr($audio->getClientOriginalName() ?: 'Voice note', 0, 200),
            'language' => $heard['language'] ?? DocumentText::language($heard['text']), 'tokens' => Pricing::estimateTokens($heard['text']),
        ]);
        $engine = SttProviderKey::tryFrom($heard['engine']);
        if ($engine !== null) {
            app(UsageLedger::class)->recordVoiceNote($prep->user_id, $prep->workspace_id, $device?->id, $item->id, $engine, $heard['duration_ms'], $heard['billed_ms']);
        }

        return $item;
    }

    /** The saved CV, copied into the prep (replacing the CV later leaves the prep as it is). */
    public function addSaved(AssistPrep $prep, string $section, AssistLibraryFile $file): AssistPrepItem
    {
        return $this->queueDigest($this->newItem($prep, $section, 'saved_cv', [
            'text' => $file->text, 'name' => $file->name, 'mime' => $file->mime, 'pages' => $file->pages, 'library_file_id' => $file->id,
            'language' => $file->language, 'status' => $file->status === 'ready' ? 'ready' : 'failed', 'error' => $file->status === 'ready' ? null : 'file_unreadable',
            'tokens' => Pricing::estimateTokens((string) $file->text),
        ]));
    }

    /** @param  array<string, mixed>  $data */
    public function updateItem(AssistPrepItem $item, array $data): AssistPrepItem
    {
        if (array_key_exists('text', $data) && is_string($data['text'])) {
            $item->forceFill(['text' => trim($data['text']), 'edited' => true, 'digest' => null, 'language' => DocumentText::language($data['text']),
                'tokens' => Pricing::estimateTokens($data['text']), 'status' => 'ready', 'error' => null]);
        }
        if (isset($data['section'])) {
            $item->section = (string) $data['section'];
        }
        if (isset($data['position'])) {
            $item->position = (int) $data['position'];
        }
        $item->save();

        return $this->queueDigest($item);
    }

    public function deleteItem(AssistPrepItem $item): void
    {
        $this->files->erase($item->path);
        $item->delete();
    }

    // ---- Preparing -------------------------------------------------------------------------------------------------

    /**
     * Get ready: the tier the plan allows, on the prep queue. A new Get ready starts the corrections again. `409
     * prep_building` while this prep is being prepared, `429 prep_busy` while another of the person's is.
     */
    public function prepare(AssistPrep $prep, ?string $tier): void
    {
        $tier = $this->limits->tierFor($prep->workspace_id, $prep->user_id, $tier);
        $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        $notice = null;
        if ($tier !== 'light' && $this->limits->saving($prep->workspace_id, $prep->user_id)) {
            [$tier, $notice] = ['light', 'prep_light_to_save'];
        }
        $this->startBuilding($prep, ['prep_tier' => $tier, 'prep_notice' => $notice, 'corrections_used' => 0]);
        BuildAssistPrepJob::dispatch($prep->id, 'build');
    }

    /** "Something wrong? Tell me": on Light, from the prep budget; at most `assist_prep.corrections` per Get ready. */
    public function correct(AssistPrep $prep, string $text): void
    {
        if ($prep->prep_status === 'building') {
            throw new ApiError(409, 'prep_building', 'Get ready is still working on this prep.');
        }
        if (! is_array($prep->prep_result) || ! in_array($prep->prep_status, ['ready', 'failed'], true)) {
            throw new ApiError(409, 'prep_not_ready', 'Get ready first.');
        }
        if ($prep->corrections_used >= (int) config('assist_prep.corrections', 5)) {
            throw new ApiError(429, 'corrections_used', 'Press Get ready again.', ['limit' => 'corrections', 'value' => (int) config('assist_prep.corrections', 5)]);
        }
        $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        $this->startBuilding($prep, ['corrections_used' => $prep->corrections_used + 1]);
        BuildAssistPrepJob::dispatch($prep->id, 'correct', mb_substr(trim($text), 0, 2000));
    }

    /** A build stuck this long (its job lost) no longer holds the prep. */
    private const BUILD_STALE_MINUTES = 10;

    /**
     * Marks [$prep] building with [$fields], atomically: refused with `409 prep_building` when it already is, and with
     * `429 prep_busy` when the person has `assist_prep.queued.builds` other preps being prepared.
     *
     * @param  array<string, mixed>  $fields
     */
    private function startBuilding(AssistPrep $prep, array $fields): void
    {
        $this->locked($prep->user_id, function () use ($prep, $fields): void {
            $live = fn ($q) => $q->where('prep_status', 'building')->where('updated_at', '>', now()->subMinutes(self::BUILD_STALE_MINUTES));
            $mine = fn () => AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->whereKey($prep->id);
            $busy = new ApiError(409, 'prep_building', 'Get ready is still working on this prep.');
            if ($mine()->where($live)->exists()) {
                throw $busy;
            }
            $max = (int) config('assist_prep.queued.builds', 1);
            if (AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $prep->user_id)->whereKeyNot($prep->id)->where($live)->count() >= $max) {
                throw new ApiError(429, 'prep_busy', 'Wait until your other prep is ready.', ['limit' => 'queued_builds', 'value' => $max]);
            }
            // Conditional as well: only a prep that isn't being built becomes building.
            if ($mine()->whereNot($live)->toBase()->update(['prep_status' => 'building', 'prep_error' => null, ...$fields, 'updated_at' => now()]) !== 1) {
                throw $busy;
            }
        });
        $prep->refresh();
    }

    /**
     * Runs a build or a correction (BuildAssistPrepJob), within the month's budget just before the model is asked. The
     * result is written only while the prep still exists and is still being built (a prep deleted meanwhile stays
     * deleted, with nothing written back).
     */
    public function build(AssistPrep $prep, string $mode, ?string $correction = null): void
    {
        $version = $prep->items_version;
        $items = $prep->items()->get();
        $own = $this->ownAnswers($prep);
        $input = AssistPrepBuild::input($prep, $items, $this->uiLanguage($prep), $own, $this->project($prep));
        $correcting = $mode === 'correct' && is_array($prep->prep_result);
        $tier = $correcting ? 'light' : ($prep->prep_tier ?? 'light');
        $model = PrepLimits::model($tier);
        $kind = $correcting ? 'prep_update' : 'prep_build';
        try {
            $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        } catch (ApiError $e) {
            $this->finish($prep->id, fn (AssistPrep $fresh) => $fresh->forceFill(['prep_status' => 'failed', 'prep_error' => $e->apiCode()]));

            return;
        }
        try {
            $ai = app(AssistPrepAi::class);
            $answer = $correcting ? $ai->correct((array) $prep->prep_result, (string) $correction, $input, $model) : $ai->build($input, $model);
        } catch (AssistPrepFailed $e) {
            PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier,
                $e->usage ?? ['model' => $model, 'tokens' => ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0]], 'error');
            $this->finish($prep->id, fn (AssistPrep $fresh) => $fresh->forceFill(['prep_status' => 'failed', 'prep_error' => $e->code()]));

            return;
        }
        PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier, $answer);
        $result = AssistPrepBuild::clean($answer['data'], $input, $own, $correcting ? (string) $correction : '');
        $this->finish($prep->id, function (AssistPrep $fresh) use ($result, $answer, $items, $version): void {
            AssistPrepBuild::writeBack($fresh, $result);
            $fresh->forceFill([
                'prep_status' => 'ready', 'prep_result' => $result, 'prep_pack' => AssistPrepBuild::pack($fresh, $result), 'prep_model' => $answer['model'],
                'prep_built_at' => now(), 'prep_error' => null, 'prep_input_hash' => AssistPrepBuild::inputHash($items, $fresh->my_name),
                'prep_items_version' => $version,
            ]);
        });
    }

    /**
     * Writes a build's outcome to the prep, locked, only while it is not deleted and still `building`.
     *
     * @param  callable(AssistPrep): mixed  $fill
     */
    private function finish(string $prepId, callable $fill): void
    {
        DB::transaction(function () use ($prepId, $fill): void {
            $fresh = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->find($prepId);
            if (! $fresh instanceof AssistPrep || $fresh->prep_status !== 'building') {
                return;
            }
            $fill($fresh);
            $fresh->save();
        });
    }

    /** One prepared answer in the person's own words, kept as "Your words" (no model call). */
    public function editAnswer(AssistPrep $prep, int $index, string $text): void
    {
        $result = is_array($prep->prep_result) ? $prep->prep_result : null;
        if ($result === null || ! isset($result['questions'][$index])) {
            throw new NotFoundHttpException;
        }
        $result['questions'][$index]['answer'] = mb_substr(trim($text), 0, 900);
        $result['questions'][$index]['own'] = true;
        $prep->forceFill(['prep_result' => $result, 'prep_pack' => AssistPrepBuild::pack($prep, $result)])->save();
    }

    /** "Use again for the next round": the prep and its bubbles' words (not their originals), not yet prepared. */
    public function copy(AssistPrep $prep): AssistPrep
    {
        $copy = $prep->replicate(['prep_status', 'prep_tier', 'prep_result', 'prep_pack', 'prep_model', 'prep_built_at', 'prep_error', 'prep_notice',
            'prep_input_hash', 'prep_items_version', 'items_version', 'corrections_used', 'voice_notes_added', 'armed_until', 'delete_after', 'keep']);
        $copy->forceFill(['status' => 'draft', 'scheduled_at' => null, 'prep_status' => 'none', 'corrections_used' => 0])->save();
        // Only bubbles that were read: one still being read, or that failed, has no words to copy.
        foreach ($prep->items()->where('status', 'ready')->get() as $item) {
            $copy->items()->create([...$item->only(['workspace_id', 'user_id', 'section', 'kind', 'text', 'digest', 'name', 'mime', 'size_bytes', 'pages',
                'duration_ms', 'library_file_id', 'language', 'status', 'error', 'tokens', 'edited', 'position']), 'path' => null]);
        }
        $copy->documents()->sync($prep->documents()->get()->mapWithKeys(fn ($f): array => [$f->id => ['tokens' => (int) $f->getRelationValue('pivot')?->getAttribute('tokens')]])->all());

        return $copy;
    }

    /** Deletes a prep's bubbles and their originals. */
    public function eraseItems(AssistPrep $prep): void
    {
        foreach (AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $prep->id)->get() as $item) {
            $this->files->erase($item->path);
            $item->delete();
        }
        $this->files->eraseFolder('assist-prep/'.$prep->id);
    }

    // ---- My documents ----------------------------------------------------------------------------------------------

    public function addLibraryFile(int $workspaceId, int $userId, UploadedFile $upload): AssistLibraryFile
    {
        [$type, $size, $bytes] = $this->checkedUpload($upload, $workspaceId, $userId);
        $this->limits->assertBelow($workspaceId, $userId, 'saved_cvs', AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $userId)->count());
        $text = DocumentText::needsModel($type) ? null : $this->serverText($bytes, $type);
        $this->checkedForModel($bytes, $type, $workspaceId, $userId);
        app(StorageAccount::class)->assertRoom($userId, $size);
        $create = fn (): AssistLibraryFile => AssistLibraryFile::query()->withoutGlobalScopes()->create([
            'workspace_id' => $workspaceId, 'user_id' => $userId, 'kind' => 'cv', 'name' => mb_substr($upload->getClientOriginalName() ?: 'CV', 0, 200),
            'mime' => $type, 'size_bytes' => $size, 'status' => $text === null ? 'reading' : 'ready',
            ...($text !== null ? ['text' => $text, 'language' => DocumentText::language($text)] : []),
        ]);
        $file = $text === null ? $this->whileFewReading($userId, $create) : $create();
        $relative = 'assist-library/'.$userId.'/'.$file->id.'.elr';
        try {
            $this->files->encryptInto((string) $upload->getRealPath(), $relative, $file->id);
        } catch (Throwable $e) {
            $this->files->erase($relative);
            $file->delete();
            throw $e;
        }
        $file->forceFill(['path' => $relative])->save();
        if ($text === null) {
            ReadAssistPrepItemJob::dispatch($file->id, library: true);
        }

        return $file->refresh();
    }

    public function readLibraryFile(AssistLibraryFile $file): void
    {
        $bytes = $file->path !== null ? $this->original($file->path, $file->id) : null;
        if ($bytes === null) {
            $file->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();

            return;
        }
        // A saved CV outlives the workspace it was saved in: then it is read under the person's current one.
        $workspaceId = (int) ($file->workspace_id ?? User::query()->whereKey($file->user_id)->value('current_workspace_id'));
        try {
            $pages = $this->checkedForModel($bytes, $file->mime, $workspaceId, $file->user_id);
            $read = app(DocumentText::class)->read($bytes, $file->mime, $file->name,
                fn () => $this->limits->assertBudget($workspaceId, $file->user_id, self::READ_CENTS_PER_PAGE),
                function (array $used) use ($workspaceId, $file): void {
                    PrepUsage::record($workspaceId, $file->user_id, null, 'prep_read', 'light', $used);
                });
            $text = mb_substr($read['text'], 0, (int) config('assist_prep.input_chars', 100000));
            $file->forceFill(['text' => $text, 'pages' => $pages, 'language' => DocumentText::language($text), 'status' => 'ready', 'error' => null])->save();
        } catch (ApiError $e) {
            $file->forceFill(['status' => 'failed', 'error' => $e->apiCode()])->save();
        } catch (Throwable $e) {
            $file->forceFill(['status' => 'failed', 'error' => $e instanceof RuntimeException && $e->getMessage() === DocumentText::PDF_PAGES_UNKNOWN ? 'pdf_pages_unknown' : 'file_unreadable'])->save();
        }
    }

    public function deleteLibraryFile(AssistLibraryFile $file): void
    {
        $this->files->erase($file->path);
        $file->delete();
    }

    /** Every prep, bubble and saved CV of [$user], with their originals (account deletion). */
    public function eraseAllOf(User $user): void
    {
        AssistPrep::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id)->get()->each(function (AssistPrep $prep): void {
            $this->eraseItems($prep);
            $prep->documents()->detach();
            $prep->forceDelete();
        });
        AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $user->id)->get()->each(fn (AssistLibraryFile $f) => $this->deleteLibraryFile($f));
    }

    // ---- Helpers ---------------------------------------------------------------------------------------------------

    /**
     * The type, size and bytes of an upload, or `422 file_type_not_supported` (also when its first bytes don't fit
     * its type) / `file_too_large`.
     *
     * @return array{0: string, 1: int, 2: string}
     */
    private function checkedUpload(UploadedFile $upload, int $workspaceId, int $userId): array
    {
        $type = DocumentText::type($upload->getClientMimeType(), $upload->getClientOriginalName());
        if ($type === null) {
            throw new ApiError(422, 'file_type_not_supported', 'Add a PDF, Word, text file or a photo.');
        }
        $size = (int) $upload->getSize();
        $limits = $this->limits->for($workspaceId, $userId);
        $mb = DocumentText::isImage($type) ? $limits['photo_mb'] : $limits['file_mb'];
        if ($size > $mb * 1024 * 1024) {
            throw new ApiError(422, 'file_too_large', 'This file is too large.', ['limit' => DocumentText::isImage($type) ? 'photo_mb' : 'file_mb', 'value' => $mb]);
        }
        $bytes = (string) file_get_contents((string) $upload->getRealPath());
        $type = DocumentText::sniff($bytes, $type) ?? throw new ApiError(422, 'file_type_not_supported', 'This file is not what its name says.');

        return [$type, $size, $bytes];
    }

    /**
     * The words of a Word or text file, read on the server before anything is stored: `422 file_too_large` for a Word
     * body that unpacks too large, `422 file_unreadable` when it can't be read or holds no words. Cut to what the build
     * reads at most.
     */
    private function serverText(string $bytes, string $type): string
    {
        try {
            $text = app(DocumentText::class)->read($bytes, $type, 'file')['text'];
        } catch (RuntimeException $e) {
            throw $e->getMessage() === DocumentText::WORD_TOO_LARGE
                ? new ApiError(422, 'file_too_large', 'This Word file is too large to read.', ['limit' => 'word_body_mb', 'value' => intdiv(DocumentText::MAX_WORD_BODY_BYTES, 1024 * 1024)])
                : new ApiError(422, 'file_unreadable', 'This file could not be read.');
        }
        if (trim($text) === '') {
            throw new ApiError(422, 'file_unreadable', 'This file has no words to read.');
        }

        return mb_substr($text, 0, (int) config('assist_prep.input_chars', 100000));
    }

    /** A bubble or saved CV read in the last this many minutes still counts as waiting (an older one was lost). */
    private const READ_STALE_MINUTES = 15;

    /**
     * Creates a row that waits to be read, while the person has fewer than `assist_prep.queued.reads` waiting; else
     * `429 prep_busy`.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @return T
     */
    private function whileFewReading(int $userId, callable $create): mixed
    {
        return $this->locked($userId, function () use ($userId, $create): mixed {
            $since = now()->subMinutes(self::READ_STALE_MINUTES);
            $waiting = AssistPrepItem::query()->withoutGlobalScopes()->where('user_id', $userId)->where('status', 'reading')->where('updated_at', '>', $since)->count()
                + AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $userId)->where('status', 'reading')->where('updated_at', '>', $since)->count();
            $max = (int) config('assist_prep.queued.reads', 3);
            if ($waiting >= $max) {
                throw new ApiError(429, 'prep_busy', 'Wait until your other files are read.', ['limit' => 'queued_reads', 'value' => $max]);
            }

            return $create();
        });
    }

    /**
     * Runs [$work] holding the person's Get ready lock (so two requests at once can't both pass a count); `429
     * prep_busy` when it can't be had within a few seconds.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(int $userId, callable $work): mixed
    {
        try {
            return Cache::lock('assist-prep:'.$userId, 30)->block(5, $work);
        } catch (LockTimeoutException) {
            throw new ApiError(429, 'prep_busy', 'Try again in a moment.');
        }
    }

    /** What reading one page or one photo may cost at most, in US cents (Haiku: its text and image tokens, its answer). */
    private const READ_CENTS_PER_PAGE = 0.12;

    /** What one digest may cost at most, in US cents (Haiku: about 25,000 tokens read, 1,000 written). */
    private const DIGEST_CENTS = 3.0;

    /**
     * Before a model reads [$bytes] of [$type]: a PDF's real page count from qpdf (`422 pdf_pages_unknown` when it
     * can't be counted), within the plan's pages; a photo's pixels from its header (`422 photo_too_large`); and what the
     * reading may cost within the month's prep budget (`402 budget_exhausted`). Returns the PDF's pages.
     */
    private function checkedForModel(string $bytes, string $type, int $workspaceId, int $userId): ?int
    {
        if (! DocumentText::needsModel($type)) {
            return null;
        }
        $pages = null;
        if ($type === DocumentText::PDF) {
            $pages = app(PdfTool::class)->pages($bytes);
            if ($pages === null) {
                throw new ApiError(422, 'pdf_pages_unknown', 'This PDF could not be read.');
            }
            $this->limits->assertBelow($workspaceId, $userId, 'pages', $pages - 1);
        } else {
            $pixels = DocumentText::photoPixels($bytes);
            $max = (int) config('assist_prep.photo_max_pixels', DocumentText::MAX_PHOTO_PIXELS);
            if ($pixels === null) {
                throw new ApiError(422, 'file_unreadable', 'This picture could not be opened.');
            }
            if ($pixels > $max) {
                throw new ApiError(422, 'photo_too_large', 'This picture is too large.', ['limit' => 'photo_pixels', 'value' => $max]);
            }
        }
        $this->limits->assertBudget($workspaceId, $userId, ($pages ?? 1) * self::READ_CENTS_PER_PAGE);

        return $pages;
    }

    /** @param  array<string, mixed>  $attributes */
    private function newItem(AssistPrep $prep, string $section, string $kind, array $attributes): AssistPrepItem
    {
        $position = (int) $prep->items()->where('section', $section)->max('position');
        $first = ! $prep->items()->where('section', $section)->exists();

        return $prep->items()->create([
            'workspace_id' => $prep->workspace_id, 'user_id' => $prep->user_id, 'section' => $section, 'kind' => $kind,
            'position' => $first ? 0 : $position + 1, 'status' => 'ready', ...$attributes,
        ]);
    }

    /** A read text: kept (cut to what the build reads at most) and tagged; when long, its digest follows on the queue. */
    private function storeText(AssistPrepItem $item, string $text): void
    {
        $text = mb_substr($text, 0, (int) config('assist_prep.input_chars', 100000));
        $item->forceFill(['text' => $text, 'digest' => null, 'language' => DocumentText::language($text), 'tokens' => Pricing::estimateTokens($text), 'status' => 'ready', 'error' => null])->save();
        $this->queueDigest($item);
    }

    /** Puts a long bubble's digest on the prep queue (the request never waits for a model). */
    private function queueDigest(AssistPrepItem $item): AssistPrepItem
    {
        if ($item->status === 'ready' && $item->digest === null && (int) $item->tokens > (int) config('assist_prep.digest_over_tokens', 8000)) {
            ReadAssistPrepItemJob::dispatch($item->id, digest: true);
        }

        return $item;
    }

    private function original(string $path, string $aad): ?string
    {
        try {
            $plain = $this->files->decryptToMemory($path, $aad);
        } catch (Throwable) {
            return null;
        }
        $plain->rewind();
        $bytes = '';
        while (! $plain->eof()) {
            $bytes .= $plain->fread(1 << 20);
        }

        return $bytes;
    }

    /** @return list<array{q: string, answer: string}> the answers the person wrote, kept as written */
    private function ownAnswers(AssistPrep $prep): array
    {
        $out = [];
        foreach ((array) (($prep->prep_result ?? [])['questions'] ?? []) as $question) {
            if (($question['own'] ?? false) === true) {
                $out[] = ['q' => (string) $question['q'], 'answer' => (string) $question['answer']];
            }
        }

        return $out;
    }

    private function uiLanguage(AssistPrep $prep): string
    {
        $user = User::query()->find($prep->user_id);

        return $user instanceof User ? StorageAlerts::language($user) : 'en';
    }

    /** The project's brief and memory, for a client meeting that uses it. */
    private function project(AssistPrep $prep): ?string
    {
        if (! $prep->use_project || $prep->client_id === null || $prep->meeting_type === 'interview') {
            return null;
        }
        $client = Client::query()->withoutGlobalScopes()->where('user_id', $prep->user_id)->find($prep->client_id);
        if (! $client instanceof Client) {
            return null;
        }
        try {
            return app(ClientWorkspace::class)->bundle($client, 3);
        } catch (Throwable) {
            return null;
        }
    }
}
