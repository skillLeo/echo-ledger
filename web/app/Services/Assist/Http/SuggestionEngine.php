<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRoutes;
use App\Services\Assist\Http\Ai\ModelFailure;
use App\Services\Assist\Http\Ai\ModelGateway;
use App\Services\Assist\Http\Ai\ModelRequest;
use App\Services\Assist\Http\Prompt\Prompt;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\Assist\Http\Prompt\Transcript;
use App\Services\Usage\AiPause;
use Illuminate\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A suggestion in HTTP mode, from the question to its end: what the relay's session does for one (services/assist-relay
 * /src/session.rs), inside the request that carries the question and with the other requests of the session only
 * through the Card.
 *
 * - The budget: a suggestion's worst case (the primary and the fallback model, Urdu and Arabic priced a token a
 *   character, the longest answer) is reserved before anything is sent (AssistBudget); when the mode's does not fit,
 *   the next cheaper allowed mode answers this one question, with no `mode_changed`; when none fits, a question the
 *   person asked for gets `budget_exhausted` (retry) and one at the end of the other side's turn is held, quiet but
 *   for keep-alives, for at most `hold_max_ms`. The reservation settles to the real cost into the usage ledger.
 * - The card: a new suggestion ends the one still being written on it (`superseded`) before its own start; `cancel`
 *   ends it `cancelled`; the request that was writing it then stops without another word about it.
 * - Routes, not modes (the relay's since V23-06, config `assist.routes`): answers and help now on the answer route,
 *   rewrites on the rewrite route, Go deeper on its tier's model, streamed, with the provider's server-side fallback
 *   for refusals; a model that gives no first word within its first-token timeout, errors, is refused or drops goes to
 *   the fallback; a held model (`hold_until_complete`) is held until complete where its route doesn't stream; a model
 *   answering exactly SKIP shows nothing; with the automatic upgrade on, in Balanced a hard question also goes to the
 *   upgrade model once the draft is done, and its answer comes as `better_ready`.
 * - While Me speaks (`me_speaking`): a new question's answer is announced with `new_question` beside the one Me reads,
 *   which is let finish; nothing carries `replaces`; a fallback's answer after a broken one comes as `better_ready`.
 */
class SuggestionEngine
{
    /** Suggestions kept for the rewrites (the relay's history). */
    private const HISTORY = 20;

    /** The card's thinking levels (the relay's `Thinking`). */
    public const THINKING = ['less', 'medium', 'more'];

    /** Every answer is timed under one level: live answers never think, whatever level the card shows. */
    private const TIMED_LEVEL = 'less';

    /** The least time between two rewrites, in seconds (as the relay's). */
    private const REWRITE_GAP = 1.5;

    private const NO_TOKENS = ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0];

    /**
     * Go deeper's one-at-a-time lock lasts at least this long, and longer than its model may stay silent
     * (deeperLockSeconds()); it is renewed every DEEPER_RENEW_SECONDS while its answer streams (or its model thinks),
     * so a request that dies lets the next Go deeper in soon.
     */
    private const DEEPER_LOCK_SECONDS = 15;

    /** What the lock keeps beyond the longest silence: the renewal's own step, and the work around the model call. */
    private const DEEPER_LOCK_MARGIN_SECONDS = 5;

    private const DEEPER_RENEW_SECONDS = 3;

    /** The Go deeper lock this request holds while its answer is written (renewed by attempt()). */
    private ?Lock $deeperLock = null;

    private float $deeperRenewedAt = 0.0;

    /** The model name of a suggestion shown with no model call (Me's prepared answer, introduction or opening). */
    public const PREPARED = 'prepared';

    public function __construct(
        private readonly LiveContext $context,
        private readonly LiveState $state,
        private readonly Card $card,
        private readonly ModeChoice $modes,
        private readonly ModelGateway $models,
        private readonly AssistBudget $budget,
        private readonly AssistPlans $plans,
        private readonly PromptBuilder $builder,
        private readonly CallTranscript $transcripts,
        private readonly FirstWordsBook $firstWords,
    ) {}

    /**
     * The end of the other side's turn: a suggestion, unless they only said "okay" or Me paused suggestions.
     *
     * @param  int  $finals  how many finals the other side had sent when this one came (a held question ends past it)
     */
    public function answer(AssistSession $session, string $turnId, string $text, int $finals, EventStream $stream): void
    {
        $call = $this->context->get($session);
        if (($call['settings']['assist'] ?? 'on') === 'paused' || Text::isBackchannel($text)) {
            return;
        }
        $t0 = microtime(true);
        // A tech check is answered at once with no model call; "hello" or "one second" needs no answer at all.
        $talk = SmallTalk::of($text);
        if ($talk !== null) {
            if ($talk !== SmallTalk::OTHER) {
                $this->showPrepared($session, Origin::ANSWER, $turnId, SmallTalk::reply($talk, (string) ($call['settings']['answer_language'] ?? 'english')), false, $stream, $t0, SmallTalk::INSTANT);
            }

            return;
        }
        // One of Me's prepared questions (pack 2.1): Me's prepared answer at once, then the answer fitted to the words.
        $answer = self::preparedAnswer($call, $text);
        if ($answer !== null) {
            $draft = $this->showPrepared($session, 'prepared', $turnId, $answer, true, $stream, $t0);
            if ($draft !== null) {
                $this->start($session, Origin::answer($turnId, $text), $stream, $t0, $finals, null, $draft);
            }

            return;
        }
        $this->start($session, Origin::answer($turnId, $text), $stream, $t0, $finals);
    }

    /**
     * Me's prepared answer for the other side's words, when they match one of the prepared questions (Prepared, as the
     * relay matches).
     *
     * @param  array<string, mixed>  $call
     */
    public static function preparedAnswer(array $call, string $text): ?string
    {
        $questions = array_values(array_filter((array) ($call['prep']['questions'] ?? []), 'is_array'));
        if ($questions === []) {
            return null;
        }
        $best = Prepared::best($text, array_map(fn (array $q): string => (string) ($q['q'] ?? ''), $questions));
        $answer = $best === null ? '' : trim((string) ($questions[$best[0]]['answer'] ?? ''));

        return $answer === '' ? null : $answer;
    }

    /**
     * The client opening (pack 2.1), in the stream of the `context_update` that brought it: once a session, for a
     * meeting that isn't an interview or a practice, before the other side said anything, with suggestions on.
     */
    public function opening(AssistSession $session, EventStream $stream): void
    {
        $call = $this->context->get($session);
        $opening = trim((string) ($call['prep']['opening'] ?? ''));
        if ($opening === '' || $session->practice || ($call['brief']['meeting_type'] ?? 'general') === 'interview'
            || ($call['settings']['assist'] ?? 'on') === 'paused' || $this->transcripts->of($session)->lastFrom('other') !== null) {
            return;
        }
        if (! Cache::add('assist.live.opening.'.$session->id, true, LiveState::TTL_SECONDS)) {
            return;
        }
        $this->showPrepared($session, 'opening', null, $opening, false, $stream, microtime(true));
    }

    /** Me asked for help now: for the latest words of the other side (or the turn [$turnId]). */
    public function helpNow(AssistSession $session, ?string $turnId, EventStream $stream): void
    {
        $transcript = $this->transcripts->of($session);
        // An interview before the other side said anything: Me's prepared introduction, at once (pack 2.1), unless
        // suggestions are paused (as the relay: then help now asks the model as before).
        $call = $this->context->get($session);
        $intro = trim((string) ($call['prep']['intro'] ?? ''));
        if ($turnId === null && $intro !== '' && ($call['brief']['meeting_type'] ?? null) === 'interview' && $transcript->lastFrom('other') === null
            && ($call['settings']['assist'] ?? 'on') !== 'paused') {
            $this->showPrepared($session, 'prepared', null, $intro, false, $stream, microtime(true));

            return;
        }
        $turn = $turnId !== null ? $transcript->find($turnId) : $transcript->lastFrom('other');
        $this->start($session, Origin::helpNow($turn['id'] ?? null, $turn['text'] ?? ''), $stream, microtime(true));
    }

    /** A hint for a practice question (Them's turn [$turnId]): as for any question the other side asked. */
    public function hint(AssistSession $session, string $turnId, string $text, EventStream $stream): void
    {
        $this->start($session, Origin::answer($turnId, $text), $stream, microtime(true), $this->state->otherFinals($session));
    }

    /**
     * Me asked for another take on a finished suggestion ([$suggestionId], or the latest): a new suggestion that replaces
     * it on the card, never SKIP and never sent to the upgrade model. Of the last 20 finished suggestions, as the relay keeps.
     */
    public function rewrite(AssistSession $session, string $kind, ?string $suggestionId, ?string $language, EventStream $stream): void
    {
        // Only a suggestion with its words: `shown` and an action keep rows with none (a card cancelled before it was kept).
        $history = AssistSuggestion::query()->where('assist_session_id', $session->id)->whereNotNull('text')->orderByDesc('id')->limit(self::HISTORY)->get();
        $target = $suggestionId === null ? $history->first() : $history->firstWhere('suggestion_id', $suggestionId);
        if (! $target instanceof AssistSuggestion) {
            $stream->error('nothing_to_rewrite', 'There is no finished suggestion to change yet.');

            return;
        }
        if ($kind === 'translate' && ($language === null || $language === 'off')) {
            return;
        }
        // One change at a time, at least REWRITE_GAP after the last (as the relay): sooner, or while a rewrite or a Go
        // deeper is still being written (Shorter must not cut a Go deeper short), the press is answered rate_limited and
        // nothing is asked of a model.
        $key = 'assist:rewrite:'.$session->id;
        $writing = Cache::lock($key.':writing', 120);
        $last = Cache::get($key.':at');
        $now = (float) now()->format('U.u');
        if ($this->deeperRunning($session) || ! $writing->get()) {
            $stream->error('rate_limited', 'One change at a time: try again in a moment.', retry: true);

            return;
        }
        if (is_float($last) && $now - $last < self::REWRITE_GAP) {
            $writing->release();
            $stream->error('rate_limited', 'One change at a time: try again in a moment.', retry: true);

            return;
        }
        Cache::put($key.':at', $now, 60);
        try {
            $turn = $target->turn_id !== null ? $this->transcripts->of($session)->find($target->turn_id) : null;
            $this->start($session, Origin::rewrite($kind, $target->turn_id, $turn['text'] ?? '', (string) $target->text, $language), $stream, microtime(true), 0, $target->suggestion_id);
        } finally {
            $writing->release();
        }
    }

    /**
     * Go deeper (`go_deeper` with a turn, or the `deeper` rewrite with a suggestion): the card's answer made fuller on
     * the plan's heavier model, streamed, one at a time and `deeper_gap_ms` apart (the relay's on_go_deeper). The tier
     * is Me's `settings.deeper` within what the plan allows (`upgrade_hint` `tier_locked` when lighter) and what the
     * budget leaves; a session's heavier Go deepers stop at `assist.deeper.per_session` (`upgrade_hint`
     * `deeper_used_up`). Without a suggestion named, only the card's current answer: while a newer one is still being
     * written, `nothing_to_rewrite` with retry. Answers only offered as `better_ready` are never its target.
     */
    public function goDeeper(AssistSession $session, ?string $turnId, ?string $suggestionId, EventStream $stream): void
    {
        $key = 'assist:deeper:'.$session->id;
        $writing = Cache::lock($key.':writing', $this->deeperLockSeconds());
        if (! $writing->get()) {
            $stream->error('rate_limited', 'One Go deeper at a time: try again in a moment.', retry: true);

            return;
        }
        // Every store's lock in the framework extends Lock; one that doesn't is kept to DEEPER_LOCK_SECONDS.
        $this->deeperLock = $writing instanceof Lock ? $writing : null;
        $this->deeperRenewedAt = (float) now()->format('U.u');
        try {
            $last = Cache::get($key.':at');
            $gap = (int) config('assist.route_timing.deeper_gap_ms', 5000) / 1000;
            if (is_float($last) && (float) now()->format('U.u') - $last < $gap) {
                $stream->error('rate_limited', 'One Go deeper at a time: try again in a moment.', retry: true);

                return;
            }
            if ($suggestionId === null && $this->card->busy($session) && ($this->card->current($session)['kind'] ?? null) !== Origin::DEEPER) {
                $stream->error('nothing_to_rewrite', 'The answer is still being written: try again in a moment.', retry: true);

                return;
            }
            $history = AssistSuggestion::query()->where('assist_session_id', $session->id)->whereNotNull('text')->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '<>', 'upgrade'))
                ->orderByDesc('id')->limit(self::HISTORY)->get();
            $target = match (true) {
                $suggestionId !== null => $history->firstWhere('suggestion_id', $suggestionId),
                $turnId !== null => $history->firstWhere('turn_id', $turnId),
                default => $history->first(),
            };
            if (! $target instanceof AssistSuggestion) {
                $stream->error('nothing_to_rewrite', 'There is no finished suggestion to go deeper on yet.');

                return;
            }
            $tier = $this->deeperTier($session, $stream);
            if ($tier === null) {
                return;
            }
            $turn = $target->turn_id !== null ? $this->transcripts->of($session)->find($target->turn_id) : null;
            $this->start($session, Origin::rewrite(Origin::DEEPER, $target->turn_id, $turn['text'] ?? '', (string) $target->text), $stream, microtime(true), 0, $target->suggestion_id, tier: $tier);
        } finally {
            $this->deeperLock = null;
            $writing->release();
        }
    }

    /** Whether a Go deeper of [$session] is being written now: its lock is held, or the card is still writing one. */
    private function deeperRunning(AssistSession $session): bool
    {
        $lock = Cache::lock('assist:deeper:'.$session->id.':writing');

        return ($lock instanceof Lock && $lock->isLocked())
            || ($this->card->busy($session) && ($this->card->current($session)['kind'] ?? null) === Origin::DEEPER);
    }

    /**
     * How long Go deeper's lock lasts between renewals: longer than any silence of its model, which renews it with each
     * event. Until the first word that is a tier's first-token timeout (the route's, else the model's; Light's answer
     * fallback's too), after it the stall timeout; never below DEEPER_LOCK_SECONDS.
     */
    private function deeperLockSeconds(): int
    {
        $silence = (int) config('assist.http.stall_timeout_ms', 10000);
        $models = array_map(fn (string $tier): string => AssistRoutes::model('deeper', $tier), AssistRoutes::TIERS);
        foreach ($models as $model) {
            $silence = max($silence, AssistRoutes::lane('deeper', $model)['first_token_ms'] ?? ModelRequest::firstTokenMs($model));
        }
        $fallback = AssistRoutes::fallback('answer');
        if ($fallback !== null) {
            $silence = max($silence, ModelRequest::firstTokenMs($fallback));
        }

        return max(self::DEEPER_LOCK_SECONDS, (int) ceil($silence / 1000) + self::DEEPER_LOCK_MARGIN_SECONDS);
    }

    /** Keeps this request's Go deeper lock while its answer streams (a store that can't renew keeps it to its end). */
    private function renewDeeper(): void
    {
        $now = (float) now()->format('U.u');
        if ($this->deeperLock === null || $now - $this->deeperRenewedAt < self::DEEPER_RENEW_SECONDS) {
            return;
        }
        $this->deeperRenewedAt = $now;
        try {
            $this->deeperLock->refresh();
        } catch (\RuntimeException) {
            // Not renewable on this store: it lasts deeperLockSeconds() from its start.
        }
    }

    /**
     * The tier the next Go deeper runs on, as the relay's on_go_deeper chooses it, telling the app when it is lighter
     * than asked (`upgrade_hint` `tier_locked`); null when nothing starts: a plan with no Go deeper (Free: `tier_locked`
     * Standard), or the session's heavier Go deepers used up (`deeper_used_up`).
     *
     * Me's choice within the plan's tiers (and in Practice the models its modes allow); a mode the budget stepped down
     * lowers it quietly, and past the month's Light line (CA-A10, ModeChoice::lightZone) it is Light, quietly, and
     * counts nothing. The month's units are taken with the reservation (reserve(), under the person's lock).
     */
    private function deeperTier(AssistSession $session, EventStream $stream): ?string
    {
        $plan = $this->plans->tiers($session->workspace_id, $session->user_id);
        if (! in_array('standard', $plan, true) && ! in_array('best', $plan, true)) {
            // Free has no Go deeper (CA-A10): the upgrade line's code, and nothing starts. Answers go on.
            $stream->send('upgrade_hint', ['code' => 'tier_locked', 'tier' => 'standard']);

            return null;
        }
        // The mode as the budget leaves it, and the cents left it was chosen from (read once).
        $mode = $this->modes->choose($session, $this->modes->requested($session));
        if ($this->modes->lightZone($session, $mode['cents_left'])) {
            // Past the month's Light line Go deeper runs on Light, quietly, before anything else: no upgrade line about
            // the tier asked for, no unit.
            return 'light';
        }
        $asked = $this->context->get($session)['settings']['deeper'] ?? null;
        $choice = in_array($asked, AssistRoutes::TIERS, true) ? $asked : 'standard';
        // A live session's tiers are the plan's switches alone (Admin › Plans may switch them apart from its modes), as
        // the relay token's models; Practice keeps to the tiers its own modes give.
        $allowed = $session->practice ? AssistRoutes::tiers($this->plans->modes($session->workspace_id, true, $session->user_id)) : $plan;
        $has = fn (string $tier): bool => $tier === 'light'
            || (in_array($tier, $plan, true) && in_array($tier, $allowed, true) && $this->enabled(AssistRoutes::model('deeper', $tier)));
        if ($choice === 'best' && $has('best')) {
            $tier = 'best';
        } elseif ($choice !== 'light' && $has('standard')) {
            if ($choice === 'best') {
                $stream->send('upgrade_hint', ['code' => 'tier_locked', 'tier' => 'best']);
            }
            $tier = 'standard';
        } else {
            if ($choice !== 'light') {
                $stream->send('upgrade_hint', ['code' => 'tier_locked', 'tier' => 'standard']);
            }
            $tier = 'light';
        }
        // A mode the budget stepped down lowers the tier quietly (deep and max Best, balanced Standard, fast Light).
        if ($mode['cause'] === ModeChoice::CAUSE_BUDGET && $mode['mode'] !== 'captions_only') {
            $cap = (int) array_search(AssistRoutes::modeTier($mode['mode']), AssistRoutes::TIERS, true);
            $tier = AssistRoutes::TIERS[min($cap, (int) array_search($tier, AssistRoutes::TIERS, true))];
        }
        if ($tier !== 'light' && ! $this->plans->hasNoLimit($session->user_id)) {
            $claim = AssistPlans::config((string) ($session->plan ?? $this->plans->for($session->workspace_id)['key']))['claim'];
            if ($this->state->deepers($session) >= self::deeperPerSession($claim, $plan)) {
                $stream->send('upgrade_hint', ['code' => 'deeper_used_up', 'tier' => $tier]);

                return null;
            }
        }

        return $tier;
    }

    /**
     * A session's heavier Go deepers (`assist.deeper.per_session`): the plan's claim's, or the tier its switches give
     * when that is more (Standard Pro's, Best Ultra's). So a Free plan with Standard switched on has Go deeper in a
     * session, as many as its month's units leave (reserve()), not none.
     *
     * @param  list<string>  $tiers  the plan's tiers (AssistPlans::tiers)
     */
    private static function deeperPerSession(string $claim, array $tiers): int
    {
        $cap = fn (string $of): int => (int) config("assist.deeper.per_session.{$of}", PHP_INT_MAX);
        $byTier = match (true) {
            in_array('best', $tiers, true) => 'ultra',
            in_array('standard', $tiers, true) => 'pro',
            default => 'free',
        };

        return max($cap($claim), $cap($byTier));
    }

    /** A Go deeper tier's units (config assist.tier_units: Standard 1, Best 2.5); Light counts none. */
    private static function deeperUnits(string $tier): float
    {
        return $tier === 'light' ? 0.0 : (float) config("assist.tier_units.{$tier}", 1.0);
    }

    /** The card's thinking level for [$session]'s next request: less (default), medium or more. */
    public function level(AssistSession $session): string
    {
        $level = $this->context->get($session)['settings']['thinking'] ?? null;

        return in_array($level, self::THINKING, true) ? $level : 'less';
    }

    /**
     * The thinking level the card shows and the expected wait for the first words with the mode's model (the relay's
     * `thinking` message): the live median of the latest answers (FirstWordsBook), the settings' estimate before
     * there are enough. Live answers never think, so every level has the same wait.
     *
     * @return array{level: string, model: string, first_words_ms: array{less: int, medium: int, more: int, measured: bool}}
     */
    public function thinking(AssistSession $session, ?string $mode = null): array
    {
        $mode ??= $this->modes->effective($session);
        $model = (string) config("assist.modes.{$mode}.primary", config('assist.modes.balanced.primary', ''));
        $median = $this->firstWords->median($model, self::TIMED_LEVEL);
        $wait = $median ?? (int) config('assist.thinking.first_words_ms.less', 800);

        return ['level' => $this->level($session), 'model' => $model, 'first_words_ms' => ['less' => $wait, 'medium' => $wait, 'more' => $wait, 'measured' => $median !== null]];
    }

    /**
     * The most tokens an answer may write (config assist.answers; the relay's answer_tokens): its kind's cap, with
     * room for the language-help line on an answer or help now, and for a Roman Urdu or Urdu/Arabic-script answer.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function answerTokens(Origin $origin, array $settings): int
    {
        $caps = (array) config('assist.answers', []);
        $cap = fn (string $name, int $default): int => (int) ($caps[$name] ?? $default);
        $base = match ($origin->kind) {
            'shorter' => $cap('shorter', 120),
            'detailed' => $cap('detailed', 350),
            'deeper' => $cap('deeper', 900),
            'translate' => $cap('translate', 200),
            default => $cap('natural', 120),
        };
        $line = ! $origin->isRewrite() && ! in_array($settings['language_help'] ?? 'off', ['off', null, ''], true) ? $cap('language_line', 80) : 0;
        $language = $origin->kind === 'translate' ? 0 : match ($settings['answer_language'] ?? 'english') {
            'roman_urdu' => $cap('roman_urdu', 60),
            'urdu', 'ur', 'arabic', 'ar' => $cap('urdu_script', 150),
            default => 0,
        };

        return $base + $line + $language;
    }

    /** Ends the suggestion being written ([$suggestionId], or whichever is on the card) as cancelled. */
    public function cancel(AssistSession $session, ?string $suggestionId, EventStream $stream): void
    {
        // A prepared answer on the card stays; the answer fitted to it is dropped (as the relay's cancel).
        $this->card->keep($session);
        $ended = $this->card->end($session, $suggestionId, 'cancelled');
        if ($ended !== null) {
            $this->endByOther($session, $ended, $stream);
        }
        // And one Me was reading when a newer question came (all shown ones, when none is named).
        foreach ($this->card->endBeside($session, $suggestionId, 'cancelled') as $beside) {
            $this->endByOther($session, $beside, $stream);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Starting
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * @param  string|null  $tailor  a prepared answer just shown: this answer is fitted to it, unseen until its first words
     */
    private function start(AssistSession $session, Origin $origin, EventStream $stream, float $t0, int $finals = 0, ?string $replaces = null, ?string $tailor = null, ?string $tier = null): void
    {
        // Since launch (2.3): no new suggestion while the month's AI spend is at its stop (AiPause); one on its way
        // finishes, and the call's captions go on.
        if (AiPause::on()) {
            if ($origin->explicit()) {
                $stream->error('budget_exhausted', AiPause::SUGGESTIONS);
            }

            return;
        }
        $mode = $this->modes->evaluate($session, $stream, 'request');
        if ($mode === 'captions_only') {
            if ($origin->explicit()) {
                $stream->error('budget_exhausted', $this->offWords($session));
            }

            return;
        }
        // Read once: the hold is sized for this level and the answer runs at it, whatever the card switches to meanwhile.
        $thinking = $this->level($session);
        $plans = $this->candidates($session, $origin, $this->context->get($session), $this->transcripts->of($session), $mode, $thinking, $tier);
        $run = $this->reserve($session, $origin, $plans, $t0, $replaces);
        if (is_string($run)) {
            // The month's Go deeper units are gone (another session of the person may just have taken the last ones).
            $stream->send('upgrade_hint', ['code' => 'deeper_used_up', 'tier' => $run]);

            return;
        }
        if ($run !== null && $tailor !== null) {
            // Written unseen beside the prepared answer: no upgrade, and the card stays the prepared one's for now.
            $this->releaseUpgrade($run);
            $run->upgrade = null;
            $run->tailor = $tailor;
            $run->draftShownAt = microtime(true);
            $this->execute($session, $run, $stream);
            $this->modes->evaluate($session, $stream, 'spend');

            return;
        }
        if ($run === null && $tailor !== null) {
            // No budget free for it now: the prepared answer stays as it is.
            return;
        }
        if ($run === null) {
            if ($origin->explicit()) {
                // The person asked: they hear why and may ask again.
                $stream->error('budget_exhausted', 'Not enough budget is free for a suggestion right now. Try again in a moment.', true);

                return;
            }
            // The end of a turn: held quietly and started when calls in flight release their reservations.
            $run = $plans === [] ? null : $this->hold($session, $origin, $plans, $stream, $t0, $finals, $replaces);
            if ($run === null) {
                return;
            }
        }
        // While Me speaks, the answer Me is reading finishes and the new question's answer is announced beside it.
        $speaking = $this->state->speaking($session);
        $newQuestion = in_array($origin->kind, [Origin::ANSWER, Origin::HELP_NOW], true);
        $claim = $this->card->claim($session, $this->record($run), beside: $speaking && $newQuestion);
        foreach (array_filter([$claim['ended'], ...$claim['also']]) as $ended) {
            // One answer on the card at a time: the one still being written ends before this one starts.
            $this->endByOther($session, $ended, $stream);
        }
        if ($origin->isDeeper()) {
            // Go deeper's gap counts from an answer that started, not from a press refused.
            Cache::put('assist:deeper:'.$session->id.':at', (float) now()->format('U.u'), 60);
        }
        if ($speaking) {
            $run->replaces = null;
            if ($newQuestion) {
                $stream->send('new_question', ['suggestion_id' => $run->id, 'turn_id' => $origin->turnId]);
            }
        }
        $this->emitStart($stream, $run);
        $this->execute($session, $run, $stream);
        $this->modes->evaluate($session, $stream, 'spend');
    }

    /**
     * What the gate may start, routes not modes (the relay's since V23-06): an answer or help now on the answer route, a
     * rewrite on the rewrite route, each one model and its fallback whatever the mode; Go deeper on [$tier]'s model and
     * then each lighter tier, so a budget that can't take the heavier one gets the next. The mode names the
     * suggestion and decides the automatic upgrade.
     *
     * @param  array<string, mixed>  $call
     * @return list<array{mode: string, primary: string, fallback: string|null, upgrade: string|null, max: int, thinking: string, prompt: Prompt, cents: int, upgrade_cents: int, lane: array<string, mixed>, tier: string|null}>
     */
    private function candidates(AssistSession $session, Origin $origin, array $call, Transcript $transcript, string $mode, string $thinking, ?string $tier = null): array
    {
        $settings = (array) ($call['settings'] ?? []);
        $prompt = $this->builder->build($call + ['tag' => PromptBuilder::tag((string) $session->id)], $transcript, $origin, 'full');
        $cap = self::answerTokens($origin, $settings);
        $fallbackOf = function (string $route): ?string {
            $fallback = AssistRoutes::fallback($route);

            return $fallback !== null && $this->enabled($fallback) ? $fallback : null;
        };
        $candidates = [];
        if ($origin->isDeeper()) {
            $at = (int) array_search($tier ?? 'light', AssistRoutes::TIERS, true);
            for ($i = $at; $i >= 0; $i--) {
                $step = AssistRoutes::TIERS[$i];
                $model = AssistRoutes::model('deeper', $step);
                if (! $this->enabled($model)) {
                    continue;
                }
                $lane = AssistRoutes::lane('deeper', $model);
                $heavier = $lane['thinking_tokens'] > 0 || $lane['beta'] !== null;
                // Its visible cap within the route's, and room for its thinking on top (held by the budget too).
                $max = min($cap, $lane['max_output_tokens']) + $lane['thinking_tokens'];
                $fallback = $heavier ? null : $fallbackOf('answer');
                $bound = $lane['beta'] !== null
                    ? Pricing::boundWithFallback($model, $prompt->upperTokens(), $prompt->upperCacheableTokens(), $max)
                    : Pricing::bound($model, $prompt->upperTokens(), $prompt->upperCacheableTokens(), $max);
                $worstFallback = $fallback !== null ? Pricing::bound($fallback, $prompt->upperTokens(), $prompt->upperCacheableTokens(), $max) : 0;
                $candidates[] = ['mode' => $mode, 'primary' => $model, 'fallback' => $fallback, 'upgrade' => null, 'max' => $max, 'thinking' => $thinking, 'prompt' => $prompt,
                    'cents' => self::cents($bound + $worstFallback), 'upgrade_cents' => 0, 'lane' => $lane, 'tier' => $step];
            }

            return $candidates;
        }
        $route = $origin->isRewrite() ? 'rewrite' : 'answer';
        $primary = AssistRoutes::model($route, AssistRoutes::modeTier($mode));
        if (! $this->enabled($primary)) {
            return [];
        }
        $fallback = $fallbackOf($route);
        $config = (array) config("assist.modes.{$mode}", []);
        $upgrade = (bool) config('assist.upgrade.automatic', false) && isset($config['upgrade']) && $this->enabled((string) $config['upgrade'])
            && in_array($origin->kind, [Origin::ANSWER, Origin::HELP_NOW], true) && $this->hard($origin->question) ? (string) $config['upgrade'] : null;
        // Both models can bill (the primary failing after its request was taken), upper-bound tokens throughout.
        $worst = fn (string $model): int => Pricing::bound($model, $prompt->upperTokens(), $prompt->upperCacheableTokens(), $cap);

        return [[
            'mode' => $mode, 'primary' => $primary, 'fallback' => $fallback, 'upgrade' => $upgrade, 'max' => $cap, 'thinking' => $thinking, 'prompt' => $prompt,
            'cents' => self::cents($worst($primary) + ($fallback !== null ? $worst($fallback) : 0)),
            'upgrade_cents' => $upgrade !== null ? self::cents($worst($upgrade)) : 0,
            'lane' => AssistRoutes::lane($route, $primary), 'tier' => null,
        ]];
    }

    /**
     * Reserves the first candidate that fits what is free (AssistBudget), with its upgrade when that fits beside it.
     * A Go deeper on Standard or Best takes its units of the person's month with it, in the same lock: Best steps to
     * Standard when fewer than its units are left, and with fewer than Standard's nothing starts (never Light instead).
     * Null when nothing fits; the tier, when Go deeper's units ran out.
     *
     * @param  list<array{mode: string, primary: string, fallback: string|null, upgrade: string|null, max: int, thinking: string, prompt: Prompt, cents: int, upgrade_cents: int, lane: array<string, mixed>, tier: string|null}>  $candidates
     */
    private function reserve(AssistSession $session, Origin $origin, array $candidates, float $t0, ?string $replaces): Run|string|null
    {
        $usedUp = null;
        foreach ($candidates as $plan) {
            $id = self::id();
            $units = $origin->isDeeper() ? self::deeperUnits((string) ($plan['tier'] ?? 'light')) : 0.0;
            if ($usedUp !== null && $units <= 0) {
                break;
            }
            $reservation = $units > 0
                ? $this->budget->reserveDeeper($session, $origin->kind, $plan['primary'], $plan['cents'], $id, $plan['mode'], $units)
                : $this->budget->reserve($session, $origin->kind, $plan['primary'], $plan['cents'], $id, $plan['mode']);
            if ($reservation === AssistBudget::UNITS_USED_UP) {
                $usedUp = (string) $plan['tier'];

                continue;
            }
            if (! $reservation instanceof AssistUsage) {
                continue;
            }
            $upgrade = null;
            if ($plan['upgrade'] !== null) {
                $upgradeId = self::id();
                $upgrade = ['id' => $upgradeId, 'model' => $plan['upgrade'], 'max' => $plan['max'], 'prompt' => $plan['prompt'], 'cents' => $plan['upgrade_cents'],
                    'reservation' => $this->budget->reserve($session, 'upgrade', $plan['upgrade'], $plan['upgrade_cents'], $upgradeId, $plan['mode'])];
                // No room for the upgrade beside the draft: the draft alone, in this mode.
                $upgrade = $upgrade['reservation'] === null ? null : $upgrade;
            }

            $run = new Run($id, $origin, $plan['mode'], $plan['primary'], $plan['fallback'], $plan['prompt'], $plan['max'], $reservation, $t0, $replaces, $upgrade);
            $run->thinking = $plan['thinking'];
            $run->lane = $plan['lane'];
            $run->tier = $plan['tier'];

            return $run;
        }

        return $usedUp;
    }

    /**
     * A question the gate turned away waits, quiet but for keep-alives: it starts when calls in flight release their
     * reservations, and is dropped when Me speaks, the other side sends another final, `hold_max_ms` pass, or the
     * stream's time or the app is gone.
     *
     * @param  list<array{mode: string, primary: string, fallback: string|null, upgrade: string|null, max: int, thinking: string, prompt: Prompt, cents: int, upgrade_cents: int, lane: array<string, mixed>, tier: string|null}>  $candidates
     */
    private function hold(AssistSession $session, Origin $origin, array $candidates, EventStream $stream, float $t0, int $finals, ?string $replaces): ?Run
    {
        $stream->keepAlive();
        $lastKeepAlive = microtime(true);
        while (true) {
            usleep(max(1, (int) config('assist.http.hold_poll_ms', 150)) * 1000);
            $now = microtime(true);
            $me = $this->context->lastMe($session);
            if ($stream->aborted() || $stream->expired() || ($now - $t0) * 1000 > (int) config('assist.http.hold_max_ms', 5000)
                || ($me !== null && $me > (int) floor($t0 * 1000)) || $this->state->otherFinals($session) > $finals) {
                return null;
            }
            if ($now - $lastKeepAlive >= 1.0) {
                $stream->keepAlive();
                $lastKeepAlive = $now;
            }
            $run = $this->reserve($session, $origin, $candidates, $t0, $replaces);
            if ($run instanceof Run) {
                return $run;
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Writing
    // ---------------------------------------------------------------------------------------------------------------

    private function execute(AssistSession $session, Run $run, EventStream $stream): void
    {
        $current = $run;
        while ($current !== null) {
            try {
                $this->attempt($session, $current, $stream);

                return;
            } catch (ModelFailure $e) {
                $current = $this->failover($session, $current, $stream, $e);
            } catch (\Throwable $e) {
                // Whatever else goes wrong while writing is a failed attempt: the fallback answers, or the suggestion
                // ends with an error, and its reservation is settled. Never the call's words in the log.
                Log::warning('Live Assist suggestion attempt failed', ['session' => $session->id, 'suggestion' => $current->id, 'error' => $e::class]);
                $current = $this->failover($session, $current, $stream, new ModelFailure(ModelFailure::UNAVAILABLE));
            }
        }
    }

    /** One attempt on the run's model: ends the suggestion itself unless the model fails (then it throws). */
    private function attempt(AssistSession $session, Run $run, EventStream $stream): void
    {
        // A held model is held until complete, unless its route streams it (Go deeper, with server-side fallback).
        $run->hold = ! ($run->lane['stream'] ?? false) && (bool) config("assist.models.{$run->model}.hold_until_complete", false);
        $request = $run->lane !== null ? ModelRequest::onLane($run->model, $run->prompt, $run->max, $run->lane) : ModelRequest::for($run->model, $run->prompt, $run->max);
        foreach ($this->models->stream($request) as $event) {
            if ($stream->aborted()) {
                $this->gone($session, $run);

                return;
            }
            if ($stream->expired()) {
                throw new ModelFailure(ModelFailure::TIMEOUT);
            }
            $this->renewDeeper();
            if ($event->opened !== null) {
                // What a cancel is charged: the input side as the provider counted it.
                $run->opened = $event->opened;

                continue;
            }
            if ($event->working) {
                continue;
            }
            if ($event->handoff !== null) {
                // The next attempt, on the fallback's model: a cut-short answer bills its words at that model's price.
                $run->handoffs[] = ['model' => $event->handoff, 'at' => strlen($run->text)];

                continue;
            }
            if ($event->refusal !== null) {
                // Declined, and the provider's fallback model goes on in the same stream: nothing shown is taken back.
                $run->refusal = $event->refusal;

                continue;
            }
            if ($event->usage !== null) {
                $run->usage = $event->usage;
                $run->attempts = $event->attempts;

                continue;
            }
            $now = microtime(true);
            $run->firstTokenAt ??= $now;
            $run->lastTokenAt = $now;
            $piece = $run->plain !== null ? $run->plain->feed((string) $event->text) : (string) $event->text;
            $run->text .= $piece;
            // Somebody else may have ended this suggestion: looked at most every tenth of a second (a token sent
            // after its end changes nothing on the card).
            if ($now - $run->checkedAt >= (int) config('assist.http.card_check_ms', 100) / 1000) {
                $run->checkedAt = $now;
                if (! $this->mine($session, $run)) {
                    $this->lost($session, $run);

                    return;
                }
            }
            if ($run->hold) {
                continue;
            }
            $release = $run->gate->feed($piece);
            if ($release !== null && ! $this->release($session, $run, $stream, $release)) {
                return;
            }
        }
        // The words the plain filter still held (the start of a last line).
        $held = $run->plain?->finish() ?? '';
        if ($held !== '') {
            $run->text .= $held;
            $release = $run->hold ? null : $run->gate->feed($held);
            if ($release !== null && ! $this->release($session, $run, $stream, $release)) {
                return;
            }
        }
        if (! $this->mine($session, $run)) {
            $this->lost($session, $run);

            return;
        }
        if ($run->hold) {
            // The whole answer arrived without a refusal: now it may be shown.
            $release = $run->gate->feed($run->text);
            if ($release !== null && ! $this->release($session, $run, $stream, $release)) {
                return;
            }
        }
        $rest = $run->gate->finish();
        if ($rest === null) {
            $this->finishSkip($session, $run, $stream);

            return;
        }
        if (! $this->release($session, $run, $stream, $rest)) {
            return;
        }
        $this->finishDone($session, $run, $stream);
    }

    /**
     * Whether [$run] may go on: the suggestion being written on the card, or, for an answer fitted to a prepared one
     * and still unseen, the prepared one still on the card.
     */
    private function mine(AssistSession $session, Run $run): bool
    {
        if ($run->better) {
            // Written unseen beside the card (Me is speaking): nobody else ends it.
            return true;
        }
        if ($run->tailor !== null && (! $run->resolved || $run->hidden)) {
            return $this->card->done($session, $run->tailor);
        }

        return $this->card->writing($session, $run->id);
    }

    /**
     * Sends the next words of [$run]. An answer fitted to a prepared one decides at its first words: it replaces the
     * prepared one when that has been on the card for `assist.prepared.swap_ms` or less and Me has not spoken since the
     * question; otherwise it goes on unseen and comes as `better_ready`. False when it was dropped (the prepared one is
     * no longer on the card): its reservation is settled and nothing more is said.
     */
    private function release(AssistSession $session, Run $run, EventStream $stream, string $text): bool
    {
        if ($run->tailor !== null && ! $run->resolved) {
            $fresh = (microtime(true) - $run->draftShownAt) * 1000 <= (int) config('assist.prepared.swap_ms', 1500);
            if ($fresh && ! $this->spoke($session, $run) && $this->card->claim($session, $this->record($run), $run->tailor)['claimed']) {
                $run->resolved = true;
                $run->replaces = $run->tailor;
                $this->emitStart($stream, $run);
            } elseif ($this->card->done($session, $run->tailor)) {
                $run->resolved = true;
                $run->hidden = true;
            } else {
                $this->settle($session, $run, 'discarded');

                return false;
            }
        }
        if (! $run->hidden && ! $run->better) {
            $this->sendText($session, $run, $stream, $text);
        }

        return true;
    }

    private function finishDone(AssistSession $session, Run $run, EventStream $stream): void
    {
        if ($run->better) {
            // A fallback's answer after a broken one while Me spoke: offered, never swapped in.
            $text = Text::unmarked(trim($run->text));
            if ($text === '') {
                $this->settle($session, $run, 'discarded');

                return;
            }
            $run->firstSentAt = microtime(true);
            $stream->send('better_ready', ['suggestion_id' => $run->id, 'for_suggestion' => $run->replaces, 'text' => $text]);
            $this->settle($session, $run, 'done');
            $this->remember($session, $run, $run->replaces, 'upgrade');

            return;
        }
        if ($run->hidden) {
            // Finished unseen beside the prepared answer (Me may be reading it): offered, never swapped in.
            $text = Text::unmarked(trim($run->text));
            if ($text === '' || ! $this->card->done($session, (string) $run->tailor)) {
                $this->settle($session, $run, 'discarded');

                return;
            }
            $run->firstSentAt = microtime(true);
            $stream->send('better_ready', ['suggestion_id' => $run->id, 'for_suggestion' => $run->tailor, 'text' => $text]);
            $this->settle($session, $run, 'done');
            $this->remember($session, $run, $run->tailor, 'upgrade');

            return;
        }
        if (! $this->card->finish($session, $run->id, 'done')) {
            $this->lost($session, $run);

            return;
        }
        $this->checkLanguageLine($session, $run);
        $stream->send('suggestion_end', [
            'suggestion_id' => $run->id, 'status' => 'done', 'model' => $run->model, 'latency' => $this->latency($run), 'usage' => $this->usageReport($run),
        ]);
        // The live median of each level's wait (as the relay keeps it): request to the first words on the card, for an
        // answer its own model wrote.
        if (! $run->fallbackUsed && $run->firstSentAt !== null) {
            $this->firstWords->record($run->model, self::TIMED_LEVEL, (int) round(($run->firstSentAt - $run->requestedAt) * 1000));
        }
        $this->settle($session, $run, 'done');
        $this->remember($session, $run, $run->replaces, $run->origin->kind);
        $this->upgrade($session, $run, $stream);
    }

    private function finishSkip(AssistSession $session, Run $run, EventStream $stream): void
    {
        if ($run->better || ($run->tailor !== null && ! $run->resolved)) {
            // SKIP beside a prepared answer: the prepared one stays, and nothing is said.
            $this->settle($session, $run, 'skip');

            return;
        }
        if (! $this->card->finish($session, $run->id, 'skipped')) {
            $this->lost($session, $run);

            return;
        }
        $stream->send('skip', ['suggestion_id' => $run->id, 'turn_id' => $run->origin->turnId, 'latency' => $this->latency($run), 'usage' => $this->usageReport($run)]);
        $this->settle($session, $run, 'skip');
    }

    /** Another request ended this suggestion (it sent the end): this one stops without a word and settles. */
    private function lost(AssistSession $session, Run $run): void
    {
        $this->settle($session, $run, $this->card->endedAs($session, $run->id) ?? 'superseded');
    }

    /** The app closed the connection: nobody reads this suggestion any more. */
    private function gone(AssistSession $session, Run $run): void
    {
        $this->card->finish($session, $run->id, 'failed');
        $this->settle($session, $run, 'cancelled');
    }

    /** A model failed: the fallback answers when there is one, otherwise the suggestion ends with an error. */
    private function failover(AssistSession $session, Run $run, EventStream $stream, ModelFailure $e): ?Run
    {
        // A first word that never came counts in its level's median at its timeout, as on the relay.
        if ($e->reason === ModelFailure::TIMEOUT && ! $run->fallbackUsed && $run->firstTokenAt === null) {
            $this->firstWords->record($run->model, self::TIMED_LEVEL, ModelRequest::firstTokenMs($run->model));
        }
        $out = $stream->expired() || $stream->aborted();
        if ($e->reason === ModelFailure::DECLINED) {
            $run->refusal ??= 'unspecified';
        }
        if ($run->better) {
            // Unseen while Me spoke: failing, nothing is offered.
            $this->settle($session, $run, 'error', $e->billed(), error: $e->code());

            return null;
        }
        if ($run->origin->isDeeper() && $e->reason === ModelFailure::DECLINED && ($run->fallback === null || $out)) {
            // Go deeper refused with no fallback left: it ends superseded, and the card keeps the answer it replaces.
            if ($this->card->finish($session, $run->id, 'superseded')) {
                $stream->send('suggestion_end', ['suggestion_id' => $run->id, 'status' => 'superseded', 'model' => $run->model, 'latency' => $this->latency($run), 'usage' => $this->usageReport($run)]);
            }
            $this->settle($session, $run, 'superseded', $e->billed());

            return null;
        }
        if ($run->tailor !== null && (! $run->resolved || $run->hidden)) {
            // Unseen beside a prepared answer: its fallback tries quietly; failing, the prepared answer stays.
            if ($run->fallback !== null && ! $out && ! $run->hidden) {
                $this->giveUp($run, $e);
                $run->switchTo($run->fallback);

                return $run;
            }
            $this->settle($session, $run, 'error', $e->billed(), error: $e->code());

            return null;
        }
        if ($run->fallback !== null && ! $out) {
            if (! $run->gate->isOpen()) {
                // Nothing reached the card yet: the same suggestion on the fallback model. The attempt given up is
                // charged first (its estimate when the provider sent no counts), unless the provider turned the
                // request away unprocessed.
                $this->giveUp($run, $e);
                $run->switchTo($run->fallback);

                return $run;
            }

            return $this->replaceOnFallback($session, $run, $stream, $e);
        }
        $mine = $this->card->finish($session, $run->id, 'failed');
        if ($mine) {
            $stream->error($e->code(), $e->plain(), $e->retryable(), $run->id);
        }
        $this->settle($session, $run, 'error', $e->billed(), error: $e->code());

        return null;
    }

    /**
     * A suggestion broke after its first words (a refusal, or the connection dropped): it ends `superseded` and the
     * fallback model answers the same request as a new suggestion that `replaces` it, timed from the same question. A
     * Balanced draft's upgrade carries over to it.
     */
    private function replaceOnFallback(AssistSession $session, Run $run, EventStream $stream, ModelFailure $e): ?Run
    {
        $fallback = (string) $run->fallback;
        $latency = $this->latency($run);
        $usage = $this->usageReport($run);
        $this->settle($session, $run, 'superseded', $e->billed(), keepUpgrade: true);
        $id = self::id();
        $cents = self::cents(Pricing::bound($fallback, $run->prompt->upperTokens(), $run->prompt->upperCacheableTokens(), $run->max));
        $reservation = $this->budget->reserve($session, $run->origin->kind, $fallback, $cents, $id, $run->mode);
        if ($reservation === null) {
            $this->releaseUpgrade($run);
            if ($this->card->finish($session, $run->id, 'failed')) {
                $stream->error($e->code(), $e->plain(), $e->retryable(), $run->id);
            }

            return null;
        }
        $new = new Run($id, $run->origin, $run->mode, $fallback, null, $run->prompt, $run->max, $reservation, $run->t0, $run->id, $run->upgrade);
        $new->fallbackUsed = true;
        $new->lane = $run->lane !== null ? [...$run->lane, 'options' => (array) config("assist.models.{$fallback}.options", []), 'first_token_ms' => null, 'beta' => null] : null;
        $new->tier = $run->tier;
        if ($this->state->speaking($session)) {
            // While Me speaks the card's text is never swapped: the broken one ends, and the fallback writes its answer
            // unseen; it comes as better_ready for the broken one.
            $this->releaseUpgrade($run);
            $new->upgrade = null;
            $new->better = true;
            if ($this->card->finish($session, $run->id, 'superseded')) {
                $stream->send('suggestion_end', ['suggestion_id' => $run->id, 'status' => 'superseded', 'model' => $run->model, 'latency' => $latency, 'usage' => $usage]);

                return $new;
            }
            $this->budget->release($reservation);

            return null;
        }
        $claim = $this->card->claim($session, $this->record($new), $run->id, 'writing');
        if (! $claim['claimed']) {
            // Somebody ended the broken one meanwhile (and said so): nothing is left to replace.
            $this->budget->release($reservation);
            $this->releaseUpgrade($run);

            return null;
        }
        $stream->send('suggestion_end', ['suggestion_id' => $run->id, 'status' => 'superseded', 'model' => $run->model, 'latency' => $latency, 'usage' => $usage]);
        $this->emitStart($stream, $new);

        return $new;
    }

    /** What an attempt given up for the fallback cost (a request the provider turned away unprocessed costs nothing). */
    private function giveUp(Run $run, ModelFailure $e): void
    {
        if (! $e->billed()) {
            return;
        }
        [$tokens] = $run->tokens();
        $before = $run->abandoned ?? ['tokens' => self::NO_TOKENS, 'micros' => 0];
        // Every attempt it opened, each at its own model's price.
        $run->abandoned = ['tokens' => self::sum($before['tokens'], $tokens), 'micros' => $before['micros'] + $run->cost($tokens)];
    }

    /**
     * Balanced, with the automatic upgrade on: the hard question also goes to the upgrade model once its draft is done;
     * its answer comes as `better_ready` for the draft (the card offers it; it never swaps the text by itself).
     */
    private function upgrade(AssistSession $session, Run $run, EventStream $stream): void
    {
        $upgrade = $run->upgrade;
        if ($upgrade === null || $upgrade['reservation'] === null) {
            return;
        }
        $reservation = $upgrade['reservation'];
        // Not worth asking: Me already started answering, or the draft is no longer what the card shows.
        if ($this->spoke($session, $run) || ! $this->card->done($session, $run->id) || $stream->aborted() || $stream->expired()) {
            $this->budget->release($reservation);

            return;
        }
        $shell = new Run($upgrade['id'], $run->origin, $run->mode, $upgrade['model'], null, $upgrade['prompt'], $upgrade['max'], $reservation, $run->t0, $run->id);
        $shell->hold = true;
        $shell->thinking = $run->thinking;
        try {
            foreach ($this->models->stream(ModelRequest::for($shell->model, $shell->prompt, $shell->max)) as $event) {
                if ($stream->aborted() || $stream->expired()) {
                    $this->settle($session, $shell, 'cancelled');

                    return;
                }
                if ($event->usage !== null) {
                    $shell->usage = $event->usage;
                } elseif ($event->opened !== null) {
                    $shell->opened = $event->opened;
                } elseif ($event->isText()) {
                    $now = microtime(true);
                    $shell->firstTokenAt ??= $now;
                    $shell->lastTokenAt = $now;
                    $shell->text .= (string) $event->text;
                }
            }
        } catch (ModelFailure $e) {
            // A failed upgrade says nothing: the draft stays.
            $this->settle($session, $shell, 'error', $e->billed());

            return;
        }
        if ($shell->plain !== null) {
            $shell->text = $shell->plain->feed($shell->text).$shell->plain->finish();
        }
        $text = trim($shell->text);
        if ($text === '' || SkipGate::isSkip($text) || $this->spoke($session, $run) || ! $this->card->done($session, $run->id)) {
            $this->settle($session, $shell, 'discarded');

            return;
        }
        // Offered beside the draft ("Better answer ready"), never swapped in by itself.
        $shell->firstSentAt = microtime(true);
        $stream->send('better_ready', ['suggestion_id' => $shell->id, 'for_suggestion' => $run->id, 'text' => Text::unmarked($shell->text)]);
        $this->checkLanguageLine($session, $shell);
        $this->settle($session, $shell, 'done');
        $this->remember($session, $shell, $run->id, 'upgrade');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Messages
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * A suggestion with no model call, no cost and no usage (Me's prepared answer, introduction or opening, or a tech
     * check's reply): it takes the card (a suggestion still being written there ends `superseded`), its start, its words
     * and its end at once, and it is kept for the report and the rewrites, except a tech check's reply (the relay keeps
     * none). Its id, or null with suggestions off.
     */
    private function showPrepared(AssistSession $session, string $kind, ?string $turnId, string $text, bool $draft, EventStream $stream, float $t0, string $model = self::PREPARED): ?string
    {
        $mode = $this->modes->evaluate($session, $stream, 'request');
        if ($mode === 'captions_only') {
            return null;
        }
        $id = self::id();
        // While Me speaks, a prepared answer is announced beside the card (a tech check's reply takes it, as on the relay).
        $beside = $model === self::PREPARED && $turnId !== null && $this->state->speaking($session);
        $claim = $this->card->claim($session, ['id' => $id, 'status' => 'done', 'kind' => $kind, 'turn_id' => $turnId, 'model' => $model, 'mode' => $mode,
            'input_tokens' => 0, 'started_at' => $t0], beside: $beside);
        foreach (array_filter([$claim['ended'], ...$claim['also']]) as $ended) {
            $this->endByOther($session, $ended, $stream);
        }
        if ($beside) {
            $stream->send('new_question', ['suggestion_id' => $id, 'turn_id' => $turnId]);
        }
        $shown = round((microtime(true) - $t0) * 1000, 1);
        $stream->send('suggestion_start', ['suggestion_id' => $id, 'turn_id' => $turnId, 'kind' => $kind, 'mode' => $mode, 'model' => $model,
            'speculative' => false, 'draft' => $draft, 'replaces' => null]);
        $stream->send('token', ['suggestion_id' => $id, 'text' => Text::unmarked($text)]);
        $stream->send('suggestion_end', ['suggestion_id' => $id, 'status' => 'done', 'model' => $model,
            'latency' => ['end_of_turn_to_request_ms' => 0.0, 'request_to_first_token_ms' => null, 'end_of_turn_to_first_token_ms' => $shown, 'relay_overhead_ms' => $shown, 'total_ms' => $shown],
            'usage' => $this->report(self::NO_TOKENS, 0, false)]);
        if ($model === SmallTalk::INSTANT) {
            return $id;
        }
        try {
            AssistSuggestion::query()->updateOrCreate(
                ['assist_session_id' => $session->id, 'suggestion_id' => $id],
                ['turn_id' => $turnId, 'kind' => $kind, 'mode' => $mode, 'model' => $model, 'replaces' => null, 'text' => Text::unmarked($text), 'shown_at' => now()],
            );
            MakeAssistReportJob::stale($session);
        } catch (\Throwable $e) {
            Log::warning('Live Assist could not keep a prepared answer for the report', ['session' => $session->id, 'suggestion' => $id, 'error' => $e::class]);
        }

        return $id;
    }

    /** An answer shown whole with its language line in the wrong letters: counted (a metric), never its words. */
    private function checkLanguageLine(AssistSession $session, Run $run): void
    {
        $metric = Text::languageLineProblem($run->text);
        if ($metric !== null) {
            Log::warning('Live Assist language line', ['metric' => $metric, 'session' => $session->id, 'suggestion' => $run->id, 'model' => $run->model]);
        }
    }

    private function emitStart(EventStream $stream, Run $run): void
    {
        $stream->send('suggestion_start', [
            'suggestion_id' => $run->id, 'turn_id' => $run->origin->turnId, 'kind' => $run->origin->kind, 'mode' => $run->mode, 'model' => $run->model,
            'speculative' => false, 'draft' => $run->upgrade !== null, 'replaces' => $run->replaces,
        ]);
    }

    private function sendText(AssistSession $session, Run $run, EventStream $stream, string $text): void
    {
        // The natural style marks its key words ⟦like this⟧ (pack 1.2.0); the apps get the words without the marks.
        $text = Text::unmarked($text);
        if ($text === '') {
            return;
        }
        $stream->send('token', ['suggestion_id' => $run->id, 'text' => $text]);
        $now = microtime(true);
        if ($run->firstSentAt === null && $run->origin->isDeeper() && in_array($run->tier, ['standard', 'best'], true)) {
            // A heavier Go deeper counts once its first words reach the card.
            $this->state->deeperShown($session);
        }
        $run->firstSentAt ??= $now;
        // How much was written, for the estimate in an end another request sends.
        if ($now - $run->progressAt >= 0.3) {
            $run->progressAt = $now;
            $this->card->progress($session, $run->id, strlen($run->text));
        }
    }

    /**
     * A suggestion this request did not write ended on the card: sends its end, with what it cost so far as an
     * estimate (`estimated: true`), which its writer settles for real.
     *
     * @param  array<string, mixed>  $record
     */
    private function endByOther(AssistSession $session, array $record, EventStream $stream): void
    {
        $tokens = ['input' => (int) $record['input_tokens'], 'cached' => 0, 'written' => 0, 'output' => intdiv($this->card->chars($session, (string) $record['id']) + 3, 4)];
        $stream->send('suggestion_end', [
            'suggestion_id' => $record['id'], 'status' => $record['status'], 'model' => $record['model'],
            'latency' => ['end_of_turn_to_request_ms' => 0.0, 'request_to_first_token_ms' => null, 'end_of_turn_to_first_token_ms' => null, 'relay_overhead_ms' => null,
                'total_ms' => round((microtime(true) - (float) $record['started_at']) * 1000, 1)],
            'usage' => $this->report($tokens, Pricing::cost((string) $record['model'], $tokens), true),
        ]);
    }

    /** @return array{input_tokens: int, cached_input_tokens: int, cache_write_tokens: int, output_tokens: int, cost_usd: float, estimated: bool} */
    private function usageReport(Run $run): array
    {
        [$tokens, $estimated] = $run->tokens();
        $micros = $run->cost($tokens);
        if ($run->abandoned !== null) {
            // Attempts given up were charged when they were given up; the report counts them too.
            $tokens = self::sum($tokens, $run->abandoned['tokens']);
            $micros += $run->abandoned['micros'];
            $estimated = true;
        }

        return $this->report($tokens, $micros, $estimated);
    }

    /**
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     * @return array{input_tokens: int, cached_input_tokens: int, cache_write_tokens: int, output_tokens: int, cost_usd: float, estimated: bool}
     */
    private function report(array $tokens, int $micros, bool $estimated): array
    {
        return [
            'input_tokens' => $tokens['input'], 'cached_input_tokens' => $tokens['cached'], 'cache_write_tokens' => $tokens['written'], 'output_tokens' => $tokens['output'],
            'cost_usd' => $micros / 1_000_000, 'estimated' => $estimated,
        ];
    }

    /** @return array{end_of_turn_to_request_ms: float, request_to_first_token_ms: float|null, end_of_turn_to_first_token_ms: float|null, relay_overhead_ms: float|null, total_ms: float} */
    private function latency(Run $run): array
    {
        $now = microtime(true);
        $ms = fn (float $seconds): float => round(max(0.0, $seconds) * 1000, 1);
        // The model's share of the wait for the first word on the card: to its first word, or, for an answer held
        // until complete, to its last.
        $model = ($run->hold ? $run->lastTokenAt : $run->firstTokenAt);
        $shown = $run->firstSentAt;

        return [
            'end_of_turn_to_request_ms' => $ms($run->requestedAt - $run->t0),
            'request_to_first_token_ms' => $run->firstTokenAt !== null ? $ms($run->firstTokenAt - $run->requestedAt) : null,
            'end_of_turn_to_first_token_ms' => $shown !== null ? $ms($shown - $run->t0) : null,
            'relay_overhead_ms' => $shown !== null && $model !== null ? $ms(max(0.0, ($shown - $run->t0) - ($model - $run->requestedAt))) : null,
            'total_ms' => $ms($now - $run->t0),
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Accounting and the report
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Settles the run's reservation to what it cost (the answer's counts and any attempt given up; [$billed] false when
     * the last attempt was turned away unprocessed, so only the abandoned attempts count), or gives it back when
     * nothing was billed. A suggestion that does not stay on the card gives back its upgrade's reservation too.
     */
    private function settle(AssistSession $session, Run $run, string $outcome, bool $billed = true, bool $keepUpgrade = false, ?string $error = null): void
    {
        $reservation = $run->reservation;
        $run->reservation = null;
        if ($outcome !== 'done' && ! $keepUpgrade) {
            $this->releaseUpgrade($run);
        }
        if ($reservation === null) {
            return;
        }
        $parts = [];
        if ($billed) {
            [$tokens, $estimated] = $run->tokens();
            $parts[] = [$tokens, $run->cost($tokens), $estimated];
        }
        if ($run->abandoned !== null) {
            $parts[] = [$run->abandoned['tokens'], $run->abandoned['micros'], true];
        }
        if ($parts === []) {
            $this->budget->release($reservation);

            return;
        }
        $total = self::NO_TOKENS;
        $micros = 0;
        $estimated = false;
        foreach ($parts as [$tokens, $cost, $guess]) {
            $total = self::sum($total, $tokens);
            $micros += $cost;
            $estimated = $estimated || $guess;
        }
        try {
            $this->budget->settleCall($reservation, $run->model, $total, $micros / 1_000_000, $estimated, $outcome, $run->fallbackUsed, $this->latency($run), $this->marks($run, $error));
        } catch (\Throwable $e) {
            // Left pending at its worst case: the sweep settles it. Numbers and ids only in the log.
            Log::warning('Live Assist could not settle a suggestion', ['session' => $session->id, 'suggestion' => $run->id, 'error' => $e::class]);
        }
    }

    /**
     * What a usage record says beside its counts (docs/v2 "Speed and cost per route"): Go deeper's route and units (a
     * Standard answer 1, a Best one 2.5, one on the fast model 0, once its first words reached the card; 0 otherwise,
     * which gives back the units its reservation held), a refusal on the way, and the error code the app got.
     *
     * @return array{route?: string, deeper_units?: float, refusal?: string, error?: string}
     */
    private function marks(Run $run, ?string $error): array
    {
        $marks = [];
        if ($run->origin->isDeeper()) {
            $marks['route'] = 'go_deeper';
            $marks['deeper_units'] = $run->firstSentAt !== null && ! $run->better ? self::deeperUnits((string) ($run->tier ?? 'light')) : 0.0;
        }
        if ($run->refusal !== null) {
            $marks['refusal'] = $run->refusal;
        }
        if ($error !== null) {
            $marks['error'] = $error;
        }

        return $marks;
    }

    private function releaseUpgrade(Run $run): void
    {
        if ($run->upgrade !== null && $run->upgrade['reservation'] !== null) {
            $this->budget->release($run->upgrade['reservation']);
            $run->upgrade['reservation'] = null;
        }
    }

    /** The words of a suggestion that was shown, for the call's report (`AssistSuggestion`). */
    private function remember(AssistSession $session, Run $run, ?string $replaces, string $kind): void
    {
        try {
            AssistSuggestion::query()->updateOrCreate(
                ['assist_session_id' => $session->id, 'suggestion_id' => $run->id],
                ['turn_id' => $run->origin->turnId, 'kind' => $kind, 'mode' => $run->mode, 'model' => $run->model, 'replaces' => $replaces, 'text' => Text::unmarked($run->text), 'shown_at' => now()],
            );
            MakeAssistReportJob::stale($session);
        } catch (\Throwable $e) {
            Log::warning('Live Assist could not keep a suggestion for the report', ['session' => $session->id, 'suggestion' => $run->id, 'error' => $e::class]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> the card's record of a suggestion being written */
    private function record(Run $run, string $status = 'writing'): array
    {
        return [
            'id' => $run->id, 'status' => $status, 'kind' => $run->origin->kind, 'turn_id' => $run->origin->turnId, 'model' => $run->model, 'mode' => $run->mode,
            'input_tokens' => $run->prompt->tokens(), 'started_at' => $run->t0,
        ];
    }

    /**
     * Whether Me has started speaking since the question came: the moment for an upgrade has passed.
     *
     * @phpstan-impure
     */
    private function spoke(AssistSession $session, Run $run): bool
    {
        $me = $this->context->lastMe($session);

        return $me !== null && $me > (int) floor($run->t0 * 1000);
    }

    /** A hard question: many words, or one of the phrases that ask for more than a line. */
    private function hard(string $question): bool
    {
        return count(Text::words(Text::normalize($question))) >= (int) config('assist.upgrade.min_words', 14)
            || Text::hasPhrase($question, array_values(array_map('strval', (array) config('assist.upgrade.phrases', []))));
    }

    private function enabled(string $model): bool
    {
        $spec = config("assist.models.{$model}");

        return is_array($spec) && ($spec['enabled'] ?? true) !== false;
    }

    /** Why suggestions are off, in the words the app may show. */
    private function offWords(AssistSession $session): string
    {
        $left = $this->plans->left($session->workspace_id, $session->user_id, $session->practice, withPending: false);

        return match (true) {
            $left['seconds_left'] <= 0 => 'Suggestions are off: this plan\'s assist time is used up. Captions continue.',
            $this->plans->modes($session->workspace_id, $session->practice) === [] => 'Suggestions are off: this plan has no live suggestions (Practice has them). Captions continue.',
            default => 'Suggestions are off: this session\'s budget is used up. Captions continue.',
        };
    }

    /**
     * @param  array{input: int, cached: int, written: int, output: int}  $a
     * @param  array{input: int, cached: int, written: int, output: int}  $b
     * @return array{input: int, cached: int, written: int, output: int}
     */
    private static function sum(array $a, array $b): array
    {
        return ['input' => $a['input'] + $b['input'], 'cached' => $a['cached'] + $b['cached'], 'written' => $a['written'] + $b['written'], 'output' => $a['output'] + $b['output']];
    }

    /** Micro-dollars as whole US cents, rounded up (a reservation is in cents). */
    private static function cents(int $micros): int
    {
        return (int) ceil($micros / 10_000);
    }

    private static function id(): string
    {
        return Str::lower((string) Str::ulid());
    }
}
