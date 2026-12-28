<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which of the relay's running calls must stop now, and which lost only a part (docs/MADAD_API.md). A ticket lasts 15
 * minutes; with this question, asked every few seconds for all calls at once, a person who was removed, signed out or
 * lost the plan loses the checks within a minute, and so does everybody when Madad in calls is switched off (CallSwitch), and a
 * customer whose language is closed (LanguageSwitch).
 * What a person may use is asked of CallRights, as for a new ticket. It writes nothing.
 */
final class CallsThatMustStop
{
    /** At most this many calls in one question. */
    public const MAX = 1000;

    /** Beside the rights, in `without`: the file chosen for the call. */
    public const FILE = 'file';

    public function __construct(private readonly CallRights $rights, private readonly CallSwitch $calls, private readonly LanguageSwitch $languages) {}

    /**
     * @param  list<string>  $calls  ids of running calls
     * @return array{stop: list<string>, without: list<array{call: string, right: string}>}
     */
    public function among(array $calls): array
    {
        $calls = array_values(array_unique($calls));
        if (! $this->calls->on()) {
            return ['stop' => $calls, 'without' => []];
        }
        $rows = $this->read($calls);
        $ids = static fn (string $of): array => array_values(array_unique(array_map(static fn (stdClass $row): int => (int) $row->{$of}, $rows)));
        $this->rights->prime($ids('workspace_id'), $ids('user_id'));

        $stop = $without = [];
        foreach ($calls as $call) {
            // A call the server does not know has no right to go on. Every reason looks the same in the answer.
            $lost = isset($rows[$call]) ? $this->lost($rows[$call]) : null;
            if ($lost === null) {
                $stop[] = $call;
            }
            foreach ($lost ?? [] as $right) {
                $without[] = ['call' => $call, 'right' => $right];
            }
        }

        return ['stop' => $stop, 'without' => $without];
    }

    /**
     * The languages of both sides as the call's row has them ([$langs]). From a row that has none, nobody has said them.
     *
     * @return array{me: mixed, them: mixed}
     */
    public static function spoken(mixed $langs): array
    {
        return ['me' => is_array($langs) ? $langs['me'] ?? null : null, 'them' => is_array($langs) ? $langs['them'] ?? null : null];
    }

    /**
     * Everything about each call, in one question.
     *
     * @param  list<string>  $calls
     * @return array<string, stdClass>
     */
    private function read(array $calls): array
    {
        return DB::table('madad_calls as m')->whereIn('m.capture_session_id', $calls)
            ->join('capture_sessions as c', 'c.id', '=', 'm.capture_session_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('workspaces as s', 's.id', '=', 'm.workspace_id')
            ->leftJoin('workspace_user as w', fn (JoinClause $on) => $on->on('w.workspace_id', '=', 'm.workspace_id')->on('w.user_id', '=', 'm.user_id'))
            ->leftJoin('devices as d', fn (JoinClause $on) => $on->on('d.id', '=', 'c.device_id')->on('d.workspace_id', '=', 'm.workspace_id')->on('d.user_id', '=', 'm.user_id'))
            ->select(['m.capture_session_id', 'm.workspace_id', 'm.user_id', 'm.rights', 'm.langs', 'm.client_id', 'm.file_version', 'c.status', 'c.created_at', 'c.deleted_at', 'u.suspended_at', 'u.is_super_admin', 's.is_test', 'w.role'])
            // Signed out, the device's row stays and its tokens go; removed, both go.
            ->selectRaw('exists (select 1 from personal_access_tokens t where t.tokenable_type = ? and t.tokenable_id = d.id and (t.expires_at is null or t.expires_at > ?)) as signed_in',
                [(new Device)->getMorphClass(), now()])
            ->get()->keyBy('capture_session_id')->all();
    }

    /**
     * The rights the call of [$row] goes on without, its file among them, or null when it must stop.
     *
     * @return list<string>|null
     */
    private function lost(stdClass $row): ?array
    {
        if ($row->suspended_at !== null
            // Not in the workspace any more, or a viewer now: they open what is shared with them and record nothing.
            || WorkspaceRole::tryFrom((string) $row->role)?->records() !== true
            || ! $row->signed_in
            || $row->deleted_at !== null
            || (! $row->is_super_admin && ! $row->is_test && ! $this->languages->isOpenFor(self::spoken(json_decode((string) $row->langs, true))))
            || ! CallTicket::runs(SessionStatus::tryFrom((string) $row->status), Carbon::parse($row->created_at))) {
            return null;
        }
        // What the newest ticket gave, less what the person has no more. The flags and plans read only these two ids.
        $had = array_values(array_intersect(CallRights::ALL, (array) json_decode((string) $row->rights, true)));
        $user = (new User)->setRawAttributes(['id' => (int) $row->user_id]);
        $on = array_values(array_intersect($had, $this->rights->switchedOn($user, (int) $row->workspace_id)));
        $has = $this->rights->inPlan($on, $user, (int) $row->workspace_id);

        if ($has === []) {
            return null;
        }
        // A file was chosen for the call and there is none now: its project was deleted, and the relay forgets it too.
        $forget = (int) $row->file_version > 0 && $row->client_id === null ? [self::FILE] : [];

        return [...array_values(array_diff($had, $has)), ...$forget];
    }
}
