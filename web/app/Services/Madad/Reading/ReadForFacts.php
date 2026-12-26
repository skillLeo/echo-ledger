<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\ReadForFactsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\DoubleCheck;
use App\Services\InterfaceFlags;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Spending;
use App\Services\ShortNoteCheck;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which calls are read for facts, and when (papers: ReadPapers). By itself only what is finished from now on: a call or voice note of the
 * person's own file, with the AI notes on and in their plan. One call of a file at a time, a minute after its words are
 * there, or when a second engine has heard the unsure ones. Old calls only when the person asks and has seen the price.
 *
 * @phpstan-import-type Going from CallReader
 */
final class ReadForFacts
{
    /** People correct a line or two right after a call; one question is enough for all of that. */
    private const WAIT_SECONDS = 60;

    /** Longer than this nobody waits for the second engine. */
    private const SECOND_HEARING_MINUTES = 15;

    /** A busy provider is asked again after so long. */
    public const BUSY_MINUTES = 10;

    /** A call that is taken out of the Inbox so soon is a new one; an older one the person asks for. */
    public const NEW_DAYS = 7;

    /** So many files the nightly look starts. The next night goes on after the last of them. */
    private const A_NIGHT = 200;

    private const LAST_FILE = 'madad-read-last-file';

    /** So many calls it looks at that nobody told us about. */
    private const MISSED = 2000;

    /** What an hour of talk costs, a little more than was measured. A sum the person sees first is never too low. */
    private const USD_AN_HOUR = 0.40;

    /** And what the shortest note costs: its question carries the whole instruction too. */
    private const USD_A_QUESTION = 0.03;

    public function __construct(
        private readonly InterfaceFlags $flags,
        private readonly ClientWorkspace $workspace,
        private readonly PlanLimits $plans,
        private readonly Workspaces $workspaces,
        private readonly Paying $paying,
        private readonly Spending $spending,
    ) {}

    /** Transcript::saved: a call has words now, or other ones. */
    public static function wordsSaved(Transcript $transcript): void
    {
        if ($transcript->kind !== TranscriptKind::Final || $transcript->status !== TranscriptStatus::Completed || ! self::isOpen()) {
            return;
        }
        $isNew = $transcript->wasChanged(['status', 'kind']) || ($transcript->wasRecentlyCreated && $transcript->getChanges() === []);
        $hasOthers = $transcript->wasChanged('segments');
        if ($isNew || $hasOthers) {
            self::later($transcript->capture_session_id, static fn (self $reading, CaptureSession $session) => $reading->heard($session, edited: $hasOthers));
        }
    }

    /**
     * CaptureSession::updated: a call was moved to another file, or shows other words. Whoever takes an earlier or a second
     * version of the words touches the recording only (Retranscriber::choose, TranscriptImprover).
     */
    public static function callChanged(CaptureSession $session): void
    {
        $isMoved = $session->wasChanged('client_id');
        $mayShowOthers = array_keys($session->getChanges()) === ['updated_at'] || $session->wasChanged('final_provider');
        if ((! $isMoved && ! $mayShowOthers) || ! self::isOpen()) {
            return;
        }
        $from = $isMoved ? $session->getOriginal('client_id') : null;
        self::later($session->id, static fn (self $reading, CaptureSession $now) => $isMoved ? $reading->moved($now, $from) : $reading->heard($now));
    }

    /** CaptureSession::forceDeleted: a call was deleted for good, whoever did it and whatever is switched off. */
    public static function callErased(CaptureSession $session): void
    {
        DB::afterCommit(static fn () => self::quietly($session->id, static fn () => ProjectFacts::callErased($session)));
    }

