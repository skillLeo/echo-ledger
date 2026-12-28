<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayToken;
use App\Services\Entitlements\Entitlements;
use App\Services\Madad\Pack\CallPack;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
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

    /** What the health report of a relay lists that is built with MADAD_ALL_ON: it shows cards that no customer may see. */
    public const RELAY_OF_THE_TRIAL = 'trial';

    public const SECONDS = 900;

    /** The usage ledger's name for what the checks during calls cost. */
    public const USE_CASE = 'call_checks';

    /** The same for its translator, when that has money of its own. */
    public const TRANSLATOR = 'call_translator';

    /** An open recording older than this is not a call any more, as for the live captions' own key. */
    public const MAX_CALL_HOURS = 4;

    /** The relay takes a ticket this long after its end, for clocks that differ: until then it may spend. */
    public const LEEWAY_SECONDS = 30;

    /** A call that is over has stopped at the relay by then, and what it spent is reported (CallsThatMustStop). */
    public const STOPPED_SECONDS = 60;

    public function __construct(
        private readonly CallKeys $keys,
        private readonly CallRights $rights,
        private readonly CallSwitch $calls,
        private readonly LanguageSwitch $languages,
        private readonly RelayHealth $relay,
        private readonly SettingsRepository $settings,
        private readonly Workspaces $workspaces,
        private readonly CheckSwitches $switches,
        private readonly Spending $spending,
    ) {}

    /**
     * A ticket for the call [$callId] of [$device]. The order of the answers says nothing about anybody else's call:
     * first whose it is, then whether it runs, then what the person may do, then the money.
     *
     * @param  array{file_id?: string|null, file_v?: int, file_ms?: int, langs?: array{me?: string|null, them?: string|null}}  $asked
     * @return array{url: string, token: string, expires_at: string, rights: list<string>, file_id: string|null, file_v: int}
     */
    public function for(Device $device, string $callId, array $asked = []): array
    {
        $came_ms = (int) now()->getTimestampMs();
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
        $spoken = ['me' => $asked['langs']['me'] ?? null, 'them' => $asked['langs']['them'] ?? null];
        $rights = array_values(array_diff($this->rights($user, $workspaceId, $spoken), EveryLine::isShownOn($device) ? [] : [EveryLine::ID]));
        $url = $this->address();

        // Under a lock on the person, so that tickets asked for at the same time never hold more than is left.
        [$row, $now, $translator] = DB::transaction(function () use ($call, $user, $workspaceId, $asked, $file, $rights, $spoken, $came_ms): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            // Locked, so that no move on the website comes between what is read here and what is saved.
            $row = MadadCall::query()->lockForUpdate()->firstOrNew(['capture_session_id' => $call->id], ['workspace_id' => $workspaceId, 'user_id' => $user->id]);
            // Who has a model for every line has money for it beside that of the call. A call that began so stays so.
            $has_purse = in_array('translate', $rights, true) && (in_array('every_line', $rights, true) || $row->translator_cents !== null);
            [$cents, $translator] = $this->mayStillSpend($user, $call->id, $has_purse);
            if (array_key_exists('file_id', $asked) && $row->client_id !== $file && self::isNewest($asked, $row, $file, $came_ms)) {
                $row->fill(['client_id' => $file, 'file_version' => (int) $row->file_version + 1]);
            }
            $now = now();
            $row->fill(['tickets' => (int) $row->tickets + 1, 'rights' => $rights, 'langs' => $spoken, 'held_cents' => $cents, 'translator_cents' => $has_purse ? $translator['ar_ur'] : ($row->translator_cents === null ? null : 0), 'live_cents' => max((int) $row->live_cents, $this->spending->ofChecks($user, $call->id) + $cents), 'ticket_ends_at' => $now->copy()->addSeconds(self::SECONDS)])->save();

            return [$row, $now, $has_purse ? $translator : null];
        });

        $claims = [...$this->claims(self::AUDIENCE, $call, $now), 'n' => $row->tickets, 'rights' => $rights];
        $langs = array_filter((array) ($asked['langs'] ?? []), is_string(...));
        if ($langs !== []) {
            $claims['langs'] = $langs;
        }
        if ($row->client_id !== null) {
            $open = Client::query()->find($row->client_id);
            $claims += ['file_id' => $row->client_id, 'file_v' => $row->file_version, ...($open === null ? [] : ['pack_v' => CallPack::savedAt($open)])];
        }

        // Asked after the call has its row: for who had none before, a check that went off for new people is off.
        $claims += $this->switches->told($user, $workspaceId);

        // Which choice counts now, also when that is no file: the app says this number with its next pick.
        return $this->answer($url, [...$claims, 'cents' => $row->held_cents, ...($translator === null ? [] : ['translator' => $translator])], $now) + ['rights' => $rights, 'file_id' => $row->client_id, 'file_v' => (int) $row->file_version];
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
        // A call that never had a ticket is not at the relay: there is nothing of it to read.
        $row = MadadCall::query()->find($callId);
        $this->planned($user, $workspaceId, $row === null ? null : CallsThatMustStop::spoken($row->langs));
        $url = $this->address();

        return $this->answer($url, [...$this->claims(self::AUDIENCE_VIEW, $call, now()), 'role' => self::ROLE_VIEW, 'rights' => []], now());
    }

    /**
     * Whether the pick of an app that asked at [$came_ms] counts. Told for the first time it does: it is the newest. Told again,
     * because its answer was lost, it names the choice the app knew and how long ago it was made. Of the pick and the last choice
     * (the call may have been moved on the website) the newer one stays. When nobody knows which that is, the pick counts only on
     * top of the choice it names.
     *
     * @param  array{file_v?: int, file_ms?: int}  $asked
     */
    private static function isNewest(array $asked, MadadCall $row, ?string $file, int $came_ms): bool
    {
        if (! isset($asked['file_v'])) {
            return true;
        }
        $isOnTop = $asked['file_v'] === (int) $row->file_version;
        if (! isset($asked['file_ms'], $row->file_chosen_ms)) {
            return $isOnTop;
        }
        $picked_ms = $came_ms - $asked['file_ms'];

        return $picked_ms > $row->file_chosen_ms || ($isOnTop && $picked_ms === $row->file_chosen_ms)
            // The website filed the call there too, so the two agree.
            || ($file !== null && CaptureSession::query()->whereKey($row->capture_session_id)->value('client_id') === $file);
    }

    /** Whether a recording of this status, open since [$since], is a call that goes on. */
    public static function runs(?SessionStatus $status, Carbon $since): bool
    {
        return $status === SessionStatus::Recording && $since->gt(now()->subHours(self::MAX_CALL_HOURS));
    }

    /**
     * US cents the call [$callId] of [$user] may spend from now on, and its translator beside it; with nothing left for either, the
     * reason. When the month gets short, the money of the call comes first.
     *
     * @return array{0: int, 1: array{cents: int, ar_ur: int}}
     */
    private function mayStillSpend(User $user, string $callId, bool $hasPurse): array
    {
        $workspaceId = self::workspaceOf($user, $callId);
        $ofCall = $this->spending->ofCall($user, $callId);
        $ofMonth = $this->spending->ofMonth($user, $workspaceId, $callId);
        $cents = max(0, min($ofCall, $ofMonth));
        $translator = $hasPurse ? $this->spending->ofTranslator($user, $callId, $ofMonth - $cents) : ['cents' => 0, 'ar_ur' => 0];
        if ($cents + $translator['ar_ur'] > 0) {
            return [$cents, $translator];
        }
        [$reason, $message] = match (true) {
            $ofCall < 1 => ['call', 'This call has used up its checks. Captions keep working.'],
            ! $this->spending->isMonthSpent($user, $workspaceId) => ['held', 'Your other calls are using the checks that are left this month. Try again in a few minutes. Captions keep working.'],
            default => ['month', 'This month\'s checks during calls are used up. Captions keep working.'],
        };
        throw new ApiError(402, 'budget_exhausted', $message, ['reason' => $reason, 'fallback' => 'captions_only']);
    }

    /** US cents [$user] may still spend this month, less what is held back for their other calls (Spending::ofMonth). */
    public function left(User $user, ?string $exceptCall = null): int
    {
        return $this->spending->ofMonth($user, self::workspaceOf($user, $exceptCall), $exceptCall);
    }

    /** The plan of a call is that of its own workspace. */
    private static function workspaceOf(User $user, ?string $callId): int
    {
        return (int) (($callId === null ? null : CaptureSession::acrossPeople()->whereKey($callId)->value('workspace_id')) ?? $user->current_workspace_id);
    }

    /**
     * What the person may use in this call, in which the sides speak [$spoken]; with nothing, the reason.
     *
     * @param  array<string, mixed>  $spoken
     * @return non-empty-list<string>
     */
    private function rights(User $user, int $workspaceId, array $spoken): array
    {
        $planned = $this->planned($user, $workspaceId, $spoken);
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', 'Checks during calls are paused for now: this month\'s AI limit is reached. Captions keep working.',
                ['reason' => AiPause::REASON, 'fallback' => 'captions_only']);
        }
        $rights = $this->rights->withEngine($planned);

        return $rights === [] ? throw CallKeys::notSetUp() : $rights;
    }

    /**
     * The rights that are on for the person and in their plan; with none, the reason. While Madad in calls is switched off, or
     * closed for the languages [$spoken] of the call (null: none are asked about), nobody hears a word about their plan.
     *
     * @param  array<string, mixed>|null  $spoken
     * @return non-empty-list<string>
     */
    private function planned(User $user, int $workspaceId, ?array $spoken): array
    {
        $on = $this->rights->switchedOn($user, $workspaceId);
        if ($on === []) {
            throw new ApiError(403, 'turned_off', 'Checks during calls are turned off for now. Captions keep working.', ['feature' => 'call_checks']);
        }
        $this->calls->check();
        if ($spoken !== null) {
            $this->languages->check($user, $workspaceId, $spoken);
        }
        $planned = $this->rights->inPlan($on, $user, $workspaceId);
        if ($planned === []) {
            throw Entitlements::locked((string) config("madad.MA-04d.rights.{$on[0]}.feature"));
        }

        return $planned;
    }

    /**
     * The relay's address for these tickets; `503` while there is none, no key, or a relay that would refuse them. The owner's
     * trial relay gets nobody from a server that is not the trial's (config madad.MX-43.is_trial).
     */
    private function address(): string
    {
        $setting = $this->settings->get('relay.url');
        $beside = self::besideThisServer($setting);
        $url = $beside ?? RelayToken::url($setting);
        if ($url === null || ! $this->keys->ready()) {
            throw CallKeys::notSetUp();
        }
        if ($beside !== null) {
            return $beside.self::PATH;
        }
        if (! self::takesCalls($this->relay->recent() ?? $this->relay->check())) {
            throw new ApiError(503, 'relay_unavailable', 'Checks are paused. Captions keep working.', ['fallback' => 'captions_only']);
        }

        return substr($url, 0, -strlen(RelayToken::PATH)).self::PATH;
    }

    /**
     * Whether a relay with this health report takes calls of this server's people. One of the trial does so for a server of the trial only.
     *
     * @param  array{ok?: bool, features?: list<string>}  $report
     */
    public static function takesCalls(array $report): bool
    {
        $features = $report['features'] ?? [];

        return ($report['ok'] ?? false) && in_array(self::RELAY_FEATURE, $features, true)
            && (! in_array(self::RELAY_OF_THE_TRIAL, $features, true) || config('madad.MX-43.is_trial') === true);
    }

    /**
     * A relay on the same computer as this server, for a call that is played there as a whole: the setting is exactly
     * `ws://127.0.0.1:<port>`, and the server runs on somebody's own computer or in the tests. A deployed server never
     * hands it out, whatever is set, and of the apps only EchoLedger Test takes it. RelayHealth asks public addresses
     * only, so its health is not asked.
     */
    private static function besideThisServer(mixed $setting): ?string
    {
        if (! app()->environment('local', 'testing') || ! is_string($setting) || preg_match('/^ws:\/\/127\.0\.0\.1:([1-9]\d{0,4})$/D', $setting, $m) !== 1) {
            return null;
        }

        return (int) $m[1] <= 65535 ? $setting : null;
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
