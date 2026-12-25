<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayToken;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use App\Services\Usage\UsagePeriod;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ticket of one captioned call (docs/MADAD_API.md): with it the app may send the call's sound to the relay for 15
 * minutes and gets what the ticket names. The relay checks it with a public key (CallKeys). It holds ids and numbers
 * only: the app can read it, so nothing stands in it that its person may not see, and no name, title or price.
 */
final class CallTicket
{
    public const AUDIENCE = 'madad-call';

    /** The ticket of the web page that follows a call: its own audience and role, which count only together. */
    public const AUDIENCE_VIEW = 'madad-view';

    public const ROLE_VIEW = 'viewer';

    public const PATH = '/v1/call';

    /** What the relay's health report lists while it takes these tickets. */
    public const RELAY_FEATURE = 'call';

    public const SECONDS = 900;

    /** The usage ledger's name for what the checks during calls cost. */
    public const USE_CASE = 'call_checks';

    /** An open recording older than this is not a call any more, as for the live captions' own key. */
    public const MAX_CALL_HOURS = 4;

    /** The relay takes a ticket this long after its end, for clocks that differ: until then it may spend. */
    public const LEEWAY_SECONDS = 30;

    public function __construct(
        private readonly CallKeys $keys,
        private readonly CallRights $rights,
        private readonly RelayHealth $relay,
        private readonly SettingsRepository $settings,
        private readonly AssistPlans $plans,
        private readonly Workspaces $workspaces,
    ) {}

    /**
     * A ticket for the call [$callId] of [$device]. The order of the answers says nothing about anybody else's call:
     * first whose it is, then whether it runs, then what the person may do, then the money.
     *
     * @param  array{file_id?: string|null, langs?: array{me?: string|null, them?: string|null}}  $asked
     * @return array{url: string, token: string, expires_at: string, rights: list<string>}
     */
    public function for(Device $device, string $callId, array $asked = []): array
    {
        $user = $device->user;
        $workspaceId = (int) $device->workspace_id;
        $call = CaptureSession::query()->where(['device_id' => $device->id, 'user_id' => $user->id, 'workspace_id' => $workspaceId])->find($callId);
        if (! $call instanceof CaptureSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        if (! self::runs($call->status, $call->created_at)) {
            throw new ApiError(409, 'session_not_recording', 'Checks need a call that is being recorded.');
        }
        $file = $this->file($asked, $user, $workspaceId);
        $this->workspaces->assertMay($user, $workspaceId, 'record');
        $rights = $this->rights($user, $workspaceId);
        $url = $this->address();

        // Under a lock on the person, so that tickets asked for at the same time never hold more than is left.
        [$row, $now] = DB::transaction(function () use ($call, $user, $workspaceId, $asked, $file, $rights): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $row = MadadCall::query()->firstOrNew(['capture_session_id' => $call->id], ['workspace_id' => $workspaceId, 'user_id' => $user->id]);
            $cents = min((int) config('madad.MA-04d.ticket_cents'), $this->left($user, $call->id));
            if ($cents < 1) {
                throw new ApiError(402, 'budget_exhausted', 'This month\'s checks during calls are used up. Captions keep working.', ['fallback' => 'captions_only']);
            }
            if (array_key_exists('file_id', $asked) && $row->client_id !== $file) {
                $row->fill(['client_id' => $file, 'file_version' => (int) $row->file_version + 1]);
            }
            $now = now();
            $row->fill(['tickets' => (int) $row->tickets + 1, 'rights' => $rights, 'held_cents' => $cents, 'ticket_ends_at' => $now->copy()->addSeconds(self::SECONDS)])->save();

            return [$row, $now];
        });

        $claims = [...$this->claims(self::AUDIENCE, $call, $now), 'n' => $row->tickets, 'rights' => $rights];
        $langs = array_filter((array) ($asked['langs'] ?? []), is_string(...));
        if ($langs !== []) {
            $claims['langs'] = $langs;
        }
        if ($row->client_id !== null) {
            $claims += ['file_id' => $row->client_id, 'file_v' => $row->file_version];
        }

        return $this->answer($url, [...$claims, 'cents' => $row->held_cents], $now) + ['rights' => $rights];
    }

