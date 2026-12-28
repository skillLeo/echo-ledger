<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Filament\Support\ConsoleDates;
use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\MadadCall;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Services\Madad\CallRights;
use App\Services\Madad\CallTicket;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * `POST /api/internal/madad/calls/agreement` (docs/MADAD_API.md): what both sides said yes to in a call, saved in the file
 * of that call as one version of an agreement, whole and once; and that it is agreed no more.
 *
 * Whose it is and into which file it goes is read from the server's own row of the call and never from the message. What
 * was said stands in the sealed columns only: no refusal here repeats a word of it, so none reaches a log.
 *
 * @phpstan-type Words array<string, array{0: string, 1: string}>
 * @phpstan-type Line array<string, string|int>
 * @phpstan-type Topic array{topic: string|null, words: Words, ...}
 * @phpstan-type Kept array{topic: string|null, version: int|null, yes: string|null, words: Words}
 * @phpstan-type DealPoint array{call: string, topic: string|null, version?: int, value: array<string, mixed>, words: Words, proof: array{value: list<Line>, me: Line, them: Line}}
 */
final class CallAgreementController extends Controller
{
    /** A call that ended longer ago takes no agreement any more; neither does one whose last ticket did. */
    public const MINUTES_LATE = 10;

    /** At most this many points in one message, and in one agreement with those of earlier calls. */
    public const MOST_POINTS = 12;

    public const MOST_TOGETHER = 40;

    /** So many topics from before the relay was there may stand in `keeps`: as many as the relay holds. */
    public const MOST_KEPT = 64;

    /** What the sealed lines may weigh: the column holds 65,535 bytes, and sealing makes them 1.8 times as long. */
    public const LINES_BYTES = 36_000;

    private const LANGUAGES = ['en', 'ar', 'ur'];

