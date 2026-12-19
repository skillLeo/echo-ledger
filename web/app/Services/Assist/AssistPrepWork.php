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
use App\Models\User;
use App\Services\Assist\Http\Pricing;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Documents\DocumentText;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlerts;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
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

    /** A file or photo: kept encrypted; Word and text read at once, a PDF or a photo on the prep queue. */
    public function addFile(AssistPrep $prep, string $section, UploadedFile $upload): AssistPrepItem
    {
        [$type, $size] = $this->checkedUpload($upload, $prep->workspace_id, $prep->user_id);
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'files', $prep->items()->where('kind', 'file')->count());
        $bytes = (string) file_get_contents((string) $upload->getRealPath());
        $pages = $this->checkedForModel($bytes, $type, $prep->workspace_id, $prep->user_id);
        app(StorageAccount::class)->assertRoom($prep->user_id, $size);
        $item = $this->newItem($prep, $section, 'file', [
            'name' => mb_substr($upload->getClientOriginalName() ?: 'File', 0, 200), 'mime' => $type, 'size_bytes' => $size, 'pages' => $pages,
            'status' => DocumentText::needsModel($type) ? 'reading' : 'ready',
        ]);
        $relative = 'assist-prep/'.$prep->id.'/'.$item->id.'.elr';
        try {
            $this->files->encryptInto((string) $upload->getRealPath(), $relative, $item->id);
        } catch (Throwable $e) {
            $this->files->erase($relative);
            $item->delete();
            throw $e;
        }
        $item->forceFill(['path' => $relative])->save();
        if (DocumentText::needsModel($type)) {
            ReadAssistPrepItemJob::dispatch($item->id);
        } else {
            $this->fillText($item, app(DocumentText::class)->read($bytes, $type, $item->name ?? 'File')['text']);
        }

        return $item->refresh();
    }

    /** Reads a stored PDF or photo (on the prep queue): its text, its digest when long, billed to the prep. */
    public function readItem(AssistPrepItem $item): void
    {
        $bytes = $item->path !== null ? $this->original($item->path, $item->id) : null;
        if ($bytes === null) {
            $item->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();

            return;
        }
        try {
            $this->checkedForModel($bytes, (string) $item->mime, $item->workspace_id, $item->user_id);
            $read = app(DocumentText::class)->read($bytes, (string) $item->mime, (string) $item->name);
            if ($read['model'] !== null) {
                PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', ['model' => $read['model'], 'tokens' => (array) $read['tokens']]);
            }
            $pages = $read['pages'];
            if ($pages !== null && $pages > $this->limits->for($item->workspace_id, $item->user_id)['pages'] && ! app(AssistPlans::class)->hasNoLimit($item->user_id)) {
                $item->forceFill(['status' => 'failed', 'error' => 'too_many_pages', 'pages' => $pages])->save();

                return;
            }
            $item->forceFill(['pages' => $pages ?? $item->pages]);
            $this->fillText($item, $read['text']);
        } catch (ApiError $e) {
            $item->forceFill(['status' => 'failed', 'error' => $e->apiCode()])->save();
        } catch (Throwable $e) {
            Log::warning('A prep file could not be read', ['item' => $item->id, 'error' => $e::class]);
            if ($e instanceof AssistPrepFailed && $e->usage !== null) {
                PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $e->usage, 'error');
            }
            $item->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();
        }
    }

    /** A voice note's words; the audio is gone when this returns. Its minutes count as transcription minutes. */
    public function addVoice(AssistPrep $prep, string $section, UploadedFile $audio, ?Device $device): AssistPrepItem
    {
        // Counted as they are added (deleting one gives none back): per prep, and per person per month across preps.
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'voice_notes', $prep->voice_notes_added);
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'voice_notes_month', $this->limits->voiceNotesThisMonth($prep->user_id));
        // The minutes count as transcription minutes; a plan with minutes stops at its limit (403 budget_exceeded). A plan
        // with none (Free) has only its voice notes per prep, at most 3 minutes each.
        $plans = app(PlanLimits::class);
        if ((float) ($plans->limit($prep->workspace_id, 'monthly_minutes', $prep->user_id) ?? 0) > 0) {
            $plans->assertMinutes($prep->workspace_id, $prep->user_id);
        }
        $heard = app(PrepVoice::class)->transcribe($audio);
        $item = $this->newItem($prep, $section, 'voice', [
            'text' => $heard['text'], 'duration_ms' => $heard['duration_ms'], 'name' => mb_substr($audio->getClientOriginalName() ?: 'Voice note', 0, 200),
            'language' => $heard['language'] ?? DocumentText::language($heard['text']), 'tokens' => Pricing::estimateTokens($heard['text']),
        ]);
        $prep->increment('voice_notes_added');
        $engine = SttProviderKey::tryFrom($heard['engine']);
        if ($engine !== null) {
            app(UsageLedger::class)->recordVoiceNote($prep->user_id, $prep->workspace_id, $device?->id, $item->id, $engine, $heard['duration_ms'], $heard['billed_ms']);
        }

        return $item;
    }

    /** The saved CV, copied into the prep (replacing the CV later leaves the prep as it is). */
    public function addSaved(AssistPrep $prep, string $section, AssistLibraryFile $file): AssistPrepItem
    {
        return $this->newItem($prep, $section, 'saved_cv', [
            'text' => $file->text, 'name' => $file->name, 'mime' => $file->mime, 'pages' => $file->pages, 'library_file_id' => $file->id,
            'language' => $file->language, 'status' => $file->status === 'ready' ? 'ready' : 'failed', 'error' => $file->status === 'ready' ? null : 'file_unreadable',
            'tokens' => Pricing::estimateTokens((string) $file->text),
        ]);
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

        return $item;
    }

    public function deleteItem(AssistPrepItem $item): void
    {
        $this->files->erase($item->path);
        $item->delete();
    }

    // ---- Preparing -------------------------------------------------------------------------------------------------

    /** Get ready: the tier the plan allows, on the prep queue. A new Get ready starts the corrections again. */
    public function prepare(AssistPrep $prep, ?string $tier): void
    {
        $tier = $this->limits->tierFor($prep->workspace_id, $prep->user_id, $tier);
        $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        $notice = null;
        if ($tier !== 'light' && $this->limits->saving($prep->workspace_id, $prep->user_id)) {
            [$tier, $notice] = ['light', 'prep_light_to_save'];
        }
        $prep->forceFill(['prep_status' => 'building', 'prep_tier' => $tier, 'prep_error' => null, 'prep_notice' => $notice, 'corrections_used' => 0])->save();
        BuildAssistPrepJob::dispatch($prep->id, 'build');
    }

    /** "Something wrong? Tell me": on Light, from the prep budget; at most `assist_prep.corrections` per Get ready. */
    public function correct(AssistPrep $prep, string $text): void
    {
        if (! is_array($prep->prep_result) || ! in_array($prep->prep_status, ['ready', 'failed'], true)) {
            throw new ApiError(409, 'prep_not_ready', 'Get ready first.');
        }
        if ($prep->corrections_used >= (int) config('assist_prep.corrections', 5)) {
            throw new ApiError(429, 'corrections_used', 'Press Get ready again.', ['limit' => 'corrections', 'value' => (int) config('assist_prep.corrections', 5)]);
        }
        $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        $prep->forceFill(['prep_status' => 'building', 'prep_error' => null, 'corrections_used' => $prep->corrections_used + 1])->save();
        BuildAssistPrepJob::dispatch($prep->id, 'correct', mb_substr(trim($text), 0, 2000));
    }

    /** Runs a build or a correction (BuildAssistPrepJob). */
    public function build(AssistPrep $prep, string $mode, ?string $correction = null): void
    {
        $items = $prep->items()->get();
        $own = $this->ownAnswers($prep);
        $input = AssistPrepBuild::input($prep, $items, $this->uiLanguage($prep), $own, $this->project($prep));
        $correcting = $mode === 'correct' && is_array($prep->prep_result);
        $tier = $correcting ? 'light' : ($prep->prep_tier ?? 'light');
        $model = PrepLimits::model($tier);
        $kind = $correcting ? 'prep_update' : 'prep_build';
        try {
            $ai = app(AssistPrepAi::class);
            $answer = $correcting ? $ai->correct((array) $prep->prep_result, (string) $correction, $input, $model) : $ai->build($input, $model);
        } catch (AssistPrepFailed $e) {
            if ($e->usage !== null) {
                PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier, $e->usage, 'error');
            } else {
                PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier, ['model' => $model, 'tokens' => ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0]], 'error');
            }
            $prep->forceFill(['prep_status' => 'failed', 'prep_error' => $e->code()])->save();

            return;
        }
        PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier, $answer);
        $result = AssistPrepBuild::clean($answer['data'], $input, $own);
        AssistPrepBuild::writeBack($prep, $result);
        $prep->forceFill([
            'prep_status' => 'ready', 'prep_result' => $result, 'prep_pack' => AssistPrepBuild::pack($prep, $result), 'prep_model' => $answer['model'],
            'prep_built_at' => now(), 'prep_error' => null, 'prep_input_hash' => AssistPrepBuild::inputHash($items, $prep->my_name),
        ])->save();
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
            'prep_input_hash', 'corrections_used', 'armed_until', 'delete_after', 'keep']);
        $copy->forceFill(['status' => 'draft', 'scheduled_at' => null, 'prep_status' => 'none', 'corrections_used' => 0])->save();
        foreach ($prep->items()->get() as $item) {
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
        [$type, $size] = $this->checkedUpload($upload, $workspaceId, $userId);
        $this->limits->assertBelow($workspaceId, $userId, 'saved_cvs', AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $userId)->count());
        $this->checkedForModel((string) file_get_contents((string) $upload->getRealPath()), $type, $workspaceId, $userId);
        app(StorageAccount::class)->assertRoom($userId, $size);
        $file = AssistLibraryFile::query()->withoutGlobalScopes()->create([
            'workspace_id' => $workspaceId, 'user_id' => $userId, 'kind' => 'cv', 'name' => mb_substr($upload->getClientOriginalName() ?: 'CV', 0, 200),
            'mime' => $type, 'size_bytes' => $size, 'status' => DocumentText::needsModel($type) ? 'reading' : 'ready',
        ]);
        $relative = 'assist-library/'.$userId.'/'.$file->id.'.elr';
        try {
            $this->files->encryptInto((string) $upload->getRealPath(), $relative, $file->id);
        } catch (Throwable $e) {
            $this->files->erase($relative);
            $file->delete();
            throw $e;
        }
        $file->forceFill(['path' => $relative])->save();
        if (DocumentText::needsModel($type)) {
            ReadAssistPrepItemJob::dispatch($file->id, library: true);
        } else {
            $text = app(DocumentText::class)->read((string) file_get_contents((string) $upload->getRealPath()), $type, $file->name)['text'];
            $file->forceFill(['text' => $text, 'language' => DocumentText::language($text)])->save();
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
        try {
            $this->checkedForModel($bytes, $file->mime, $file->workspace_id, $file->user_id);
            $read = app(DocumentText::class)->read($bytes, $file->mime, $file->name);
            if ($read['model'] !== null) {
                PrepUsage::record($file->workspace_id, $file->user_id, null, 'prep_read', 'light', ['model' => $read['model'], 'tokens' => (array) $read['tokens']]);
            }
            $file->forceFill(['text' => $read['text'], 'pages' => $read['pages'], 'language' => DocumentText::language($read['text']), 'status' => 'ready', 'error' => null])->save();
        } catch (ApiError $e) {
            $file->forceFill(['status' => 'failed', 'error' => $e->apiCode()])->save();
        } catch (Throwable) {
            $file->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();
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
     * The type and size of an upload, or `422 file_type_not_supported` / `file_too_large`.
     *
     * @return array{0: string, 1: int}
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

        return [$type, $size];
    }

    /** What reading one page or one photo may cost at most, in US cents (Haiku: its text and image tokens, its answer). */
    private const READ_CENTS_PER_PAGE = 0.12;

    /**
     * Before a model reads [$bytes] of [$type]: a PDF's real page count (`422 pdf_pages_unknown` when its page tree
     * can't be read), within the plan's pages; a photo's pixels from its header (`422 photo_too_large`); and what the
     * reading may cost within the month's prep budget (`402 budget_exhausted`). Returns the PDF's pages.
     */
    private function checkedForModel(string $bytes, string $type, int $workspaceId, int $userId): ?int
    {
        if (! DocumentText::needsModel($type)) {
            return null;
        }
        $pages = null;
        if ($type === DocumentText::PDF) {
            $pages = DocumentText::pdfPages($bytes);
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

    /** A read text: kept, tagged and, when long, also a digest the build reads instead. */
    private function fillText(AssistPrepItem $item, string $text): void
    {
        $tokens = Pricing::estimateTokens($text);
        $digest = null;
        if ($tokens > (int) config('assist_prep.digest_over_tokens', 8000)) {
            try {
                // Within the prep budget only, from at most what the build reads; without it the build reads the text.
                $this->limits->assertBudget($item->workspace_id, $item->user_id);
                $short = app(AssistPrepAi::class)->digest(mb_substr($text, 0, (int) config('assist_prep.input_chars', 100000)));
                PrepUsage::record($item->workspace_id, $item->user_id, $item->assist_prep_id, 'prep_read', 'light', $short);
                $digest = $short['text'];
            } catch (Throwable) {
                $digest = null;
            }
        }
        $item->forceFill(['text' => $text, 'digest' => $digest, 'language' => DocumentText::language($text), 'tokens' => $tokens, 'status' => 'ready', 'error' => null])->save();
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
