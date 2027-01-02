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
use App\Services\Usage\AiOff;
use App\Services\Usage\AiRest;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Support\PictureMetadata;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Get ready's work (V23-14, docs/API_ASSIST.md "Preps"): adding and reading bubbles, the saved CVs, preparing on the
 * prep queue, corrections, edited answers, copies and erasing. The controllers check who asks; this does the rest.
 */
final class AssistPrepWork
{
    /**
     * What this server's Get ready does beyond 1.9.0-t, as `call_assistant.server_features` in GET /api/me/entitlements:
     * the apps offer it only where it is listed. `prep_voice_words` (since 1.10.2): POST …/voice-words.
     */
    public const SERVER_FEATURES = ['prep_voice_words'];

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
     * Reads part [$part] of a stored PDF, or a photo (on the prep queue, one job per part): each part within the
     * month's budget for its own pages just before its model call, billed to the prep, and kept on the bubble, so a
     * part that fails is never paid twice when it is read again. The last part joins them; a long text's digest
     * follows on the queue.
     */
    public function readItem(AssistPrepItem $item, int $part = 0): void
    {
        $this->readStored($item, $item->workspace_id, $item->assist_prep_id, $part, false, function (string $text, ?int $pages) use ($item): void {
            $item->forceFill(['pages' => $pages ?? $item->pages, 'read_parts' => null]);
            $this->storeText($item, $text);
        });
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
        $this->assertVoiceMonth($prep);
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

    /**
     * Words spoken into a field (POST …/voice-words): a box of the composer or a quick question's answer, for the person
     * to read and change first. Heard as a voice note is, with its refusals, its minutes and one of the person's month's voice notes (PrepLimits::
     * reserveVoiceWords, just before the engine is asked), but nothing is added to the prep: no bubble, none of its own
     * voice notes, nothing its preparation was built from. The audio is gone when this returns; the words are not kept.
     */
    public function voiceWords(AssistPrep $prep, UploadedFile $audio, ?Device $device): string
    {
        $this->assertVoiceMonth($prep);
        $heard = app(PrepVoice::class)->transcribe($audio, fn () => $this->limits->reserveVoiceWords($prep));
        $engine = SttProviderKey::tryFrom($heard['engine']);
        if ($engine !== null) {
            app(UsageLedger::class)->recordVoiceWords($prep->user_id, $prep->workspace_id, $device?->id, $engine, $heard['billed_ms']);
        }

        return $heard['text'];
    }

    /**
     * A quick refusal before decoding, for a voice note and for words spoken alike: the person's month of voice notes,
     * then the plan's minutes (they count as transcription minutes; a plan with minutes stops at its limit, `403
     * budget_exceeded`; a plan with none, Free, has only its voice notes, at most 3 minutes each). The reservation just
     * before the engine is asked is what counts.
     */
    private function assertVoiceMonth(AssistPrep $prep): void
    {
        $this->limits->assertBelow($prep->workspace_id, $prep->user_id, 'voice_notes_month', $this->limits->voiceNotesThisMonth($prep->user_id));
        $plans = app(PlanLimits::class);
        if ((float) ($plans->limit($prep->workspace_id, 'monthly_minutes', $prep->user_id) ?? 0) > 0) {
            $plans->assertMinutes($prep->workspace_id, $prep->user_id);
        }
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
        // Since V23-15: within the month's Get ready builds (a Best one counts 2.5; Standard when only that fits).
        $tier = $this->limits->tierWithinBuilds($prep->workspace_id, $prep->user_id, $tier);
        $this->limits->assertBudget($prep->workspace_id, $prep->user_id);
        $notice = null;
        if ($tier !== 'light' && $this->limits->saving($prep->workspace_id, $prep->user_id)) {
            [$tier, $notice] = ['light', 'prep_light_to_save'];
        }
        $build = $this->startBuilding($prep, ['prep_tier' => $tier, 'prep_notice' => $notice, 'corrections_used' => 0]);
        BuildAssistPrepJob::dispatch($prep->id, 'build', null, $build, $prep->user_id);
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
        $build = $this->startBuilding($prep, ['corrections_used' => $prep->corrections_used + 1]);
        BuildAssistPrepJob::dispatch($prep->id, 'correct', mb_substr(trim($text), 0, 2000), $build, $prep->user_id);
    }

    /** A build stuck this long (its job lost) no longer holds the prep. */
    private const BUILD_STALE_MINUTES = 10;

    /**
     * Marks [$prep] building with [$fields], atomically: refused with `409 prep_building` when it already is, and with
     * `429 prep_busy` when the person has `assist_prep.queued.builds` other preps being prepared.
     *
     * @param  array<string, mixed>  $fields
     */
    private function startBuilding(AssistPrep $prep, array $fields): string
    {
        // A new id for this build: a job of an earlier build that timed out (still queued, or running late) finds
        // another id and neither builds nor writes.
        // Its time is now's (the queue's wait is measured from it, PrepUsage's `queue_ms`).
        $build = (string) Str::ulid(now());
        $this->locked($prep->user_id, function () use ($prep, $fields, $build): void {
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
            if ($mine()->whereNot($live)->toBase()->update(['prep_status' => 'building', 'prep_error' => null, 'prep_build_id' => $build, ...$fields, 'updated_at' => now()]) !== 1) {
                throw $busy;
            }
        });
        $prep->refresh();

        return $build;
    }

    /**
     * Runs a build or a correction (BuildAssistPrepJob), within the month's budget just before the model is asked. The
     * result is written only while the prep still exists and is still being built (a prep deleted meanwhile stays
     * deleted, with nothing written back).
     */
    public function build(AssistPrep $prep, string $mode, ?string $correction = null, ?string $build = null): void
    {
        $build ??= $prep->prep_build_id;
        $waited = self::queueWait($build);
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
            $this->finish($prep->id, $build, fn (AssistPrep $fresh) => $fresh->forceFill(['prep_status' => 'failed', 'prep_error' => $e->apiCode()]));

            return;
        }
        try {
            $ai = app(AssistPrepAi::class);
            $answer = $correcting ? $ai->correct((array) $prep->prep_result, (string) $correction, $input, $model) : $ai->build($input, $model);
        } catch (AssistPrepFailed $e) {
            PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier,
                $e->usage ?? ['model' => $model, 'tokens' => ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0]], 'error', $waited);
            $this->finish($prep->id, $build, fn (AssistPrep $fresh) => $fresh->forceFill(['prep_status' => 'failed', 'prep_error' => $e->code()]));