    private const TIME = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,6})?(Z|[+-]\d\d:\d\d)$/D';

    private const ID = '/^[0-9a-hjkmnp-tv-z]{26}$/iD';

    private const THEIR_LINE = '/^them-\d{1,9}$/D';

    public function __construct(
        private readonly CallRights $rights,
        private readonly Workspaces $workspaces,
        private readonly SettingsRepository $settings,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // The body as it was sent: the framework trims texts and makes empty ones null.
        $sent = self::read(json_decode($request->getContent(), true, 12));
        [$call, $person] = $this->call($sent['call']);
        $saved = DB::transaction(fn (): array|Closure => $this->save($call, $person, $sent), attempts: 3);
        // Once more for the locks, and once more when what it kept was taken back in between: never more than three times.
        while ($saved instanceof Closure) {
            $saved = DB::transaction($saved, attempts: 3);
        }

        return response()->json($saved)->header('Cache-Control', 'no-store, private');
    }

    /**
     * The call the relay names and its person, from the server's own rows: a call whose newest ticket allows agreements,
     * of somebody who still records in its workspace and has the flag.
     *
     * @return array{MadadCall, User}
     */
    private function call(string $callId): array
    {
        $call = MadadCall::acrossPeople()->find($callId);
        $person = $call instanceof MadadCall ? User::query()->find($call->user_id) : null;
        if ($call === null || $person === null || $person->suspended_at !== null
            || $this->workspaces->roleOf($person, $call->workspace_id)?->records() !== true
            || ! in_array('agreed', (array) $call->rights, true)
            || ! in_array('agreed', $this->rights->switchedOn($person, $call->workspace_id), true)) {
            throw self::unknownCall();
        }

        return [$call, $person];
    }

    /**
     * When a point goes, what is left may stand in the version of another call, and a recording is locked before any file.
     * Which ones those are is known only here, behind the lock of the file: then nothing is written, and the answer is how to
     * do it all once more with [$also] locked too.
     *
     * @param  array{call: string, file_v: int, langs: non-empty-list<string>, at: CarbonImmutable, yes_at: CarbonImmutable|null, points: list<DealPoint>, keeps: list<Kept>}  $sent
     * @param  list<string>|null  $also  the other recordings of the file; null: nobody asked for them yet
     * @return array{saved: bool, agreement: string|null, version: int|null}|Closure(): array{saved: bool, agreement: string|null, version: int|null}
     */
    private function save(MadadCall $call, User $person, array $sent, ?array $also = null): array|Closure
    {
        $callId = $call->capture_session_id;
        $keys = ['workspace_id' => $call->workspace_id, 'user_id' => $call->user_id];
        // Locked from the top down, as everywhere, and before anything is read that decides: what comes at the same moment
        // waits here, and then sees what was saved.
        DB::table('workspaces')->where('id', $keys['workspace_id'])->sharedLock()->value('id');
        DB::table('users')->where('id', $keys['user_id'])->sharedLock()->value('id');
        $recording = CaptureSession::acrossPeople()->where($keys)->whereKey(array_unique([$callId, ...$also ?? []]))->orderBy('id')->sharedLock()
            ->get(['id', 'workspace_id', 'user_id', 'client_id', 'status', 'created_at', 'started_at', 'ended_at'])->find($callId);
        $call = MadadCall::acrossPeople()->where($keys)->whereKey($callId)->lockForUpdate()->first();
        if ($recording === null || $call === null) {
            throw self::unknownCall();
        }
        $late = now()->subMinutes(self::MINUTES_LATE);
        $goesOn = CallTicket::runs($recording->status, $recording->created_at) || $recording->ended_at?->gte($late) === true;
        if (! $goesOn || $call->ticket_ends_at === null || $call->ticket_ends_at->lt($late)) {
            throw new ApiError(409, 'call_over', 'This call ended too long ago.');
        }
        [$at, $yesAt] = [self::written($sent['at']), $sent['yes_at'] === null ? null : self::written($sent['yes_at'])];
        // Nothing of this call is agreed any more. That asks for no file: another one may have been chosen since, and what the
        // call agreed goes in each of them.
        if ($sent['points'] === [] && $sent['keeps'] === []) {
            return self::answer(false, ProjectFacts::takeBackOfCall($recording, until: $at));
        }
        $file = $call->client_id === null ? null : Client::acrossPeople()->where($keys)->whereKey($call->client_id)->lockForUpdate()->value('id');
        if (! is_string($file)) {
            throw new ApiError(409, 'call_without_file', 'This call has no person or project. Ask whose call it is first.');
        }
        if ($sent['file_v'] !== $call->file_version) {
            throw new ApiError(409, 'file_changed', 'Another person or project was chosen for this call since.');
        }
        self::assertOfFile($sent['points'], [...$keys, 'client_id' => $file]);

        $door = ProjectFacts::of($file, $keys['workspace_id'], $keys['user_id']);
        [$open, $last] = [[], []]; // by agreement: its versions that still stand, the newest first, and its highest number
        $lastHere = null;
        $agreements = $door->agreements(); // the newest first
        $there = self::ofMessage($agreements, $callId, $at);
        if ($there !== null) {
            return self::answer(false, $there);
        }
        foreach ($agreements as $agreement) {
            if (! isset($agreement['lines']['points'])) {
                continue;
            }
            $root = $agreement['root_id'] ?? $agreement['id'];
            $last[$root] = max($last[$root] ?? 0, $agreement['version']);
            if ($agreement['withdrawn_at'] === null) {
                $open[$root][] = $agreement;
            }
            if ($agreement['lines']['call'] === $callId) {
                $lastHere ??= $agreement['lines']['at'];
            }
        }
        if ($lastHere !== null && $lastHere > $at) {
            throw new ApiError(409, 'older_agreement', 'A later agreement of this call is saved already.');
        }

        $topics = $door->topics();
        [$points, $keeps] = [self::withTopics($sent['points'], $topics), self::withTopics($sent['keeps'], $topics)];
        // It goes on with this call's own agreement, else with the newest of the file about one of its points. A version that
        // was taken back is over: then the one before it counts again, and what is agreed now takes its place. An older one
        // that still stands counts too, so that no two that say different things stand side by side.
        $isAbout = static fn (array $agreement): bool => array_any($agreement['lines']['points'], static fn (array $old): bool => self::placeOf($old, $points) !== null);
        $main = array_find_key($open, static fn (array $stand): bool => $stand[0]['lines']['call'] === $callId)
            ?? array_find_key($open, static fn (array $stand): bool => $isAbout($stand[0]))
            ?? array_find_key($open, static fn (array $stand): bool => array_any($stand, $isAbout));

        // What each agreement of the file says from now on. All of it is known before the first is written.
        [$next, $out, $same] = [[], [], null];
        foreach (self::byAgreement($points, $open, $main, $callId) as $root => $new) {
            $previous = $open[$root][0] ?? null;
            $all = $previous === null ? $new : self::together($previous['lines']['points'], $new, $callId, $keeps);
            if ($previous !== null && self::sayTheSame($all, $previous['lines']['points'])) {
                $same ??= $previous;
            } elseif (! array_any($all, static fn (array $point): bool => $point['call'] === $callId)) {
                $out[] = (string) $root;
            } elseif (count($all) > self::MOST_TOGETHER) {
                throw self::refused('The agreement has too many points.');
            } else {
                $next[] = ['previous' => $previous, 'points' => $all];
            }
        }
        if ($next === [] && $same === null) { // nothing is left of what it kept: the same as an empty list
            return fn (): array|Closure => $this->save($call, $person, [...$sent, 'keeps' => []]);
        }
        if ($out !== [] && $also === null) {
            return fn (): array|Closure => $this->save($call, $person, $sent, array_values(array_filter(array_column($agreements, 'recording_id'))));
        }

        // In the same step, or none of it: the points that are out, and the next version of every agreement that changes.
        foreach ($out as $root) {
            ProjectFacts::takeBackOfCall($recording, until: $at, in: static fn (string $id): bool => $id === $file, only: $root);
        }
        foreach ($next as ['previous' => $previous, 'points' => $all]) {
            $root = $previous === null ? null : $previous['root_id'] ?? $previous['id'];
            // When a point only goes, nobody said yes to anything now.
            $same = $yesAt === null && $previous !== null && self::hasNoNewYes($points, $previous['lines']['points']) ? $previous : null;
            $door->addAgreement(
                $this->shown($sent['langs'], $all, $person, $recording),
                array_map(static fn (array $point): array => ['topic' => $point['topic'], 'value' => $point['value']], $all),
                [
                    'version' => $root === null ? 1 : $last[$root] + 1,
                    'root_id' => $root,
                    'previous_id' => $previous['id'] ?? null,
                    // The recording stands there only while it is filed in this file; `lines` names the call in any case.
                    'capture_session_id' => $recording->client_id === $file ? $callId : null,
                    'status' => 'agreed',
                    // The app's clock may be wrong: never before the call, never in the future.
                    'agreed_at' => $same['agreed_at'] ?? ($sent['yes_at'] ?? $sent['at'])->utc()->max($recording->created_at)->min(now()),
                    'lines' => self::lines($callId, $at, $yesAt ?? $same['lines']['yes_at'] ?? $same['lines']['at'] ?? $at, $all),
                ],
            );
        }

        // Of two that were written the answer names the one that the same message finds when it comes again.
        return $next === [] ? self::answer(false, $same) : self::answer(true, self::ofMessage($door->agreements(), $callId, $at));
    }

    /**
     * The version that this very message made: one call says its yes at one moment once. Of two agreements the one with the
     * higher number, as the app is told (AgreementOfCallController).
     *
     * @template TAgreement of array{lines: array<string, mixed>|null, version: int, ...}
     *
     * @param  list<TAgreement>  $agreements  the newest first
     * @return TAgreement|null
     */
    private static function ofMessage(array $agreements, string $callId, string $at): ?array
    {
        $made = array_values(array_filter($agreements, static fn (array $agreement): bool => isset($agreement['lines']['points']) && $agreement['lines']['call'] === $callId && $agreement['lines']['at'] === $at));
        usort($made, static fn (array $one, array $other): int => $other['version'] <=> $one['version']);

        return $made[0] ?? null;
    }

    /**
     * @param  array{id: string, version: int, ...}|null  $agreement
     * @return array{saved: bool, agreement: string|null, version: int|null}
     */
    private static function answer(bool $saved, ?array $agreement): array
    {
        return ['saved' => $saved, 'agreement' => $agreement['id'] ?? null, 'version' => $agreement['version'] ?? null];
    }

    /**
     * What the card and the client's page show. The points come from the relay's code; from whom and when, from our rows.
     *
     * @param  non-empty-list<string>  $languages
     * @param  list<DealPoint>  $points
     * @return array<string, array{from: string, when: string, points: list<array{0: string, 1: string}>}>
     */
    private function shown(array $languages, array $points, User $person, CaptureSession $recording): array
    {
        $at = ($recording->started_at ?? $recording->created_at)->copy()->setTimezone($this->settings->timezoneFor($person));
        $shown = [];
        foreach ($languages as $language) {
            $shown[$language] = [
                'from' => trim((string) $person->name) ?: '—',
                'when' => $language === 'ar' ? $at->locale('ar')->translatedFormat('l j F Y، g:i A') : ConsoleDates::format($at, 'l j F Y, g:i A', 'l، j F Y، g:i A', $language),
                'points' => array_map(static fn (array $point): array => $point['words'][$language], $points),
            ];
        }

        return $shown;
    }

    /**
     * Where each point was said and both sides said yes to it. The words are cut only when they would not fit the column:
     * the place in the call stays, and a value and a yes are short.
     *
     * @param  list<DealPoint>  $points
     * @param  string  $yesAt  when both had said yes, as the app has it: by that it knows which version is saved
     * @return array{call: string, at: string, yes_at: string, points: list<DealPoint>}
     */
    private static function lines(string $callId, string $at, string $yesAt, array $points): array
    {
        foreach ([null, 300, 120, 40] as $letters) {
            $cut = static fn (array $line): array => $letters === null || ! isset($line['quote']) ? $line : [...$line, 'quote' => Str::limit($line['quote'], $letters, '…')];
            $lines = ['call' => $callId, 'at' => $at, 'yes_at' => $yesAt, 'points' => array_map(static fn (array $point): array => [...$point, 'proof' => [
                'value' => array_map($cut, $point['proof']['value']), 'me' => $cut($point['proof']['me']), 'them' => $cut($point['proof']['them']),
            ]], $points)];
            if (strlen((string) json_encode($lines)) <= self::LINES_BYTES) {
                return $lines;
            }
        }
        throw self::refused('The agreement is too long.');
    }

    // ---- Points --------------------------------------------------------------------------------------------------

    /**
     * The topics as this file knows them. A name that is not one of its own is left out: the point keeps its words.
     *
     * @template TPoint of Topic
     *
     * @param  list<TPoint>  $points
     * @param  list<array{id: string, slug: string, ...}>  $topics
     * @return list<TPoint>
     */
    private static function withTopics(array $points, array $topics): array
    {
        $known = array_column($topics, 'id', 'slug');

        return array_map(static fn (array $point): array => [...$point, 'topic' => $known[$point['topic'] ?? ''] ?? null], $points);
    }

    /**
     * The deal as it stands now: a new value in the place of the old one, and what was agreed in an earlier call stays. A
     * point of this call that is not sent any more is not agreed any more, unless the relay [$keeps] it: one that was started
     * again in the call does not know what was agreed before, only that it was. It stands as it was saved, never as anybody
     * says now, and a topic without a saved point is nothing.
     *
     * Our user can say by hand that both agree while no relay is there, and then the app has a newer value than this server.
     * So a point is kept only when it has the version and stands on the yes that the app says: a missing one is asked again,
     * and a wrong number is not.
     *
     * @param  list<DealPoint>  $old
     * @param  list<DealPoint>  $new
     * @param  list<Kept>  $keeps
     * @return list<DealPoint>
     */
    private static function together(array $old, array $new, string $callId, array $keeps): array
    {
        $points = [];
        foreach ($old as $point) {
            $place = self::placeOf($point, $new);
            if ($place !== null) {
                $points[] = $new[$place];
                unset($new[$place]);
            } elseif ($point['call'] !== $callId || self::isKept($point, $keeps)) {
                $points[] = $point;
            }
        }

        return [...$points, ...array_values($new)];
    }

    /**
     * @param  DealPoint  $point  one that was saved without a version is kept by nobody
     * @param  list<Kept>  $keeps
     */
    private static function isKept(array $point, array $keeps): bool
    {
        $named = array_filter($keeps, static fn (array $kept): bool => self::isSameTopic($point, $kept));

        return $named !== [] && array_all($named, static fn (array $kept): bool => $kept['version'] !== null && $kept['yes'] !== null
            && [$kept['version'], $kept['yes']] === self::yesOf($point));
    }

    /**
     * Which yes a point stands on: how often both had agreed on it by then, and their line, or the time of one by hand.
     *
     * @param  DealPoint  $point
     * @return array{int|null, string|null}
     */
    private static function yesOf(array $point): array
    {
        $them = $point['proof']['them'];
        $yes = $them['line_id'] ?? $them['at'] ?? null;

        return [$point['version'] ?? null, $yes === null ? null : (string) $yes];
    }

    /**
     * The new points by the agreement they go into: every one whose newest version says something about it, so that no old
     * value stands beside the new one; else one that says it in an older version that still stands; else [$main], as
     * something new. An agreement with a point of this call is there too, also when no new one goes into it: what is not sent
     * any more is out.
     *
     * @param  list<DealPoint>  $points
     * @param  array<string, non-empty-list<array{lines: array<string, mixed>, ...}>>  $open  by agreement, the newest version first
     * @param  string|null  $main  the agreement that goes on; null: there is none, and a new one begins
     * @return array<string, list<DealPoint>> under '' for a new one
     */
    private static function byAgreement(array $points, array $open, ?string $main, string $callId): array
    {
        if ($main === null) {
            return $points === [] ? [] : ['' => $points];
        }
        $into = [$main => []];
        foreach ($open as $root => [$newest]) {
            if (array_any($newest['lines']['points'], static fn (array $point): bool => $point['call'] === $callId)) {
                $into[$root] = [];
            }
        }
        foreach ($points as $point) {
            $isIn = static fn (array $agreement): bool => self::placeOf($point, $agreement['lines']['points']) !== null;
            $roots = array_keys(array_filter($open, static fn (array $stand): bool => $isIn($stand[0])))
                ?: [array_any($open[$main], $isIn) ? $main : array_find_key($open, static fn (array $stand): bool => array_any($stand, $isIn)) ?? $main];
            foreach ($roots as $root) {
                $into[$root][] = $point;
            }
        }

        return $into;
    }

    /**
     * Which of [$points] is about the same thing: the same topic of the file, or the same name when one of the two came up
     * before the file had a topic for it.
     *
     * @param  Topic  $point
     * @param  array<int, Topic>  $points
     */
    private static function placeOf(array $point, array $points): ?int
    {
        return array_find_key($points, static fn (array $other): bool => self::isSameTopic($point, $other));
    }

    /**
     * @param  Topic  $one
     * @param  Topic  $other
     */
    private static function isSameTopic(array $one, array $other): bool
    {
        return $one['topic'] !== null && $other['topic'] !== null ? $one['topic'] === $other['topic'] : self::name($one) === self::name($other);
    }

    /** @param  Topic  $point */
    private static function name(array $point): string
    {
        return mb_strtolower($point['words']['en'][0]);
    }

    /**
     * Whether nothing changed: every point is about the same topic, has the same name in each language, and the same value
     * with its unit. "Price 5,000" is not "deposit 5,000". Both may say yes to a value of this call once more, after another
     * one was named in between: that is the one the app has then, so it is saved, or a later relay could not keep it.
     *
     * @param  list<DealPoint>  $new
     * @param  list<DealPoint>  $old
     */
    private static function sayTheSame(array $new, array $old): bool
    {
        $all = static fn (array $points): array => array_map(static fn (array $point): array => [$point['topic'], array_map(static fn (array $words): string => $words[0], $point['words']), $point['value']], $points);

        return $all($new) === $all($old)
            && array_all($new, static fn (array $point, int $n): bool => $point['call'] !== $old[$n]['call'] || self::yesOf($point) === self::yesOf($old[$n]));
    }

    /**
     * Whether nobody said yes to anything that was not saved before: a point only went, or an older value counts again.
     *
     * @param  list<DealPoint>  $new
     * @param  list<DealPoint>  $old
     */
    private static function hasNoNewYes(array $new, array $old): bool
    {
        return array_all($new, static fn (array $point): bool => array_any($old, static fn (array $other): bool => $point['call'] === $other['call']
            && self::isSameTopic($point, $other) && $point['value'] === $other['value'] && self::yesOf($point)[1] === self::yesOf($other)[1]));
    }

    /**
     * A value may come from the file (our own quotation, an earlier call): then that is one of this very file.
     *
     * @param  list<DealPoint>  $points
     * @param  array<string, int|string>  $keys
     */
    private static function assertOfFile(array $points, array $keys): void
    {
        foreach ($points as $at => $point) {
            foreach ($point['proof']['value'] as $line) {
                $there = match ($line['kind']) {
                    'this_call' => true,
                    'document' => ClientFile::query()->withoutGlobalScope(WorkspaceScope::class)->where($keys)->whereKey($line['file_id'])->exists(),
                    default => CaptureSession::acrossPeople()->where($keys)->whereKey($line['recording_id'])->exists(),
                };
                if (! $there) {
                    throw self::refused('items '.($at + 1).': its value stands in nothing of this file.');
                }
            }
        }
    }

    // ---- The message ---------------------------------------------------------------------------------------------

    /**
     * The message, or 422. Only what is named here is taken. A refusal names the place, never what was sent.
     *
     * @return array{call: string, file_v: int, langs: non-empty-list<string>, at: CarbonImmutable, yes_at: CarbonImmutable|null, points: list<DealPoint>, keeps: list<Kept>}
     */
    private static function read(mixed $body): array
    {
        if (! is_array($body) || array_diff_key($body, ['call' => 0, 'file_v' => 0, 'langs' => 0, 'agreed_at' => 0, 'yes_at' => 0, 'items' => 0, 'keeps' => 0]) !== []) {
            throw self::refused('The body holds call, file_v, langs, agreed_at, yes_at, items and keeps, and nothing else.');
        }
        $callId = $body['call'] ?? null;
        if (! is_string($callId) || preg_match(self::ID, $callId) !== 1) {
            throw self::refused('call is the id of a recording.');
        }
        $callId = strtolower($callId);
        $version = $body['file_v'] ?? null;
        if (! is_int($version) || $version < 0) {
            throw self::refused('file_v is the number of the choice of a file, as in the ticket; 0 without one.');
        }
        $items = $body['items'] ?? null;
        $kept = $body['keeps'] ?? [];
        $languages = $body['langs'] ?? ($items === [] && $kept === [] ? self::LANGUAGES : null); // nothing is written, so no card has a language
        if (! is_array($languages) || $languages === [] || ! array_is_list($languages) || array_diff_key($languages, self::LANGUAGES) !== []
            || array_filter($languages, static fn (mixed $l): bool => ! in_array($l, self::LANGUAGES, true)) !== [] || array_unique($languages) !== $languages) {
            throw self::refused('langs lists the languages of the card, each once: en, ar, ur.');
        }
        $at = self::time($body['agreed_at'] ?? null) ?? throw self::refused('agreed_at is a date and time with its offset.');
        $yesAt = isset($body['yes_at']) ? self::time($body['yes_at']) ?? throw self::refused('yes_at is a date and time with its offset.') : null;
        if (! is_array($items) || ! array_is_list($items) || count($items) > self::MOST_POINTS) {
            throw self::refused('items is a list of at most '.self::MOST_POINTS.' points; an empty one takes back what this call agreed.');
        }
        $points = [];
        foreach ($items as $place => $item) {
            $no = 'items '.($place + 1);
            $point = self::point($item, $callId, $no);
            if (array_any($points, static fn (array $other): bool => $other['topic'] === $point['topic'] || self::name($other) === self::name($point))) {
                throw self::refused("{$no}: this topic stands there twice.");
            }
            $points[] = $point;
        }
        if (! is_array($kept) || ! array_is_list($kept) || count($kept) > self::MOST_KEPT) {
            throw self::refused('keeps is a list of at most '.self::MOST_KEPT.' topics that this call agreed before the relay was there.');
        }
        $keeps = [];
        foreach ($kept as $place => $topic) {
            $no = 'keeps '.($place + 1);
            if (! is_array($topic) || array_diff_key($topic, ['id' => 0, 'version' => 0, 'yes' => 0, 'names' => 0]) !== []) {
                throw self::refused("{$no} holds id, version, yes and names, and nothing that was agreed.");
            }
            [$id, $names] = self::topic($topic, $no);
            // The app says these two. One that cannot be right keeps nothing, and the rest of the message counts all the same:
            // it may be the one that takes a deal back.
            [$count, $yes] = [$topic['version'] ?? null, $topic['yes'] ?? null];
            $keeps[] = [
                'topic' => $id, 'version' => is_int($count) && $count > 0 ? $count : null,
                'yes' => is_string($yes) && (preg_match(self::THEIR_LINE, $yes) === 1 || self::time($yes) !== null) ? $yes : null,
                'words' => array_map(static fn (string $name): array => [$name, ''], $names),
            ];
        }

        return ['call' => $callId, 'file_v' => $version, 'langs' => $languages, 'at' => $at, 'yes_at' => $yesAt, 'points' => $points, 'keeps' => $keeps];
    }

    /** @return DealPoint */
    private static function point(mixed $item, string $callId, string $no): array
    {
        // An item with an `offer` is not agreed yet, so it is refused with every other name that is not known here.
        if (! is_array($item) || array_diff_key($item, ['id' => 0, 'version' => 0, 'topic' => 0, 'deal' => 0, 'words' => 0]) !== []) {
            throw self::refused("{$no} holds id, version, topic, deal and words, and nothing that is still open.");
        }
        // Without one the point is saved, and no later relay can keep it.
        $version = $item['version'] ?? null;
        if ($version !== null && (! is_int($version) || $version < 1)) {
            throw self::refused("{$no}: version is the number that the app has of this point, 1 or more.");
        }
        [$topic, $names] = self::topic($item['topic'] ?? null, $no);
        $deal = is_array($item['deal'] ?? null) ? $item['deal'] : [];
        $value = self::value($deal['value'] ?? null) ?? throw self::refused("{$no}: the value is not one that can be agreed.");
        $words = self::inAll($item['words'] ?? null);
        if ($words === null || ! self::sayTheValue($words, $value)) {
            throw self::refused("{$no}: the words do not say the value in every language.");
        }

        $both = [];
        foreach ($words as $language => $said) {
            $both[$language] = [$names[$language], $said];
        }

        return ['call' => $callId, 'topic' => $topic, ...($version === null ? [] : ['version' => $version]), 'value' => $value, 'words' => $both, 'proof' => self::proof($deal['proof'] ?? null, $value, $no)];
    }

    /** @return array{string, array<string, string>} the id of a topic, and its name in every language */
    private static function topic(mixed $topic, string $no): array
    {
        $id = is_array($topic) ? $topic['id'] ?? null : null;
        $names = is_array($topic) ? self::inAll($topic['names'] ?? null) : null;
        if (! is_string($id) || $id === '' || mb_strlen($id) > 40 || $names === null) {
            throw self::refused("{$no}: topic needs its id and its name in every language.");
        }

        return [$id, $names];
    }

    /**
     * The proof of a deal, in the order of the contract (6.3): where the value was said, our user's yes, their yes. All
     * three, or nothing is agreed.
     *
     * @param  array<string, mixed>  $value
     * @return array{value: non-empty-list<Line>, me: Line, them: Line}
     */
    private static function proof(mixed $proof, array $value, string $no): array
    {
        $lines = is_array($proof) && array_is_list($proof) && count($proof) >= 3 && count($proof) <= 8 ? array_map(self::line(...), $proof) : [];
        $them = array_pop($lines);
        $me = array_pop($lines);
        $yes = ['this_call', 'user'];
        if ($lines === [] || $me === null || $them === null || in_array(null, $lines, true)
            || ! in_array($me['kind'], $yes, true) || $me['said_by'] !== 'me' || ! in_array($them['kind'], $yes, true) || $them['said_by'] !== 'them'
            || array_any($lines, static fn (array $line): bool => $line['kind'] === 'user')) {
            throw self::refused("{$no}: the proof is the line with the value, then our yes, then their yes.");
        }
        // Their yes is an answer: it begins after the value was said and after our user has read it back.
        foreach ($them['kind'] === 'this_call' ? [...$lines, $me] : [] as $before) {
            if ($before['kind'] === 'this_call' && $before['end_ms'] > $them['start_ms']) {
                throw self::refused("{$no}: their yes does not come after it was read back.");
            }
        }
        // The relay's rules decide what a yes is. What our own reader hears as a no, a "yes, but" or an "inshallah" is none.
        if (in_array(isset($them['quote']) ? KeyFacts::answer((string) $them['quote'], self::reader($them), isset($me['quote']) ? (string) $me['quote'] : null) : null, ['no', 'not yet'], true)) {
            throw self::refused("{$no}: their line is not a yes.");
        }
        foreach ([...$lines, $me] as $line) {
            if (isset($line['quote']) && ! self::mayMean((string) $line['quote'], self::reader($line), $value)) {
                throw self::refused("{$no}: a line of the proof says another value.");
            }
        }

        return ['value' => $lines, 'me' => $me, 'them' => $them];
    }

    /** @return Line|null one line of a proof with only what is kept of it; null for one that is not whole */
    private static function line(mixed $line): ?array
    {
        if (! is_array($line)) {
            return null;
        }
        $kind = $line['kind'] ?? null;
        $side = in_array($line['said_by'] ?? null, ['me', 'them'], true) ? $line['said_by'] : null;
        if ($kind === 'user') { // by the person's own hand: whose yes, and when. Its text is nobody's words.
            return $side !== null && self::time($line['at'] ?? null) !== null ? ['kind' => $kind, 'said_by' => $side, 'at' => $line['at']] : null;
        }
        $quote = $line['quote'] ?? null;
        $language = $line['quote_lang'] ?? null;
        if (! is_string($quote) || trim($quote) === '' || mb_strlen($quote) > 2_000 || ! is_string($language) || preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D', $language) !== 1) {
            return null;
        }
        $said = ['quote' => $quote, 'quote_lang' => $language];
        $id = static fn (string $name): ?string => is_string($line[$name] ?? null) && preg_match(self::ID, $line[$name]) === 1 ? strtolower($line[$name]) : null;
        if ($kind === 'document') {
            $page = $line['page'] ?? null;

            return $id('file_id') === null ? null : ['kind' => $kind, 'file_id' => $id('file_id'), ...(is_int($page) && $page > 0 ? ['page' => $page] : []), ...$said];
        }
        [$from, $to] = [$line['start_ms'] ?? null, $line['end_ms'] ?? null];
        if ($side === null || ! is_int($from) || ! is_int($to) || $from < 0 || $to <= $from || $to > 86_400_000) {
            return null;
        }
        $said = ['start_ms' => $from, 'end_ms' => $to, 'said_by' => $side, ...$said];

        return match (true) {
            $kind === 'this_call' && is_string($line['line_id'] ?? null) && preg_match("/^{$side}-\d{1,9}$/D", $line['line_id']) === 1 => ['kind' => $kind, 'line_id' => $line['line_id'], ...$said],
            in_array($kind, ['call', 'voice_note'], true) && $id('recording_id') !== null => ['kind' => $kind, 'recording_id' => $id('recording_id'), ...$said],
            default => null,
        };
    }

    /** @return array<string, mixed>|null a value (docs/MADAD_CONTRACT.md 4.3) with only what is known of it; null for one that cannot be agreed */
    private static function value(mixed $given): ?array
    {
        if (! is_array($given) || ! is_string($given['kind'] ?? null)) {
            return null;
        }
        $kind = $given['kind'];
        $value = $given['value'] ?? null;
        $whole = static fn (mixed $n, int $least, int $most): bool => is_int($n) && $n >= $least && $n <= $most;
        $short = static fn (mixed $text): bool => is_string($text) && self::isClean($text, 80);
        if ($kind === 'text') {
            $names = self::inAll($given['names'] ?? null);

            return $names === null ? null : ['kind' => $kind, 'names' => $names];
        }
        if (in_array($kind, ['amount', 'number', 'percent', 'duration'], true)) {
            $value = (is_int($value) || is_float($value)) && $value >= 0 && $value < 1e12 ? $value : null;
            $value = is_float($value) && floor($value) === $value ? (int) $value : $value;
        } elseif ($kind === 'time') {
            $half = is_array($value) ? $value['half'] ?? null : null;
            $value = is_array($value) && $whole($value['min'] ?? null, 0, 719) && in_array($half, [null, 'am', 'pm'], true) ? array_filter(['min' => $value['min'], 'half' => $half], static fn (mixed $v): bool => $v !== null) : null;
        } elseif ($kind === 'date') {
            [$month, $year] = is_array($value) ? [$value['month'] ?? null, $value['year'] ?? null] : [null, null];
            $value = is_array($value) && $whole($value['day'] ?? null, 1, 31) && ($month === null || $month === 'ramadan' || $whole($month, 1, 12)) && ($year === null || $whole($year, 2000, 2200))
                ? array_filter(['day' => $value['day'], 'month' => $month, 'year' => $year], static fn (mixed $v): bool => $v !== null) : null;
        } elseif ($kind === 'month') {
            $value = $whole($value, 1, 12) ? $value : null;
        } else {
            $value = in_array($kind, ['weekday', 'day', 'prayer', 'event', 'code', 'name'], true) && $short($value) ? $value : null;
        }
        $more = array_filter(['unit' => $given['unit'] ?? null, 'per' => $given['per'] ?? null], static fn (mixed $v): bool => $v !== null);

        return $value === null || ! array_all($more, static fn (mixed $v): bool => $short($v)) ? null : ['kind' => $kind, 'value' => $value, ...$more];
    }

    /**
     * Whether the words of the card say this value and no other: its number in every language, in digits, and its money by
     * name in English. They are frozen, and nobody can correct them after.
     *
     * @param  array<string, string>  $words
     * @param  array<string, mixed>  $value
     */
    private static function sayTheValue(array $words, array $value): bool
    {
        if ($value['kind'] === 'text') {
            return $words === $value['names'];
        }
        $v = $value['value'];
        [$must, $may] = match ($value['kind']) {
            'amount', 'number', 'percent' => [[$v], []],
            'duration' => [[], [$v]], // Arabic says one and two without a digit
            'time' => [[intdiv($v['min'], 60) ?: 12, $v['min'] % 60], []],
            'date' => [[$v['day']], array_filter([$v['month'] ?? null, $v['year'] ?? null], is_int(...))],
            'month' => [[], [$v]],
            default => [[], self::digits($v)],
        };
        if (isset($value['unit']) && $value['kind'] === 'amount' && stripos($words['en'], (string) $value['unit']) === false) {
            return false;
        }
        $must = array_map(floatval(...), $must);
        $may = array_map(floatval(...), $may);

        return array_all($words, static fn (string $text): bool => preg_match('/(?![0-9])\p{Nd}/u', $text) !== 1
            && array_diff($must, self::digits($text)) === [] && array_diff(self::digits($text), $must, $may) === []
            && ($value['kind'] !== 'code' || str_contains($text, $v)));
    }

    /** @return list<float> every number in [$text] that is written in digits */
    private static function digits(string $text): array
    {
        preg_match_all('/\d+(?:,\d{3})*(?:\.\d+)?/', $text, $found);

        return array_map(static fn (string $number): float => (float) str_replace(',', '', $number), $found[0]);
    }

    /**
     * Whether a line may be the proof of this value: false when our own reader finds prices or numbers in it, and none of
     * them is the value. A line it cannot read is the relay's to know.
     *
     * @param  array<string, mixed>  $value
     */
    private static function mayMean(string $quote, ?string $language, array $value): bool
    {
        $kinds = ['amount' => ['amount', 'number'], 'number' => ['amount', 'number'], 'percent' => ['percent']][$value['kind']] ?? [];
        $said = array_filter($kinds === [] ? [] : KeyFacts::read($quote, $language), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true));
        $agreed = new Fact($value['kind'], is_array($value['value'] ?? null) ? null : $value['value'] ?? null, $value['unit'] ?? null);

        return $said === [] || array_any($said, static fn (Fact $fact): bool => KeyFacts::same($agreed, $fact));
    }

    /**
     * The language our reader takes for a line; null: it finds out itself.
     *
     * @param  Line  $line
     */
    private static function reader(array $line): ?string
    {
        return in_array($line['quote_lang'], ['en', 'ar', 'ur', 'ur-Latn'], true) ? (string) $line['quote_lang'] : null;
    }

    /** @return array<string, string>|null a text in each of the three languages, in our order */
    private static function inAll(mixed $texts): ?array
    {
        $all = [];
        foreach (self::LANGUAGES as $language) {
            $text = is_array($texts) ? $texts[$language] ?? null : null;
            if (! is_string($text) || ! self::isClean($text, 80)) {
                return null;
            }
            $all[$language] = trim($text);
        }

        return $all;
    }

    /** Words that can stand on a card: not empty, not longer than [$most] letters, and without a sign that turns text round. */
    private static function isClean(string $text, int $most): bool
    {
        return trim($text) !== '' && mb_strlen($text) <= $most && preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 1;
    }

    private static function time(mixed $text): ?CarbonImmutable
    {
        if (! is_string($text) || preg_match(self::TIME, $text) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($text);
        } catch (Throwable) {
            return null;
        }
    }

    private static function written(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function refused(string $why): ApiError
    {
        return new ApiError(422, 'validation_failed', $why);
    }

    private static function unknownCall(): ApiError
    {
        return new ApiError(404, 'session_not_found', 'Session not found.');
    }
}
