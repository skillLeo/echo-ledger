<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\MakePageDraftJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientPageDraft;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Draft\PageLines;
use App\Services\Madad\Reading\ReadForFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The door to a page after a call while it is prepared: its owner asks for it, looks at it, and it goes with its call. While the
 * pages are switched off for them there is no row, no job and no question. Nothing in here goes to the other side: the page that
 * does is made from the lines the owner looked at ([body]), by somebody else.
 *
 * @phpstan-import-type DraftBody from ClientPageDraft
 *
 * @phpstan-type Seen array{id: string, state: string, reason: string|null, languages: list<string>, page: DraftBody|null}
 */
final class PageDrafts
{
    public function __construct(
        private readonly PageSwitch $switch,
        private readonly InterfaceFlags $flags,
        private readonly ClientWorkspace $workspace,
        private readonly ReadForFacts $reading,
    ) {}

    /**
     * The owner wants a page for this call. Asked twice, also in the same second, it is one page and one question. One that failed
     * begins again, and so does one in other languages.
     *
     * @param  list<string>  $languages  one, or two when they do not speak the same: en, ar, ur
     * @return Seen|null null: there is no page for this call and this person
     */
    public function want(CaptureSession $session, User $owner, array $languages): ?array
    {
        $languages = array_values(array_unique(array_intersect($languages, Body::LANGUAGES)));
        $file = $this->fileOf($session, $owner);
        if ($file === null || $languages === [] || count($languages) > 2 || ! $this->mayMake($file, $owner)) {
            return null;
        }
        $draft = ClientPageDraft::query()->withoutGlobalScopes()->createOrFirst(['capture_session_id' => $session->id], [
            'workspace_id' => $file->workspace_id, 'user_id' => $owner->id, 'client_id' => $file->id, 'state' => 'waiting', 'languages' => implode(',', $languages), 'wanted_at' => now(),
        ]);
        $draft = DB::transaction(static function () use ($draft, $file, $languages): ClientPageDraft {
            $now = ClientPageDraft::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($draft->id);
            if ($now->state === 'failed' || $now->reason === 'who' || $now->languages !== implode(',', $languages) || $now->client_id !== $file->id) {
                $now->fill(['client_id' => $file->id, 'state' => 'waiting', 'reason' => null, 'languages' => implode(',', $languages), 'tries' => 0, 'rounds' => 0, 'text_hash' => null, 'body' => null, 'wanted_at' => now()])->save();
            }

            return $now;
        });
        in_array($draft->state, ['waiting', 'written'], true) ? MakePageDraftJob::dispatch($draft->id) : null;

        return self::seen($draft);
    }

    /** @return Seen|null */
    public function of(CaptureSession $session, User $owner): ?array
    {
        $file = $this->fileOf($session, $owner);
        $draft = $file === null || ! $this->switch->isOn($owner, (int) $file->workspace_id) ? null
            : ClientPageDraft::query()->withoutGlobalScopes()->where(['capture_session_id' => $session->id, 'client_id' => $file->id, 'user_id' => $owner->id])->first();

        return $draft === null ? null : self::seen($draft);
    }

    /**
     * What Body::checked makes a page of: only the lines the owner looked at and has no question left about.
     *
     * @param  list<string>  $lookedAt
     * @return array{people: list<array{id: string}>, points: list<array<string, mixed>>}|null
     */
    public function body(CaptureSession $session, User $owner, array $lookedAt): ?array
    {
        $seen = $this->of($session, $owner);

        return $seen === null || $seen['state'] !== 'ready' || $seen['page'] === null ? null : PageLines::body($seen['page']['lines'], $lookedAt);
    }