    /**
     * One job of the queue: one part of one call or paper, or one look at corrected words; then the next one of this file.
     *
     * @param  Going|null  $going
     * @param  bool  $look  corrected words only: no call is read before its time because of them
     */
    public function next(string $clientId, int $workspaceId, int $userId, ?array $going = null, bool $look = false): void
    {
        $file = Client::acrossPeople()->whereKey($clientId)->where(['workspace_id' => $workspaceId, 'user_id' => $userId])->first();
        $person = User::query()->find($userId);
        if ($file === null || $person === null || ! self::isOpen() || ! $this->flags->active(InterfaceFlags::MD_PEOPLE, $person, $workspaceId) || ! $this->records($person, $workspaceId)) {
            return;
        }
        $door = ProjectFacts::of($clientId, $workspaceId, $userId);
        $next = $going === null ? $door->nextToRead() : self::ofPart($going['taken']['links']);
        if (isset($next['paper_id'])) {
            $why = $look || ! $this->mayAsk($file, $person) ? 'later' : app(ReadPapers::class)->read($door, $file, $person, $next['paper_id'], $going);
            // One that costs more than is left stops nothing: the next one may be smaller.
            in_array($why, ['later', 'key', 'busy'], true) ? null : $this->goOn($door, $file);
            $why === 'busy' ? self::start($file, self::BUSY_MINUTES * 60) : null;

            return;
        }
        $session = $next === null ? null : $this->ofFile($file, $next['recording_id']);
        $transcript = $session?->finalTranscript()->first();
        if ($next === null || ($look && ! $next['edited']) || $session === null || $transcript === null || $transcript->id !== $next['transcript_id'] || $transcript->status !== TranscriptStatus::Completed) {
            return;
        }
        $isLater = false;
        if ($next['edited']) {
            try {
                app(CallReader::class)->lookAgain($door, $file, $person, $session, $transcript);
            } catch (Throwable $e) {
                // One call never stops the others of its file. The error can hold a line of it.
                Log::warning('Corrected words were not looked at', ['recording' => $session->id, 'error' => $e::class]);
                $isLater = $door->couldNotLook($session->id, $transcript->id);
            }
        } else {
            if (! $this->mayAsk($file, $person)) {
                return;
            }
            if ($going === null && $this->isHeardAgain($transcript)) {
                self::start($file, self::WAIT_SECONDS);

                return;
            }
            $why = app(CallReader::class)->read($door, $file, $person, $session, $transcript, $going);
            if ($why !== null && in_array($why, ['money', 'key', 'busy'], true)) {
                // The next one would not be answered either.
                $why === 'busy' ? self::start($file, self::BUSY_MINUTES * 60) : null;

                return;
            }
        }
        if (! $this->goOn($door, $file) && $isLater) {
            self::start($file, self::BUSY_MINUTES * 60, look: true);
        }
    }

    /** The next one of this file, if there is one. */
    private function goOn(ProjectFacts $door, Client $file): bool
    {
        $then = $door->nextToRead();
        $then === null ? null : self::start($file, look: $then['edited']);

        return $then !== null;
    }

    /**
     * What a next part belongs to, as `nextToRead` says it.
     *
     * @param  array<string, string>  $links
     * @return array{recording_id: string, transcript_id: string, edited: false}|array{paper_id: string, edited: false}
     */
    private static function ofPart(array $links): array
    {
        return isset($links['client_file_id']) ? ['paper_id' => $links['client_file_id'], 'edited' => false]
            : ['recording_id' => $links['capture_session_id'], 'transcript_id' => $links['transcript_id'], 'edited' => false];
    }

    /**
     * Once a night: files with a call or a paper that still waits, calls of the last days that no job was told about, and those that
     * were moved or corrected while nobody had the page.
     */
    public function nightly(): void
    {
        if (! self::isOpen()) {
            return;
        }
        foreach (ProjectFacts::missed(now()->subDays(2), now()->subHour(), self::MISSED) as $id) {
            self::quietly($id, function () use ($id): void {
                $call = CaptureSession::acrossPeople()->find($id);
                $call === null ? null : $this->heard($call);
            });
        }
        foreach (ProjectFacts::changed(self::MISSED) as $changed) {
            self::quietly($changed['recording'], function () use ($changed): void {
                $call = CaptureSession::acrossPeople()->find($changed['recording']);
                match (true) {
                    $call === null => null,
                    $call->client_id !== $changed['client'] => $this->moved($call, $changed['client']),
                    default => $this->heard($call, edited: true),
                };
            });
        }
        app(ReadPapers::class)->nightly();
        // In turn: files whose calls cannot be read now (switched off, somebody left) never stand in front of the others.
        $files = ProjectFacts::whereSourcesWait(self::A_NIGHT, $after = (string) Cache::get(self::LAST_FILE, ''));
        if ($after !== '' && count($files) < self::A_NIGHT) {
            $files = [...$files, ...ProjectFacts::whereSourcesWait(self::A_NIGHT - count($files))];
        }
        foreach ($files as $n => $file) {
            ReadForFactsJob::dispatch($file['client'], $file['workspace'], $file['user'])->delay(now()->addSeconds($n));
        }
        Cache::put(self::LAST_FILE, $files === [] ? '' : $files[array_key_last($files)]['client'], now()->addMonth());
    }