    /**
     * A ticket for the web page of the call's own person: it can only read this call. No right, no money, no file, and
     * nothing is written.
     *
     * @return array{url: string, token: string, expires_at: string}
     */
    public function view(User $user, int $workspaceId, string $callId): array
    {
        $call = CaptureSession::query()->where(['user_id' => $user->id, 'workspace_id' => $workspaceId])->find($callId);
        if (! $call instanceof CaptureSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        if (! self::runs($call->status, $call->created_at)) {
            throw new ApiError(409, 'session_not_recording', 'This call is over.');
        }
        $this->planned($user, $workspaceId);
        $url = $this->address();

        return $this->answer($url, [...$this->claims(self::AUDIENCE_VIEW, $call, now()), 'role' => self::ROLE_VIEW, 'rights' => []], now());
    }

    /** Whether a recording of this status, open since [$since], is a call that goes on. */
    public static function runs(?SessionStatus $status, Carbon $since): bool
    {
        return $status === SessionStatus::Recording && $since->gt(now()->subHours(self::MAX_CALL_HOURS));
    }

    /**
     * US cents [$user] may still spend on checks this month, less what is held back for their other calls. The server's
     * super admin has no month's limit.
     */
    public function left(User $user, ?string $exceptCall = null): int
    {
        if ($this->plans->hasNoLimit($user->id)) {
            return (int) config('madad.MA-04d.month_cents');
        }
        $spent = (int) ceil(100 * (float) UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $user->id)
            ->where('use_case', self::USE_CASE)->where('billable', true)->where('occurred_at', '>=', UsagePeriod::current($this->settings)['start'])->sum('cost_usd'));
        $held = (int) MadadCall::acrossPeople()->where('user_id', $user->id)->when($exceptCall !== null, fn ($q) => $q->whereKeyNot($exceptCall))
            ->where(fn ($q) => $q->where('ticket_ends_at', '>', now()->subSeconds(self::LEEWAY_SECONDS))
                // The call goes on: its next ticket holds the same money, however long the app was away.
                ->orWhereIn('capture_session_id', CaptureSession::acrossPeople()->select('id')->where('user_id', $user->id)
                    ->where('status', SessionStatus::Recording)->where('created_at', '>', now()->subHours(self::MAX_CALL_HOURS))))
            ->sum('held_cents');

        return max(0, (int) config('madad.MA-04d.month_cents') - $spent - $held);
    }

    /**
     * What the person may use in this call; with nothing, the reason.
     *
     * @return non-empty-list<string>
     */
    private function rights(User $user, int $workspaceId): array
    {
        $planned = $this->planned($user, $workspaceId);
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', 'Checks during calls are paused for now: this month\'s AI limit is reached. Captions keep working.',
                ['reason' => AiPause::REASON, 'fallback' => 'captions_only']);
        }
        $rights = $this->rights->withEngine($planned);

        return $rights === [] ? throw CallKeys::notSetUp() : $rights;
    }

    /**
     * The rights that are on for the person and in their plan; with none, the reason.
     *
     * @return non-empty-list<string>
     */
    private function planned(User $user, int $workspaceId): array
    {
        $on = $this->rights->switchedOn($user, $workspaceId);
        if ($on === []) {
            throw new ApiError(403, 'turned_off', 'Checks during calls are turned off for now. Captions keep working.', ['feature' => 'call_checks']);
        }
        $planned = $this->rights->inPlan($on, $user, $workspaceId);
        if ($planned === []) {
            throw Entitlements::locked((string) config("madad.MA-04d.rights.{$on[0]}.feature"));
        }

        return $planned;
    }

    /** The relay's address for these tickets; `503` while there is none, no key, or a relay that would refuse them. */
    private function address(): string
    {
        $url = RelayToken::url($this->settings->get('relay.url'));
        if ($url === null || ! $this->keys->ready()) {
            throw CallKeys::notSetUp();
        }
        $report = $this->relay->recent() ?? $this->relay->check();
        if (! $report['ok'] || ! in_array(self::RELAY_FEATURE, $report['features'], true)) {
            throw new ApiError(503, 'relay_unavailable', 'Checks are paused. Captions keep working.', ['fallback' => 'captions_only']);
        }

        return substr($url, 0, -strlen(RelayToken::PATH)).self::PATH;
    }

    /**
     * The file asked for, when it is the person's own in this workspace; one that is not theirs is not found.
     *
     * @param  array{file_id?: string|null}  $asked
     */
    private function file(array $asked, User $user, int $workspaceId): ?string
    {
        $id = $asked['file_id'] ?? null;
        if ($id === null) {
            return null;
        }
        $file = Client::query()->where(['user_id' => $user->id, 'workspace_id' => $workspaceId])->find($id);
        if (! $file instanceof Client) {
            throw new ApiError(404, 'file_not_found', 'File not found.');
        }

        return (string) $file->id;
    }

    /** @return array<string, mixed> what every ticket says: who, where, which call, on which device, and until when */
    private function claims(string $audience, CaptureSession $call, Carbon $now): array
    {
        return [
            'iss' => RelayToken::ISSUER,
            'aud' => $audience,
            'sub' => (string) $call->user_id,
            'ws' => (string) $call->workspace_id,
            'sid' => $call->id,
            'dev' => (string) $call->device_id,
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + self::SECONDS,
            'jti' => (string) Str::ulid(),
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array{url: string, token: string, expires_at: string}
     */
    private function answer(string $url, array $claims, Carbon $now): array
    {
        return ['url' => $url, 'token' => $this->keys->sign($claims), 'expires_at' => $now->copy()->addSeconds(self::SECONDS)->toAtomString()];
    }
}