    /**
     * The pages in preparation of a file, for the export of its owner: what stands on them, what was left out and why.
     *
     * @return list<array{recording_id: string, lines: list<array<string, mixed>>, left_out: list<array<string, mixed>>}>
     */
    public static function kept(Client $file): array
    {
        return array_values(ClientPageDraft::query()->withoutGlobalScopes()->where(['client_id' => $file->id, 'user_id' => $file->user_id])->orderBy('id')->get()
            ->filter(static fn (ClientPageDraft $draft): bool => self::seen($draft)['page'] !== null)
            ->map(static fn (ClientPageDraft $draft): array => [
                'recording_id' => $draft->capture_session_id,
                'lines' => array_map(static fn (array $line): array => array_intersect_key($line, array_flip(['group', 'who', 'label', 'text', 'value', 'note'])), $draft->body['lines'] ?? []),
                'left_out' => array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['words', 'why'])), $draft->body['left_out'] ?? []),
            ])->all());
    }

    /** Whether a page may be made for this person now: the pages and the memory are on for them, and the AI notes are. */
    public function mayMake(Client $file, User $owner): bool
    {
        return config('madad.open') === true && $this->switch->isOn($owner, (int) $file->workspace_id) && $this->flags->active(InterfaceFlags::MD_PEOPLE, $owner, (int) $file->workspace_id) && $this->reading->mayAsk($file, $owner);
    }

    /** Transcript::saved: a page that was made from a call looks at its new words. */
    public static function wordsSaved(Transcript $transcript): void
    {
        if ($transcript->kind === TranscriptKind::Final && $transcript->status === TranscriptStatus::Completed && $transcript->wasChanged(['segments', 'status', 'kind'])) {
            self::look($transcript->capture_session_id);
        }
    }

    /**
     * CaptureSession::updated: a call that is another person's by now takes no page along. One that shows an earlier or a better
     * version of its words says so in no other way (Retranscriber::choose, as ReadForFacts::callChanged).
     */
    public static function callChanged(CaptureSession $session): void
    {
        if (! self::isOpen()) {
            return; // A page that stays behind is shown to nobody ([of]) and goes with its call.
        }
        if ($session->wasChanged('client_id')) {
            self::afterwards($session->id, static fn (string $id) => ClientPageDraft::query()->withoutGlobalScopes()->where('capture_session_id', $id)->delete());
        } elseif (array_keys($session->getChanges()) === ['updated_at'] || $session->wasChanged('final_provider')) {
            self::look($session->id);
        }
    }

    /** Somebody has the pages: while nobody has, saving a call costs not one question more (as ReadForFacts::isOpen). */
    private static function isOpen(): bool
    {
        $rule = config('madad.open') === true ? app(InterfaceFlags::class)->rules()[InterfaceFlags::MD_PAGE] ?? null : null;

        return $rule !== null && (InterfaceFlags::availabilityOf($rule) === 'everyone' || $rule->percent > 0 || ($rule->user_ids ?? []) !== [] || ($rule->workspace_ids ?? []) !== []);
    }

    /** One look at the words of a call that has a page. */
    private static function look(string $recordingId): void
    {
        if (self::isOpen()) {
            self::afterwards($recordingId, static function (string $id): void {
                $draft = ClientPageDraft::query()->withoutGlobalScopes()->where('capture_session_id', $id)->whereIn('state', ['waiting', 'written', 'ready'])->value('id');
                $draft === null ? null : MakePageDraftJob::dispatch($draft);
            });
        }
    }

    /** Saving a call never fails because of a page, and no word of it gets into a log. */
    private static function afterwards(string $recordingId, callable $do): void
    {
        DB::afterCommit(static function () use ($recordingId, $do): void {
            try {
                $do($recordingId);
            } catch (Throwable $e) {
                Log::warning('A page after a call was not told about its call', ['recording' => $recordingId, 'error' => $e::class]);
            }
        });
    }

    /** The file of the call, when both are this person's own and the call is not in the bin. */
    private function fileOf(CaptureSession $session, User $owner): ?Client
    {
        return (int) $session->user_id !== (int) $owner->id || $session->trashed() ? null : $this->workspace->projectOf($session);
    }

    /** @return Seen */
    private static function seen(ClientPageDraft $draft): array
    {
        // Lines that only one model has seen are shown to nobody.
        return ['id' => $draft->id, 'state' => $draft->state === 'written' ? 'waiting' : $draft->state, 'reason' => $draft->reason, 'languages' => explode(',', $draft->languages), 'page' => in_array($draft->state, ['ready', 'failed'], true) ? $draft->body : null];
    }
}
