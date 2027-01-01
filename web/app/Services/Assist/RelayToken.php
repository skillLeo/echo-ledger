<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The relay block of a Live Assist session (docs/API_ASSIST.md "Relay token"): the relay's address and a compact
 * HS256 token for this session, at most 15 minutes, signed with the current `assist_relay` secret. What the relay
 * checks is in services/assist-relay/src/auth.rs.
 */
final class RelayToken
{
    public const ISSUER = 'echoledger';

    public const AUDIENCE = 'assist-relay';

    public const PATH = '/v1/assist';

    /** The role of a token for the person's phone following their running session (V23-33, contract 1.10.4). */
    public const ROLE_COMPANION = 'companion';

    /**
     * A phone token's own audience (1.10.5), always with ROLE_COMPANION: a relay of 1.10.5 or later takes the two only
     * together, and an older relay (1.10.4 included) refuses the audience outright, so a phone's token can never stand
     * for the session's own.
     */
    public const AUDIENCE_COMPANION = 'assist-relay-companion';

    /** How long after the month changed a token from before it may last (lasts()). */
    private const INTO_NEW_MONTH_SECONDS = 60;

    /** The shortest a token lasts: the apps ask for the next one 2 minutes before its end, and their clock may be fast. */
    private const SHORTEST_SECONDS = 180;

    /** Asked for again this soon, a token lasts its whole time (block()). */
    private const AT_ONCE_SECONDS = 5;

    public function __construct(private readonly RelaySecret $secret, private readonly AssistPlans $plans, private readonly SettingsRepository $settings) {}

    /** `503 provider_not_configured` while the relay's address or secret is missing: checked before a session starts. */
    public function assertReady(): void
    {
        if (self::url($this->settings->get('relay.url')) === null || $this->secret->signing() === null) {
            throw new ApiError(503, 'provider_not_configured', 'Live Assist is not set up on the server yet.');
        }
    }

    /**
     * `{"url", "token", "expires_at"}` for [$session].
     *
     * @return array{url: string, token: string, expires_at: string}
     */
    public function block(AssistSession $session): array
    {
        $url = self::url($this->settings->get('relay.url'));
        // The previous secret during a rotation until the relay has the new one (RelaySecret::signing).
        $key = $this->secret->signing();
        if ($url === null || $key === null) {
            throw new ApiError(503, 'provider_not_configured', 'Live Assist is not set up on the server yet.');
        }
        $now = now()->getTimestamp();
        // An app whose clock is a minute fast or more asks again as soon as it has a short token. This one lasts its whole
        // time, as on any day: else that app would ask without a pause until the month is over.
        $atOnce = $session->claimed_at !== null && $now - $session->claimed_at->getTimestamp() < self::AT_ONCE_SECONDS;
        $expires = $now + min(900, $atOnce ? (int) config('assist.token_ttl_seconds', 900) : $this->lasts(now()));
        // Only a session's first token makes room for the reports that wait (claims()): what a running one holds stays.
        $reports = $session->claimed_at === null ? MakeAssistReportJob::waitingCents($session) : [];
        // The budget the token grants is kept on the session with the person's row locked, as Ask and the report
        // reserve theirs (AssistBudget): its unspent part is held back from what is left while the session is on.
        $claims = DB::transaction(function () use ($session, $now, $expires, $reports): array {
            User::query()->whereKey($session->user_id)->lockForUpdate()->first();
            // The last speech of the practice before, while its report is on its way: this token leaves it out, and holds
            // it, so that nobody else takes it for free.
            $speech = $session->practice ? app(PracticeSpeech::class)->onItsWay($session) : 0;
            $claims = $this->claims($session, $now, $expires, $reports, $speech);
            $session->forceFill(['claimed_cents' => (int) $claims['budget']['cents_left'] + $speech, 'claimed_at' => now()->setTimestamp($now)])->save();

            return $claims;
        });
        $token = self::sign($claims, $key);

        return ['url' => $url, 'token' => $token, 'expires_at' => now()->setTimestamp($expires)->toAtomString()];
    }

