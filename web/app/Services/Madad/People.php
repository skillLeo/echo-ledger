<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Exceptions\ApiError;
use App\Models\AssistPrep;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\Callers\CallerMatcher;
use App\Services\Madad\Pack\Known;
use App\Services\SettingsRepository;
use App\Support\PhoneNumber;
use App\Support\UrduText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * People & projects (docs/MADAD_API.md, MM-04b): the list of a person's own files, and the page of one of them. Values go
 * out as kind, value and unit with the names of their topic; the screens write the words.
 *
 * Of a private rule nothing is here but how many there are, and that only on the page of the file.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type CardPoint from ProjectFacts
 */
final readonly class People
{
    /** The newest calls in no file that the list shows; it says how many there are. */
    private const MAX_LOOSE = 50;

    /** The newest calls, and the newest documents, that a page shows; its counts say how many there are. */
    private const MAX_ROWS = 500;

    /** What a fact says that closed its topic. */
    private const CLOSES = ['agreed', 'cancelled'];

    private const CALL_COLUMNS = ['id', 'source_app', 'title', 'title_auto', 'title_by_person', 'origin', 'file_name', 'caller_name', 'caller_number', 'caller_source', 'started_at', 'duration_ms'];

    private function __construct(private int $workspaceId, private int $userId, private string $zone) {}

    private static function of(int $workspaceId, int $userId): self
    {
        return new self($workspaceId, $userId, app(SettingsRepository::class)->timezoneFor(User::query()->find($userId)));
    }

    // ---- The list ------------------------------------------------------------------------------------------------

    /** @return array{projects: list<array<string, mixed>>, loose: array{count: int, calls: list<array<string, mixed>>}, suggestion: array{project_id: string, reason: 'number'|'name', call_ids: list<string>}|null} */
    public static function all(int $workspaceId, int $userId): array
    {
        $people = self::of($workspaceId, $userId);
        $files = $people->files()->get(['id', 'parent_id', 'name', 'kind', 'pinned']);
        $counts = ProjectFacts::countsFor($workspaceId, $userId);
        // Deleted between the two questions, a file has no counts, and is not there any more.
        $files = $files->filter(static fn (Client $file): bool => isset($counts[$file->id]))->values();
        $next = $people->nextCalls();
        $loose = $people->calls(null)->where('source_app', '!=', SourceApp::VoiceNote);
        $calls = $loose->clone()->limit(self::MAX_LOOSE)->get(self::CALL_COLUMNS);

        $rows = $files->map(fn (Client $file): array => [
            ...$file->only(['id', 'parent_id', 'name', 'kind', 'pinned']),
            ...Arr::only($counts[$file->id], ['calls', 'voice_notes', 'documents', 'read', 'knows', 'agreed', 'open']),
            'last_call_at' => $people->at($counts[$file->id]['last_call_at']),
            'next_call_at' => $people->at($next[$file->id] ?? null),
            'last_agreed' => array_map($people->point(...), $counts[$file->id]['last_agreed']),
            'to_settle' => array_map($people->point(...), $counts[$file->id]['to_settle']),
        ])->all();
        // The next call first, then who was spoken with last. By the moment, as the clock's own times go back an hour once a year.
        $order = array_map(static fn (array $row): array => [! $row['pinned'], $next[$row['id']] ?? '9', -(int) $counts[$row['id']]['last_call_at']?->getTimestamp()], $rows);
        $names = array_column($rows, 'name');
        array_multisort($order, $names, SORT_NATURAL | SORT_FLAG_CASE, $rows);

        return [
            'projects' => $rows,
            'loose' => ['count' => $calls->count() < self::MAX_LOOSE ? $calls->count() : $loose->count(), 'calls' => array_values($calls->map($people->call(...))->all())],
            'suggestion' => $people->suggestion($calls, $files),
        ];
    }

    /**
     * What was agreed or is to settle, in the shape of the page before a call, without its proof: that opens on the page.
     *
     * @param  CardPoint  $point
     * @return array<string, mixed>
     */
    private function point(array $point): array
    {
        return array_filter([
            'what' => $point['what'], 'id' => $point['id'], 'topic' => $point['topic'], 'by' => $point['by'], 'yes_by' => $point['yes_by'],
            ...self::value($point['value']),
            'at' => $this->at($point['at']), 'checked' => $point['checked'] ? null : false,
            ...($point['what'] === 'promise' ? Arr::only($point, ['due', 'late', 'times']) : []),
        ], static fn (mixed $part): bool => $part !== null);
    }

    /**
     * One question for the calls in no file: whose they could be. A number or a name that two files have says nothing.
     *
     * @param  Collection<int, CaptureSession>  $calls  newest first
     * @param  Collection<int, Client>  $files
     * @return array{project_id: string, reason: 'number'|'name', call_ids: list<string>}|null
     */
    private function suggestion(Collection $calls, Collection $files): ?array
    {
        $calls = $calls->filter(static fn (CaptureSession $call): bool => $call->caller_name !== null || $call->caller_number !== null);
        if ($calls->isEmpty() || $files->isEmpty()) {
            return null;
        }
        $numbers = $names = [];
        foreach ($files as $file) {
            // "James · Harbor Foods" is James, and Harbor Foods.
            foreach ([$file->name, ...explode('·', $file->name)] as $name) {
                $names[self::name($name)][$file->id] = true;
            }
        }
        foreach (ClientContact::query()->whereIn('client_id', $this->files()->select('id'))->get(['client_id', 'name', 'phone', 'email']) as $contact) {
            $number = PhoneNumber::read($contact->phone);
            foreach ($number?->keys() ?? [] as $key) {
                $numbers[$key][] = [$number, $contact->client_id];
            }
            $names[self::name($contact->name)][$contact->client_id] = true;
            $names[mb_strtolower((string) $contact->email)][$contact->client_id] = true;
        }
        unset($names['']);

        $found = ['number' => [], 'name' => []];
        foreach ($calls as $call) {
            $seen = [(string) $call->caller_name, (string) $call->caller_number];
            $byNumber = self::withNumber($numbers, PhoneNumber::read($call->caller_number));
            $byName = $names[mb_strtolower(trim($seen[0]))] ?? $names[mb_strtolower(trim($seen[1]))] ?? $names[self::name($seen[0])] ?? [];
            if (count($byNumber) === 1) {
                $found['number'][array_key_first($byNumber)][] = $call->id;
            } elseif (count($byName) === 1) {
                $found['name'][array_key_first($byName)][] = $call->id;
            }
        }
        $reason = $found['number'] !== [] ? 'number' : 'name';
        $project = array_key_first($found[$reason]);

        return $project === null ? null : ['project_id' => (string) $project, 'reason' => $reason, 'call_ids' => $found[$reason][$project]];
    }

    /**
     * The files that have this number. Two countries can share the end of one: +966 50 123 4567 and +971 50 123 4567 are two
     * people, and "050 123 4567" can be either.
     *
     * @param  array<array-key, list<array{0: PhoneNumber, 1: string}>>  $numbers  of all contacts, by the keys they are found under
     * @return array<string, true>
     */
    private static function withNumber(array $numbers, ?PhoneNumber $calling): array
    {
        $files = [];
        foreach ($calling?->keys() ?? [] as $key) {
            foreach ($numbers[$key] ?? [] as [$number, $file]) {
                if ($number->same($calling)) {
                    $files[$file] = true;
                }
            }
        }

        return $files;
    }

    /** A name for comparing, the same one from an Arabic and from an Urdu keyboard (علي, علی). */
    private static function name(string $name): string
    {
        return CallerMatcher::normalName(preg_match('/\p{Arabic}/u', $name) === 1 ? UrduText::fold($name) : $name);
    }

    // ---- One file ------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public static function one(Client $file): array
    {
        $known = Known::of($file);
        $people = new self((int) $file->workspace_id, (int) $file->user_id, $known->zone);
        $counts = $known->door->counts();
        $usedIn = array_count_values(array_filter(Arr::flatten(array_map(static fn (array $fact): array => Arr::only($fact['source'], ['recording_id', 'file_id']), $known->facts))));

        return [
            'project' => self::label($file),
            'next_call_at' => $people->at($people->nextCalls()[$file->id] ?? null),
            'last_call_at' => $people->at($counts['last_call_at']),
            'read' => $counts['read'],
            'counts' => [...Arr::only($counts, ['calls', 'voice_notes', 'documents', 'knows', 'agreed', 'open']), 'rules' => $counts['private']['rules']],
            'topics' => $people->topics($known),
            // No facts: the person is asked which of two readings is right. Nothing else tells of them, and without one it is not there.
            ...array_filter(['two_ways' => array_map($known->twoWays(...), $known->door->heardTwoWays())]),
            'calls' => array_values($people->calls($file->id)->limit(self::MAX_ROWS)->get(self::CALL_COLUMNS)
                ->map(fn (CaptureSession $call): array => [...$people->call($call), 'facts' => $usedIn[$call->id] ?? 0])->all()),
            'documents' => array_values(ClientFile::query()->where(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id])->whereNotNull('path')
                ->latest()->orderByDesc('id')->limit(self::MAX_ROWS)->get(['id', 'name', 'mime', 'pages', 'status', 'created_at'])
                ->map(fn (ClientFile $paper): array => [...$paper->only(['id', 'name', 'mime', 'pages', 'status']), 'added_at' => $people->at($paper->created_at), 'facts' => $usedIn[$paper->id] ?? 0])->all()),
        ];
    }

    /** @return array{id: string, name: string, kind: string|null} */
    public static function label(Client $file): array
    {
        return ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind];
    }

    /**
     * What is known, one row for each topic: what stands, what stood there before, and what is still open about it. The
     * deals first, then what papers say, what is open and what was only said, each the newest first. A yes about no topic
     * that waits for the person has a row of its own.
     *
     * @return list<array<string, mixed>>
     */
    private function topics(Known $known): array
    {
        $open = $openIds = [];
        foreach ($known->points()->all(now($this->zone)->toDateString()) as $point) {
            $open[$point['fact']['topic_id'] ?? $point['fact']['id']][] = $known->open($point);
            $openIds[$point['fact']['id']] = true;
        }
        $rows = [];
        foreach (collect($known->facts)->groupBy(static fn (array $fact): string => $fact['topic_id'] ?? $fact['id']) as $topic => $facts) {
            if ($facts[0]['topic_id'] === null && ! isset($open[$topic])) {
                continue;
            }
            $closed = $known->deals[$topic] ?? $facts->first(static fn (array $fact): bool => in_array($fact['status'], self::CLOSES, true));
            $stands = $closed ?? self::newest($facts);
            $before = $closed === null ? null : self::before($known, $closed);
            $state = match (true) {
                isset($known->deals[$topic]) => $before === null ? 'agreed' : 'changed',
                $closed !== null => $closed['status'] === 'cancelled' ? 'cancelled' : 'unsure',
                isset($openIds[$stands['id']]) => 'open',
                default => ['document' => 'document', 'user' => 'noted'][$stands['source']['type']] ?? 'said',
            };
            $rows[] = ['order' => [['document' => 1, 'open' => 2, 'said' => 3, 'noted' => 3][$state] ?? 0, -($stands['happened_at']?->getTimestamp() ?? 0)], 'row' => array_filter([
                'state' => $state, ...$known->fact($stands), 'outcome' => $stands['outcome'], 'before' => $before, 'open' => $open[$topic] ?? [],
            ], static fn (mixed $part): bool => $part !== null)];
        }
        usort($rows, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_column($rows, 'row');
    }

    /**
     * What stands where nothing was closed: the newest word with a value. A promise says when, not how much, so it comes
     * last.
     *
     * @param  Collection<int, FactRow>  $facts  newest said first
     * @return FactRow
     */
    private static function newest(Collection $facts): array
    {
        $said = $facts->where('kind', '!=', 'promise');

        return $said->first(static fn (array $fact): bool => ($fact['value'] ?? []) !== []) ?? $said->first() ?? $facts->firstOrFail();
    }

    /**
     * The deal that stood before [$deal] with another value, and its day. What the person fixed was never the deal.
     *
     * @param  FactRow  $deal
     * @return array<string, mixed>|null
     */
    private static function before(Known $known, array $deal): ?array
    {
        foreach ($known->replaced as $old) {
            if ($old['topic_id'] === $deal['topic_id'] && $old['status'] === 'agreed' && $old['verdict'] !== 'fixed' && $old['happened_at'] < $deal['happened_at']
                && $old['value'] !== null && self::value($old['value']) !== self::value($deal['value'])) {
                return array_filter([...self::value($old['value']), 'at' => $known->at($old['happened_at'])]);
            }
        }

        return null;
    }

    // ---- Both ----------------------------------------------------------------------------------------------------

    /** @return Builder<Client> the files that are not archived */
    private function files(): Builder
    {
        return Client::query()->where(['workspace_id' => $this->workspaceId, 'user_id' => $this->userId])->whereNull('archived_at');
    }

    /** @return Builder<CaptureSession> the calls and voice notes of [$file], or of no file, that are over: newest first */
    private function calls(?string $file): Builder
    {
        return CaptureSession::query()->where(['workspace_id' => $this->workspaceId, 'user_id' => $this->userId, 'client_id' => $file])
            ->where(fn (Builder $over) => $over->where('status', '!=', SessionStatus::Recording)->orWhereNotNull('ended_at'))
            ->orderByDesc('started_at')->orderByDesc('id');
    }

    /** @return array<string, mixed> with the names that the library gives the same things */
    private function call(CaptureSession $call): array
    {
        return ['id' => $call->id, 'title' => $call->displayTitle(), 'title_source' => $call->titleSource(), 'source_app' => $call->source_app->value,
            'started_at' => $this->at($call->started_at), 'duration_ms' => $call->duration_ms];
    }

    // ---- What the person says about a fact on their page ---------------------------------------------------------

    /**
     * The value of one fact of [$file] as the page shows it, for "Fix" to begin with. Null: it is of another file, or gone.
     *
     * @return array{value?: array<string, mixed>, tax?: string}|null
     */
    public static function valueOf(Client $file, string $fact): ?array
    {
        $now = self::door($file)->fact($fact);

        return $now === null ? null : self::value($now['value']);
    }

    /**
     * Right, Fix or Not important, as the apps say it (FactAnswerController). One of another file, one that is gone and one that
     * was corrected elsewhere meanwhile change nothing.
     *
     * @param  'right'|'fix'|'not_important'  $answer
     *
     * @throws ApiError the words in [$text] are no value that can stand there
     */
    public static function answer(Client $file, string $fact, string $answer, string $text = ''): bool
    {
        $door = self::door($file);
        $now = $door->fact($fact);
        if ($now === null) {
            return false;
        }
        if ($answer !== 'fix') {
            return $answer === 'right' ? $door->confirm($fact) : $door->notImportant($fact);
        }
        $read = self::typed($file, $now, $text);

        return $door->fix($fact, trim($text), $read['value'], $read['language'], $read['value'] === null ? null : $read['reader']) !== null;
    }

    /**
     * Which of two readings of [$fact] is right, or that neither is.
     *
     * @param  'first'|'second'|'neither'  $which
     * @return 'stands'|'out'|null null when it was answered another way meanwhile, is of another file or is gone
     */
    public static function heardRight(Client $file, string $fact, string $which): ?string
    {
        $door = self::door($file);

        return $door->isAsked($fact) ? $door->heardRight($fact, $which) : null;
    }

    /** @throws ApiError the words in [$text] are no value that can stand in place of [$fact] */
    public static function canStand(Client $file, string $fact, string $text): void
    {
        $now = self::door($file)->fact($fact);
        if ($now !== null) {
            self::typed($file, $now, $text);
        }
    }

    /**
     * @param  FactRow  $now
     * @return array{value: array<string, mixed>|null, language: string|null, reader: string}
     */
    private static function typed(Client $file, array $now, string $text): array
    {
        return Correction::read(trim($text), $now, self::of((int) $file->workspace_id, (int) $file->user_id)->zone);
    }

    private static function door(Client $file): ProjectFacts
    {
        return ProjectFacts::of((string) $file->id, (int) $file->workspace_id, (int) $file->user_id);
    }

    /** @return array<string, string> by file: when its next planned call is. Nothing else knows a time that is still to come */
    private function nextCalls(): array
    {
        return AssistPrep::query()->where(['workspace_id' => $this->workspaceId, 'user_id' => $this->userId])->whereIn('status', ['scheduled', 'armed'])
            ->whereNotNull('client_id')->where('scheduled_at', '>=', now())->toBase()->groupBy('client_id')->selectRaw('client_id, min(scheduled_at) as at')->pluck('at', 'client_id')->all();
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @return array{value?: array<string, mixed>, tax?: string}
     */
    private static function value(?array $value): array
    {
        return $value === null ? [] : array_filter(['value' => Known::value($value), 'tax' => $value['tax'] ?? null]);
    }

    /** A time as the call record writes it, in the person's own time zone. */
    private function at(Carbon|string|null $time): ?string
    {
        return $time === null ? null : Carbon::parse($time)->setTimezone($this->zone)->toIso8601String();
    }
}