            return;
        }
        PrepUsage::record($prep->workspace_id, $prep->user_id, $prep->id, $kind, $tier, $answer, latency: $waited);
        $result = AssistPrepBuild::clean($answer['data'], $input, $own, $correcting ? (string) $correction : '');
        $this->finish($prep->id, $build, function (AssistPrep $fresh) use ($result, $answer, $items, $version): void {
            // As they are now: one may have been saved while the model wrote.
            $result = AssistPrepBuild::withOwnAnswers($result, $fresh->prep_result['questions'] ?? []);
            AssistPrepBuild::writeBack($fresh, $result);
            $fresh->forceFill([
                'prep_status' => 'ready', 'prep_result' => $result, 'prep_pack' => AssistPrepBuild::pack($fresh, $result), 'prep_model' => $answer['model'],
                'prep_built_at' => now(), 'prep_error' => null, 'prep_input_hash' => AssistPrepBuild::inputHash($items, $fresh->my_name),
                'prep_items_version' => $version,
            ]);
        });
    }

    /**
     * How long build [$build] waited on the prep queue (V23-31): from its id's time (startBuilding) to now, in ms.
     *
     * @return array{queue_ms: int}|null
     */
    private static function queueWait(?string $build): ?array
    {
        if ($build === null || ! Ulid::isValid($build)) {
            return null;
        }
        $queued = Carbon::instance(Ulid::fromString($build)->getDateTime());

        return ['queue_ms' => max(0, (int) round($queued->diffInMilliseconds(now())))];
    }

    /**
     * Writes a build's outcome to the prep, locked, only while it is not deleted, still `building`, and building this
     * build ([$build]: a later Get ready gave it another).
     *
     * @param  callable(AssistPrep): mixed  $fill
     */
    private function finish(string $prepId, ?string $build, callable $fill): void
    {
        DB::transaction(function () use ($prepId, $build, $fill): void {
            $fresh = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->find($prepId);
            if (! $fresh instanceof AssistPrep || $fresh->prep_status !== 'building' || $fresh->prep_build_id !== $build) {
                return;
            }
            $fill($fresh);
            $fresh->save();
        });
    }

    /** One prepared answer in the person's own words, kept as "Your words" (no model call). */
    public function editAnswer(AssistPrep $prep, int $index, string $text): void
    {
        $asked = $prep->prep_result['questions'][$index]['q'] ?? null;
        DB::transaction(function () use ($prep, $index, $text, $asked): void {
            // The preparation as it is now, under its lock: an answer changed on another device at this moment stays, and an
            // answer never lands under another question of a preparation made again meanwhile.
            $now = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->find($prep->id);
            $result = is_array($now?->prep_result) ? $now->prep_result : null;
            if ($now === null || $result === null || ! isset($result['questions'][$index]) || ($result['questions'][$index]['q'] ?? null) !== $asked) {
                throw new NotFoundHttpException;
            }
            $result['questions'][$index]['answer'] = mb_substr(trim($text), 0, 900);
            $result['questions'][$index]['own'] = true;
            $now->forceFill(['prep_result' => $result, 'prep_pack' => AssistPrepBuild::pack($now, $result)])->save();
            $prep->setRawAttributes($now->getAttributes(), true);
        });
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

    /**
     * "Save this CV for next time?" on the console: a CV file of a prep, already read, kept as a saved CV with its words,
     * so it is never read or paid for again. Its original is copied (re-encrypted for the saved CV); the prep's bubble
     * stays as it is. `422 file_unreadable` when the bubble is not a read file; the plan's saved CVs and the storage
     * are checked as for an upload.
     */
    public function saveItemAsCv(AssistPrepItem $item): AssistLibraryFile
    {
        if ($item->kind !== 'file' || $item->status !== 'ready' || $item->path === null || trim((string) $item->text) === '') {
            throw new ApiError(422, 'file_unreadable', 'This file could not be read.');
        }
        $userId = $item->user_id;
        $this->limits->assertBelow($item->workspace_id, $userId, 'saved_cvs', AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $userId)->count());
        app(StorageAccount::class)->assertRoom($userId, (int) $item->size_bytes);
        $plain = RecordingFiles::tempPath('cv');
        try {
            $this->files->decryptToFile($item->path, $plain, $item->id);
            $file = AssistLibraryFile::query()->withoutGlobalScopes()->create([
                'workspace_id' => $item->workspace_id, 'user_id' => $userId, 'kind' => 'cv', 'name' => mb_substr((string) ($item->name ?: 'CV'), 0, 200),
                'mime' => $item->mime, 'size_bytes' => $item->size_bytes, 'pages' => $item->pages, 'status' => 'ready',
                'text' => (string) $item->text, 'language' => $item->language ?? DocumentText::language((string) $item->text),
            ]);
            $relative = 'assist-library/'.$userId.'/'.$file->id.'.elr';
            try {
                $this->files->encryptInto($plain, $relative, $file->id);
            } catch (Throwable $e) {
                $this->files->erase($relative);
                $file->delete();
                throw $e;
            }
            $file->forceFill(['path' => $relative])->save();

            return $file->refresh();
        } catch (ApiError $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('A prep CV could not be saved', ['id' => $item->id, 'error' => $e::class]);
            throw new ApiError(422, 'file_unreadable', 'This file could not be read.');
        } finally {
            @unlink($plain);
        }
    }

    /** As readItem(), for a saved CV (billed with no prep). */
    public function readLibraryFile(AssistLibraryFile $file, int $part = 0): void
    {
        // A saved CV outlives the workspace it was saved in: then it is read under the person's current one, or any
        // workspace of theirs; with none, it can't be billed and is not read.
        $workspaceId = $file->workspace_id ?? $this->workspaceOf($file->user_id);
        if ($workspaceId === null) {
            $file->forceFill(['status' => 'failed', 'error' => 'file_unreadable', 'read_parts' => null])->save();

            return;
        }
        $this->readStored($file, $workspaceId, null, $part, true, function (string $text, ?int $pages) use ($file): void {
            $text = mb_substr($text, 0, (int) config('assist_prep.input_chars', 100000));
            $file->forceFill(['text' => $text, 'pages' => $pages, 'language' => DocumentText::language($text), 'status' => 'ready', 'error' => null,
                'read_parts' => null])->save();
        });
    }

    /** A workspace of [$userId]'s to bill to: their current one, else their first; null when they have none. */
    private function workspaceOf(int $userId): ?int
    {
        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return null;
        }
        $id = $user->current_workspace_id ?? $user->workspaces()->orderBy('workspaces.id')->value('workspaces.id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Reads one part of a stored PDF or photo for [$row] (a bubble or a saved CV): see readItem(). [$done] gets the
     * whole text and the page count after the last part.
     *
     * @param  callable(string, int|null): void  $done
     */
    private function readStored(AssistPrepItem|AssistLibraryFile $row, int $workspaceId, ?string $prepId, int $part, bool $library, callable $done): void
    {
        // The parts read so far stay (paid for): a part job run again, by `queue:retry`, starts after them.
        $failed = fn (string $code) => $row->forceFill(['status' => 'failed', 'error' => $code])->save();
        $bytes = $row->path !== null ? $this->original($row->path, $row->id) : null;
        if ($bytes === null) {
            $failed('file_unreadable');

            return;
        }
        $spent = function (array $used) use ($workspaceId, $row, $prepId): void {
            PrepUsage::record($workspaceId, $row->user_id, $prepId, 'prep_read', 'light', $used);
        };
        try {
            $type = (string) $row->mime;
            $pages = $this->checkedForModel($bytes, $type, $workspaceId, $row->user_id, budget: false);
            $reader = app(DocumentText::class);
            if ($type !== DocumentText::PDF || (int) $pages <= DocumentText::partPages()) {
                $this->limits->assertBudget($workspaceId, $row->user_id, self::readCents($pages ?? 1));
                $done($reader->read($bytes, $type, (string) $row->name, $spent)['text'], $pages);

                return;
            }
            $parts = DocumentText::pdfParts((int) $pages);
            $read = (array) ($row->read_parts ?? []);
            if (! isset($parts[$part])) {
                $failed('file_unreadable');

                return;
            }
            if (! array_key_exists((string) $part, $read)) {
                [$from, $to] = $parts[$part];
                $this->limits->assertBudget($workspaceId, $row->user_id, self::readCents($to - $from + 1));
                $result = $reader->readPdfPart($bytes, $from, $to, (string) $row->name);
                $spent(['model' => $result['model'], 'tokens' => $result['tokens']]);
                $read[(string) $part] = $result['text'];
                $row->forceFill(['read_parts' => $read])->save();
            }
            if ($part + 1 < count($parts)) {
                ReadAssistPrepItemJob::dispatch($row->id, library: $library, part: $part + 1);

                return;
            }
            $texts = [];
            foreach (array_keys($parts) as $index) {
                $texts[] = trim((string) ($read[(string) $index] ?? ''));
            }
            $done(trim(implode("\n\n", array_filter($texts, fn (string $t): bool => $t !== ''))), $pages);
        } catch (ApiError $e) {
            $failed($e->apiCode());
        } catch (Throwable $e) {
            Log::warning('A prep file could not be read', ['id' => $row->id, 'error' => $e::class]);
            if ($e instanceof AssistPrepFailed && $e->usage !== null) {
                PrepUsage::record($workspaceId, $row->user_id, $prepId, 'prep_read', 'light', $e->usage, 'error');
            }
            $failed(match (true) {
                // The AI answers nothing for now (AiRest): nothing is wrong with the file.
                $e instanceof AssistPrepFailed && $e->reason === AiRest::REASON => AiOff::CODE,
                $e instanceof RuntimeException && $e->getMessage() === DocumentText::PDF_PAGES_UNKNOWN => 'pdf_pages_unknown',
                default => 'file_unreadable',
            });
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
        if (DocumentText::isImage($type)) {
            // Kept as sent without what it says beyond its pixels (where it was taken); every check below reads it so.
            $size = PictureMetadata::stripFile((string) $upload->getRealPath());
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

    /** Input tokens a page (or a photo) may take when read: its picture and its text. */
    public const READ_TOKENS_PER_PAGE = 1600;

    /** What one digest may cost at most, in US cents (Haiku: about 25,000 tokens read, 1,000 written). */
    private const DIGEST_CENTS = 3.0;

    /**
     * What one model read of [$pages] pages may cost at most, in US cents: its input on the reading model and a whole
     * answer of `max_output_tokens.read`.
     */
    private static function readCents(int $pages): float
    {
        $micros = Pricing::bound(PrepLimits::model('light'), max(1, $pages) * self::READ_TOKENS_PER_PAGE, 0, (int) config('assist_prep.max_output_tokens.read', 16000));

        return $micros / 10_000;
    }

    /**
     * Before a model reads [$bytes] of [$type]: a PDF's real page count from qpdf (`503 pdf_not_set_up` without qpdf,
     * `422 pdf_pages_unknown` when it can't be counted), within the plan's pages; a photo's pixels from its header
     * (`422 photo_too_large`); and, with [$budget], what reading every part may cost within the month's prep budget
     * (`402 budget_exhausted`). Returns the PDF's pages.
     */
    private function checkedForModel(string $bytes, string $type, int $workspaceId, int $userId, bool $budget = true): ?int
    {
        if (! DocumentText::needsModel($type)) {
            return null;
        }
        $pages = null;
        if ($type === DocumentText::PDF) {
            $pdf = app(PdfTool::class);
            if (! $pdf->available()) {
                throw new ApiError(503, 'pdf_not_set_up', 'PDFs can\'t be read on the server yet.');
            }
            $pages = $pdf->pages($bytes);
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
        if ($budget) {
            $parts = $pages === null ? [[1, 1]] : DocumentText::pdfParts($pages);
            $this->limits->assertBudget($workspaceId, $userId, array_sum(array_map(fn (array $p): float => self::readCents($p[1] - $p[0] + 1), $parts)));
        }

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