    /**
     * How many seconds a session's token asked for at [$at] lasts: `assist.token_ttl_seconds`, but no longer than a minute
     * into the next month (the console's). The relay counts down the minutes the month had left when the token was made,
     * so its app asks again at about midnight, and the new month's minutes are there.
     */
    public function lasts(Carbon $at): int
    {
        $next = $at->copy()->setTimezone($this->settings->displayTimezone())->startOfMonth()->addMonthNoOverflow();

        return min((int) config('assist.token_ttl_seconds', 900), max(self::SHORTEST_SECONDS, (int) $at->diffInSeconds($next) + self::INTO_NEW_MONTH_SECONDS));
    }

    /**
     * `{"url", "token", "expires_at"}` for the person's phone following [$session] read-only (V23-33, docs/API_ASSIST.md
     * 1.10.5): the session's person, workspace and id with `role: "companion"` and the phone's own audience
     * (AUDIENCE_COMPANION), at most 15 minutes. Nothing to spend
     * (no modes, no models, a budget of 0: the relay reads none of it for the phone), and nothing written: the session's
     * claim, its token time and the month's usage stay as they are. So it lasts as long when the month changes.
     *
     * @return array{url: string, token: string, expires_at: string}
     */
    public function companion(AssistSession $session): array
    {
        $url = self::url($this->settings->get('relay.url'));
        $key = $this->secret->signing();
        if ($url === null || $key === null) {
            throw new ApiError(503, 'provider_not_configured', 'Live Assist is not set up on the server yet.');
        }
        $now = now()->getTimestamp();
        $expires = $now + min(900, (int) config('assist.token_ttl_seconds', 900));
        $token = self::sign([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE_COMPANION,
            'sub' => (string) $session->user_id,
            'ws' => (string) $session->workspace_id,
            'sid' => $session->id,
            'plan' => $this->plans->for($session->workspace_id, $session->user_id)['claim'],
            'modes' => [],
            'models' => [],
            'budget' => ['seconds_left' => 0, 'cents_left' => 0],
            'practice' => $session->practice,
            'iat' => $now,
            'exp' => $expires,
            'jti' => (string) Str::ulid(),
            'role' => self::ROLE_COMPANION,
        ], $key);

        return ['url' => $url, 'token' => $token, 'expires_at' => now()->setTimestamp($expires)->toAtomString()];
    }