    /**
     * What it costs to read the calls of a file that nobody read, or only its [$newest] ones: asked before anything is paid.
     *
     * @return array{calls: int, minutes: int, usd: float}
     */
    public function priceOf(Client $file, ?int $newest = null): array
    {
        return self::priceFor(array_column(array_slice($this->unread($file), 0, $newest), 'ms'));
    }

    /**
     * The calls of [$file] that nobody read and that can be read to their end, newest first. The rest is too long for what one
     * call may cost: nobody is asked to pay for a part of it.
     *
     * @return list<array{source_type: string, capture_session_id: string, transcript_id: string, happened_at: Carbon, ms: int}>
     */
    public function unread(Client $file): array
    {
        return $this->spending->readable((int) $file->user_id, $this->door($file)->unreadCalls());
    }

    /** Whether a call that was read can be read once more, to its end. If not, its first reading stays as it is. */
    public function canReadAgain(CaptureSession $session, Transcript $transcript): bool
    {
        return $this->spending->readable((int) $session->user_id, [['capture_session_id' => (string) $session->id, 'transcript_id' => (string) $transcript->id, 'ms' => ProjectFacts::length($session)]], again: true) !== [];
    }

    /**
     * @param  list<int>  $ms  how long each call is
     * @return array{calls: int, minutes: int, usd: float}
     */
    public static function priceFor(array $ms): array
    {
        $usd = array_sum(array_map(static fn (int $one): float => max(self::USD_A_QUESTION, $one / 3_600_000 * self::USD_AN_HOUR), $ms));

        return ['calls' => count($ms), 'minutes' => (int) ceil(array_sum($ms) / 60_000), 'usd' => ceil(round($usd * 100, 6)) / 100];
    }

    /**
     * The person asks for the old calls of their file, or its [$newest] ones, for the sum they saw: the newest first, one
     * after the other.
     *
     * @return int|null how many wait now; null when it costs more by now than [$seenUsd]: show the new sum
     */
    public function readOld(Client $file, User $person, float $seenUsd, ?int $newest = null): ?int
    {
        if ((int) $file->user_id !== (int) $person->id || ! $this->flags->active(InterfaceFlags::MD_PEOPLE, $person, (int) $file->workspace_id) || ! $this->mayAsk($file, $person)) {
            return 0;
        }
        $door = $this->door($file);
        $calls = array_slice($this->unread($file), 0, $newest);
        if (self::priceFor(array_column($calls, 'ms'))['usd'] > $seenUsd) {
            return null;
        }
        $waiting = count(array_filter($calls, static function (array $call) use ($door): bool {
            unset($call['ms']);

            return $door->waits($call, reason: 'asked', again: true);
        }));
        if ($waiting > 0) {
            self::start($file);
        }

        return $waiting;
    }

    /**
     * The person says which of the two voices of a recording is theirs. False: there is nothing to say about this one, or it
     * was read already and would be read, and paid, once [$again].
     */
    public function iAm(CaptureSession $session, string $label, bool $again = true): bool
    {
        $file = $this->workspace->projectOf($session);
        $transcript = $session->finalTranscript()->first();
        if ($file === null || $transcript === null || ! in_array($label, CallReader::voices($transcript->segments ?? []), true) || ! $this->door($file)->iAm($session->id, $transcript->id, $label, $again)) {
            return false;
        }
        self::start($file);

        return true;
    }

    /**
     * A call has words that nobody read, or [$edited] ones. An old one that was never read here waits for the person, who sees
     * the price first: a corrected word or a new picture is no yes to it. One they moved here is [$wanted].
     */
    private function heard(CaptureSession $session, bool $edited = false, bool $wanted = false): void
    {
        $file = $this->workspace->projectOf($session);
        $person = $file === null ? null : User::query()->find($session->user_id);
        $transcript = $file === null ? null : $session->finalTranscript()->first();
        if ($file === null || $person === null || $transcript === null || $transcript->status !== TranscriptStatus::Completed) {
            return;
        }
        $door = $this->door($file);
        $isOn = $this->flags->active(InterfaceFlags::MD_PEOPLE, $person, (int) $file->workspace_id);
        // Also for somebody who does not have the page now: no deal stands on old words when they get it back.
        if ($edited && $door->wordsChanged($session->id, $transcript->id, CallReader::hash($transcript->segments ?? []))) {
            $isOn ? self::start($file, look: true) : null;

            return;
        }
        if (! $isOn || ! $this->mayAsk($file, $person) || (! $wanted && ! self::isNew($session) && ! $door->knows($session->id))) {
            return;
        }
        // Nobody knows the day of a recording that was uploaded or sent, and without it no fact has its place.
        if ($door->waits(CallReader::source($session, $transcript), skip: $session->origin === null ? null : 'date')) {
            self::start($file, self::WAIT_SECONDS);
        }
    }

