<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use App\Services\Assist\AssistPlans;
use App\Support\ServerNames;

/**
 * The `http` block of a session in HTTP mode (docs/API_ASSIST.md 1.9.0-q): where the app posts its live messages, and
 * the `ready` the relay would have sent first (protocol, mode, allowed modes, practice, limits, thinking, and since
 * 1.10.0 its features and rewrites).
 */
final class HttpBlock
{
    public const PROTOCOL = 1;

    /** The same limits as the relay's, but fewer messages a second: each is a request. */
    public const LIMITS = ['max_message_bytes' => 2097152, 'max_turn_chars' => 4000, 'messages_per_second' => 10];

    /** The relay's `ready.features` that HTTP mode has too (not `plan_limits`: the plan claims are the relay's). */
    public const FEATURES = ['go_deeper', 'me_speaking', 'task_lines_v2', 'prep', 'prepared', 'opening', 'practice_feedback'];

    /** The rewrite messages it takes (`deeper` only where Go deeper runs: rewrites()). */
    public const REWRITES = ['regenerate', 'shorter', 'detailed', 'deeper', 'formal', 'simpler', 'humanize', 'translate'];

    public function __construct(
        private readonly AssistPlans $plans,
        private readonly ModeChoice $modes,
        private readonly SuggestionEngine $engine,
    ) {}

    /**
     * @return array{live_url: string, ready: array<string, mixed>}
     */
    public function block(AssistSession $session): array
    {
        return ['live_url' => self::liveUrl($session), 'ready' => $this->ready($session)];
    }

    /** @return array<string, mixed> */
    public function ready(AssistSession $session): array
    {
        $allowed = array_reverse($this->plans->modes($session->workspace_id, $session->practice, $session->user_id));
        $mode = $this->modes->effective($session);
        // What the app is told here is what `mode_changed` is measured from.
        $this->modes->announce($session, $mode);

        return [
            'protocol' => self::PROTOCOL,
            'session_id' => $session->id,
            'mode' => $mode,
            'requested_mode' => $this->modes->requested($session),
            'allowed_modes' => $allowed,
            'resumed' => false,
            'practice' => $session->practice,
            'limits' => self::LIMITS,
            'thinking' => $this->engine->thinking($session, $mode),
            // What this server's HTTP mode does beyond protocol 1, as the relay's `ready.features` (since 1.10.0): the
            // apps send `go_deeper` and `me_speaking` only where it is listed.
            'features' => self::FEATURES,
            'rewrites' => $this->rewrites($session),
        ];
    }

    /**
     * The rewrites the session's card offers: all of them, but `deeper` only on a plan with Go deeper's Standard or
     * Best tier and never in Practice, so no button is there that could only say no.
     *
     * @return list<string>
     */
    private function rewrites(AssistSession $session): array
    {
        $tiers = $this->plans->tiers($session->workspace_id, $session->user_id);
        $deeper = ! $session->practice && array_intersect(['standard', 'best'], $tiers) !== [];

        return array_values(array_filter(self::REWRITES, fn (string $rewrite): bool => $deeper || $rewrite !== 'deeper'));
    }

    /** `https://<server>/api/assist/sessions/{id}/live`, on the server's name the app used, never a made-up Host. */
    public static function liveUrl(AssistSession $session): string
    {
        return ServerNames::current().'/api/assist/sessions/'.$session->id.'/live';
    }
}