    /**
     * The token's claims. [$reports] is what the reports that have waited for a call before this one may cost, in US cents,
     * the oldest first: the budget leaves them as much as it keeps itself, at most. Without that somebody with one call
     * after the other would get their reports only after the last one: between two calls the worker rarely looks in time.
     * [$speech] US cents are spent, and not in the books yet (block()).
     *
     * @param  list<int>  $reports
     * @return array<string, mixed>
     */
    public function claims(AssistSession $session, int $issuedAt, int $expiresAt, array $reports = [], int $speech = 0): array
    {
        $plan = $this->plans->for($session->workspace_id, $session->user_id);
        $modes = $this->plans->modes($session->workspace_id, $session->practice, $session->user_id);
        $tiers = $this->plans->tiers($session->workspace_id, $session->user_id);

        $claims = [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => (string) $session->user_id,
            'ws' => (string) $session->workspace_id,
            'sid' => $session->id,
            'plan' => $plan['claim'],
            'modes' => $modes,
            // A live session's Go deeper models are its plan's tiers' (Admin › Plans may switch them apart from its modes).
            'models' => self::models($modes, $session->practice ? null : $tiers),
            // Practice's own allowance for a Practice session (1.9.0-h), the live one otherwise.
            'budget' => $this->plans->left($session->workspace_id, $session->user_id, $session->practice, exceptClaimOf: $session->id),
            'practice' => $session->practice,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'jti' => (string) Str::ulid(),
        ];
        $claims['budget']['cents_left'] = max(0, $claims['budget']['cents_left'] - $speech);
        $room = intdiv($claims['budget']['cents_left'], 2);
        foreach ($reports as $cents) {
            if ($cents <= $room) {
                $room -= $cents;
                $claims['budget']['cents_left'] -= $cents;
            }
        }
        // Since CA-A10: screen help's looks left this month (the relay allows no more, and fewer when its per-session
        // count is lower). The relay takes no picture without it, so the super admin's carries a large number.
        $claims['screen_looks_left'] = $this->plans->screenLooksLeft($session->workspace_id, $session->user_id);
        // Since V23-15 (PROTOCOL.md "Plan claims"): the Go deeper tiers and features the plan gives, the month's Go
        // deeper units left, and the grace left after the month's live minutes (0 once used, and in Practice: then the
        // relay answers no more past the minutes and the session goes on with captions). The super admin's token has
        // every tier and feature and no counts (the relay counts nothing without them).
        $claims['tiers'] = $tiers;
        $claims['features'] = $this->plans->features($session->workspace_id, $session->user_id);
        // Since 2.0.0-bv: screen help only while its flag (ca_screen_help) is on for the person, whatever the plan gives:
        // off, the relay takes no picture. The project memory (project_folder) does not depend on it.
        $user = User::query()->find($session->user_id);
        if (! $user instanceof User || ! app(InterfaceFlags::class)->active(InterfaceFlags::CA_SCREEN_HELP, $user, $session->workspace_id)) {
            $claims['features'] = array_values(array_diff($claims['features'], ['screen_help']));
            $claims['screen_looks_left'] = 0;
        }
        if (! $this->plans->hasNoLimit($session->user_id)) {
            $claims['deeper_left'] = (float) $this->plans->deeperLeft($session->workspace_id, $session->user_id);
            $claims['grace_left_secs'] = $this->plans->graceLeft($session->workspace_id, $session->user_id, $session->practice);
        }
        // Since 1.10.1: the month's Light line (CA-A10, 90% of the live budget spent), from the one setting HTTP mode
        // reads too; none where nothing switches (Practice, Free, the super admin).
        $line = $this->plans->lightAtCents($session->workspace_id, $session->user_id, $session->practice);
        if ($line !== null) {
            $claims['budget']['light_at_cents'] = $line;
        }
        // Since launch (2.3): while the month's AI spend is at its stop (AiPause) a refreshed token grants nothing to
        // spend: the relay starts no new answer and takes no picture, the call goes on with its captions, as when the
        // person's own budget is spent. An answer on its way finishes.
        if (AiPause::on()) {
            $claims['budget']['cents_left'] = 0;
            unset($claims['budget']['light_at_cents']);
            $claims['screen_looks_left'] = 0;
        }

        return $claims;
    }

    /**
     * Every model the relay may use for [$modes]: each one's primary, fallback and upgrade, and (V23-07) the routes'
     * models on the Go deeper [$tiers], the ones the modes give when null (Free: Light only).
     *
     * @param  list<string>  $modes
     * @param  list<string>|null  $tiers
     * @return list<string>
     */
    public static function models(array $modes, ?array $tiers = null): array
    {
        $models = [];
        foreach ($modes as $mode) {
            $plan = (array) config("assist.modes.{$mode}", []);
            foreach (['primary', 'fallback', 'upgrade'] as $role) {
                if (is_string($plan[$role] ?? null)) {
                    $models[] = $plan[$role];
                }
            }
        }

        return array_values(array_unique([...$models, ...AssistRoutes::models($tiers ?? AssistRoutes::tiers($modes))]));
    }

    /**
     * A compact JWS: base64url(header).base64url(claims).base64url(HMAC-SHA256).
     *
     * @param  array<string, mixed>  $claims
     */
    public static function sign(array $claims, string $key): string
    {
        $encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $signed = $encode('{"alg":"HS256","typ":"JWT"}').'.'.$encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

        return $signed.'.'.$encode(hash_hmac('sha256', $signed, $key, true));
    }

    /**
     * `wss://<relay host>/v1/assist` from the `relay.url` setting (a host, or a URL whose host is taken); null when it is
     * not set or not a host. Never from the request.
     */
    public static function url(mixed $setting): ?string
    {
        if (! is_string($setting) || trim($setting) === '') {
            return null;
        }
        $value = trim($setting);
        $host = parse_url(str_contains($value, '://') ? $value : 'wss://'.$value, PHP_URL_HOST);
        if (! is_string($host) || preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $host) !== 1) {
            return null;
        }

        return 'wss://'.strtolower($host).self::PATH;
    }
}