    /** The old file forgets the call; the new one reads it when the old one had, or when it is a new call. */
    private function moved(CaptureSession $session, ?string $from): void
    {
        $was = $from === null ? null : Client::acrossPeople()->whereKey($from)->where(['workspace_id' => $session->workspace_id, 'user_id' => $session->user_id])->first();
        $isKnown = $was !== null && $this->door($was)->forgetCall($session->id);
        if ($isKnown || self::isNew($session)) {
            $this->heard($session, wanted: true);
        }
    }

    private static function isNew(CaptureSession $session): bool
    {
        return ($session->ended_at ?? $session->started_at)->isAfter(now()->subDays(self::NEW_DAYS));
    }

    /** Still of the workspace, and more than a viewer: nothing of somebody who left or is suspended is read on its bill. */
    private function records(User $person, int $workspaceId): bool
    {
        return ! $person->isSuspended() && $this->workspaces->roleOf($person, $workspaceId)?->records() === true;
    }

    /** As the call notes: the file has them on, and the plan of its person has them. And reading is switched on in Admin. */
    public function mayAsk(Client $file, User $person): bool
    {
        return $file->ai_notes && $this->paying->isOn() && $this->records($person, (int) $file->workspace_id) && $this->plans->allows((int) $file->workspace_id, 'ai_notes', (int) $person->id);
    }

    /** A second engine still hears the unsure words, and we know that it will. */
    private function isHeardAgain(Transcript $transcript): bool
    {
        if (($transcript->completed_at ?? $transcript->updated_at)?->isBefore(now()->subMinutes(self::SECOND_HEARING_MINUTES)) ?? true) {
            return false;
        }
        $double = app(DoubleCheck::class);

        return app(ShortNoteCheck::class)->wanted($transcript)
            || (! isset(($transcript->meta ?? [])['double_check']) && $double->wanted($transcript) && $double->checkerFor($transcript) !== null);
    }

    private function ofFile(Client $file, string $recordingId): ?CaptureSession
    {
        return CaptureSession::acrossPeople()->whereKey($recordingId)->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])->first();
    }

    private function door(Client $file): ProjectFacts
    {
        return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    }

    public static function start(Client $file, int $seconds = 0, bool $look = false): void
    {
        ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, null, $look)->delay($seconds === 0 ? null : now()->addSeconds($seconds));
    }

    /** Something can read, and somebody has the page: while nobody has, a transcript costs not one question more. */
    public static function isOpen(): bool
    {
        if (config('madad.open') !== true || ! app()->bound(FactModel::class)) {
            return false;
        }
        $rule = app(InterfaceFlags::class)->rules()[InterfaceFlags::MD_PEOPLE] ?? null;

        return $rule === null ? InterfaceFlags::defaultAvailability(InterfaceFlags::MD_PEOPLE) === 'everyone'
            : InterfaceFlags::availabilityOf($rule) === 'everyone' || $rule->percent > 0 || ($rule->user_ids ?? []) !== [] || ($rule->workspace_ids ?? []) !== [];
    }

    /** @param  Closure(self, CaptureSession): void  $do  after the words are saved for good, with the recording as it is then */
    private static function later(string $recordingId, Closure $do): void
    {
        DB::afterCommit(static fn () => self::quietly($recordingId, static function () use ($recordingId, $do): void {
            $session = CaptureSession::acrossPeople()->find($recordingId);
            if ($session !== null) {
                $do(app(self::class), $session);
            }
        }));
    }

    /** Saving a call never fails because of this, and no word of the call gets into a log. */
    private static function quietly(string $recordingId, Closure $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            Log::warning('A call does not wait to be read for facts', ['recording' => $recordingId, 'error' => $e::class]);
        }
    }
}
