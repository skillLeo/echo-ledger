<?php

declare(strict_types=1);

/*
 * Live Assist (v1.9 L1, docs/API_ASSIST.md). The plans (D5, 2026-11-16) and the relay's catalog: the models it may use,
 * their prices (US$ per million tokens) and which model each mode runs. GET /api/internal/assist/providers sends the
 * catalog to the relay and it replaces the relay's own list, so every field the relay reads is here as relay.toml has it
 * (services/assist-relay/config/relay.toml): the options (effort, thinking) passed on unchanged, and
 * `hold_until_complete` on the models whose refusal can come after words have streamed.
 */
return [
    // Plan key => what Live Assist gives it. `claim`: the plan the relay token names (free, pro, ultra). `live_modes`:
    // the modes of a live session, the most capable last. `seconds` and `cents`: the month's live assist time and model
    // budget (US cents). `practice`: Practice's own allowance (since 1.9.0-h), counted apart from the live one: Practice
    // sessions, their questions, facts, summary and report are billed to it. `screen_looks`: screen help's pictures a
    // month per person (plan CA-A10: Free 5, Pro 60, Business 200), the relay token's `screen_looks_left`.
    // Since V23-15 (docs/API_ASSIST.md "Plans"), also per person a month, as plan CA-A10 sets them: `deeper_units`, Go
    // deeper's units (Free 0, Pro 30, Business 100; the card's, the `deeper` rewrite and screen help's share them; a
    // Standard answer is 1, a Best one 2.5), the relay token's `deeper_left`; `prep_builds`, Get ready's builds (Free 3,
    // Pro 30, Business 100; a Best build counts 2.5); `grace_seconds`, the grace after the month's live minutes run out
    // during a call (the token's `grace_left_secs`); and `features`, of `screen_help` and `project_folder` (the token's
    // `features`), for a plan with no row. The Go deeper tiers follow `live_modes`: Light always, Standard with balanced,
    // Best with deep. Admin › Plans' own counts and features win over these (AssistPlans::config). The owner's rule
    // (CA-A10): at 90% of the month's budget the deep jobs switch to Light, whatever is left of the counts, live Go
    // deeper included. Get ready switches at assist_prep.light_from; live calls at `light_from` below, which the relay
    // reads from its token (`budget.light_at_cents`, AssistPlans::lightAtCents) and the HTTP answers read directly.
    'plans' => [
        // Since the owner's decision of 2026-12-16: 15 live minutes a month in Fast (one call or several), $0.25 of model
        // budget, as Admin › Plans has it on the server.
        'free' => ['claim' => 'free', 'live_modes' => ['fast'], 'seconds' => 15 * 60, 'cents' => 25, 'practice' => ['seconds' => 30 * 60, 'cents' => 100], 'screen_looks' => 5,
            'deeper_units' => 0, 'prep_builds' => 3, 'grace_seconds' => 600, 'features' => ['screen_help']],
        // The owner's decision of 2026-12-16 (before it, Pro had $15 live and $5 Practice, Business 10 hours and $60):
        // Pro 5 hours of live Live Assist with $3 of model budget and $1 for Practice; Business 3 hours and $3 per person
        // and $1 for Practice. Each plan's own values in Admin › Plans win over these (AssistPlans::config).
        'pro' => ['claim' => 'pro', 'live_modes' => ['fast', 'balanced'], 'seconds' => 5 * 3600, 'cents' => 300, 'practice' => ['seconds' => 5 * 3600, 'cents' => 100], 'screen_looks' => 60,
            'deeper_units' => 30, 'prep_builds' => 30, 'grace_seconds' => 600, 'features' => ['screen_help']],
        'business' => ['claim' => 'ultra', 'live_modes' => ['fast', 'balanced', 'deep', 'max'], 'seconds' => 3 * 3600, 'cents' => 300, 'practice' => ['seconds' => 10 * 3600, 'cents' => 100], 'screen_looks' => 200,
            'deeper_units' => 100, 'prep_builds' => 100, 'grace_seconds' => 600, 'features' => ['screen_help', 'project_folder']],
        'personal' => ['claim' => 'ultra', 'live_modes' => ['fast', 'balanced', 'deep', 'max'], 'seconds' => 40 * 3600, 'cents' => 6000, 'practice' => ['seconds' => 10 * 3600, 'cents' => 1000], 'screen_looks' => 200,
            'deeper_units' => 100, 'prep_builds' => 100, 'grace_seconds' => 600, 'features' => ['screen_help', 'project_folder']],
    ],

    // The share of the month's live budget after which the deep jobs run on Light (CA-A10): the relay token's
    // `budget.light_at_cents` (AssistPlans::lightAtCents), and HTTP mode's switch. One value for both.
    'light_from' => 0.9,

    // The model budget, in US cents, a super admin's relay token carries: they have no Live Assist or Practice limit
    // (AssistPlans::hasNoLimit), and a finite sum keeps the token's budget a plain number. Their usage is still recorded.
    'super_admin_cents' => (int) env('ASSIST_SUPER_ADMIN_CENTS', 100_000_000),
    // Screen help's looks a super admin's relay token carries (`screen_looks_left`): the relay takes no picture without
    // the claim, so "no limit" is a large number there; the apps and the console still say no limit.
    'super_admin_screen_looks' => (int) env('ASSIST_SUPER_ADMIN_SCREEN_LOOKS', 100_000),

    // Since V23-15: the 7-day Pro trial's own counts (Workspace trial_ends_at), in place of the plan's while it runs;
    // Admin › Plans › Trial changes them (settings `assist.trial.*`).
    'trial' => ['prep_builds' => 5, 'deeper_units' => 5, 'screen_looks' => 10],

    // A Go deeper answer or a Get ready build on each tier, in units (services/assist-relay/PROTOCOL.md "Plan claims").
    'tier_units' => ['light' => 1.0, 'standard' => 1.0, 'best' => 2.5],

    // Since V23-15: which budget each usage kind draws from (docs/API_ASSIST.md "Budgets per usage kind"). `live`: the
    // plan's live cents (a Practice session's own usage draws from `practice` whatever its kind); `practice`: Practice's
    // cents; `prep`: Get ready's money (prep_usd); `report`: the post-call report's and Ask's, booked to the session.
    // Every kind in `usage_kinds` is in exactly one (AssistBudgetKindsTest).
    'budgets' => [
        'live' => ['suggestion', 'answer', 'help_now', 'regenerate', 'shorter', 'formal', 'detailed', 'humanize', 'deeper', 'simpler', 'translate', 'upgrade', 'facts', 'summary', 'screen_help'],
        'practice' => ['practice_question', 'practice_feedback', 'practice_english'],
        'prep' => ['prep_read', 'prep_build', 'prep_update'],
        'report' => ['report', 'ask'],
    ],

    // The worst a month can cost per person (docs/API_ASSIST.md "Worst case per person"), in US$ a unit: a live minute
    // after V23-25, a screen look, a Go deeper unit (Sonnet's answer; Opus's is 2.5 units at less a unit), and a Get
    // ready build on each tier. AssistBudgetKindsTest checks that every plan's counts fit its budgets.
    'worst_usd' => [
        'live_minute' => 0.0023, 'grace_minutes' => 10, 'look' => 0.0008, 'deeper_unit' => 0.035,
        'prep_build' => ['light' => 0.017, 'standard' => 0.045, 'best' => 0.045],
    ],

    // A Practice session runs this mode on every plan, Free included, within the plan's assist time.
    'practice_modes' => ['fast'],

    // Every mode, the most capable first (the relay's budget ladder).
    'modes_order' => ['max', 'deep', 'balanced', 'fast'],

    'modes' => [
        'fast' => ['primary' => 'claude-haiku-5-5', 'fallback' => 'openai/gpt-oss-120b', 'transcript' => 'recent', 'max_output_tokens' => 300],
        'balanced' => ['primary' => 'claude-haiku-5-5', 'fallback' => 'openai/gpt-oss-120b', 'upgrade' => 'claude-sonnet-5-5', 'transcript' => 'full', 'max_output_tokens' => 400],
        'deep' => ['primary' => 'claude-sonnet-5-5', 'fallback' => 'claude-haiku-5-5', 'transcript' => 'full', 'max_output_tokens' => 500],
        'max' => ['primary' => 'claude-opus-5-5', 'fallback' => 'claude-sonnet-5-5', 'transcript' => 'full', 'max_output_tokens' => 600],
    ],

    // Routes, not modes (V23-06/V23-07; relay.toml [routes]): which model each kind of request runs on, per Go deeper
    // tier (`light`, `standard`, `best`), with its effort and thinking pinned. The plan's tiers come from its modes
    // (AssistRoutes::tiers): `balanced` gives Standard, `deep` Best. The relay gets `answer` and `deeper` from the
    // providers endpoint (AssistRoutes::forRelay), which replaces its own: the kill switch without an app update.
    //
    // - answer: every answer, help now and the rewrites, on one fast model whatever the tier (the open point "live
    //   answers always Light" is a change here). Its effort and thinking are the model's own pinned `options` (Haiku:
    //   effort low, thinking disabled), never per-route ones: they would also go to the Groq fallback. Streamed; a
    //   refusal after words ends that answer and the fallback replaces it.
    // - rewrite: the card's rewrites, on the answer route.
    // - deeper: Go deeper, streamed (`hold_until_complete` false), with the provider's server-side fallback for refusals
    //   (`fallbacks` "default" and the `beta` header), adaptive thinking at effort medium and its prefix cached an hour.
    //   `thinking_tokens` is room for the thinking on top of the visible cap. Light runs the answer model and its
    //   fallback with the Go deeper task.
    // - screen and screen_deeper: screen help's plain looks (Sonnet on Standard and Best, Haiku on Light; the lead's
    //   decision of 19 Dec, plan CA-C2) and its Go deeper (Opus only on Best), each with Haiku as its fallback and
    //   streamed sentence by sentence even from a held model (relay.toml [screen_help] `stream_held_models`, which
    //   replaces a refusal at the end with a calm line). The relay reads relay.toml's lists, which match these; the
    //   catalog never changes them, and the token's models allow them.
    'routes' => [
        'answer' => [
            'models' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-haiku-5-5', 'best' => 'claude-haiku-5-5'],
            'fallback' => 'openai/gpt-oss-120b',
            'options' => [],
            'max_output_tokens' => 300,
        ],
        'rewrite' => [
            'models' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-haiku-5-5', 'best' => 'claude-haiku-5-5'],
            'fallback' => 'openai/gpt-oss-120b',
            'options' => [],
            'max_output_tokens' => 300,
        ],
        'deeper' => [
            'models' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-sonnet-5-5', 'best' => 'claude-opus-5-5'],
            'hold_until_complete' => false,
            'options' => ['effort' => 'medium', 'thinking' => 'adaptive', 'fallbacks' => 'default', 'cache_ttl' => '1h'],
            'beta' => 'server-side-fallback-2026-07-01',
            'max_output_tokens' => 1500,
            'thinking_tokens' => 2048,
            'first_token_timeout_ms' => 6000,
        ],
        'screen' => [
            'models' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-sonnet-5-5', 'best' => 'claude-sonnet-5-5'],
            'fallback' => 'claude-haiku-5-5',
        ],
        'screen_deeper' => [
            'models' => ['light' => 'claude-haiku-5-5', 'standard' => 'claude-sonnet-5-5', 'best' => 'claude-opus-5-5'],
            'fallback' => 'claude-haiku-5-5',
            'hold_until_complete' => false,
        ],
    ],

    // The routes' timing (relay.toml [routes]): ask the answer's fallback too when the model has sent nothing after
    // `hedge_after_ms` (0: never; since launch only the default: App\Services\Assist\HedgeTiming works it out from the
    // answers' first words, or takes the admin's value); Go deeper at most every `deeper_gap_ms`; refresh the answer model's cached prefix after
    // `idle_refresh_secs` of quiet, and Go deeper's (cached an hour) after `deeper_refresh_secs`.
    'route_timing' => ['hedge_after_ms' => 1200, 'deeper_gap_ms' => 5000, 'idle_refresh_secs' => 270, 'deeper_refresh_secs' => 3000],

    // Go deeper on a heavier model per session, the card's and screen help's together (relay.toml [screen_help]
    // `deeper_per_session`, by the plan's Live Assist tier); past it, `upgrade_hint` `deeper_used_up`. HTTP mode keeps
    // the same count.
    'deeper' => ['per_session' => ['free' => 0, 'pro' => 10, 'ultra' => 20]],

    // US$ per million tokens. `cache_write` is a cache kept for five minutes, `cache_write_1h` one kept for an hour
    // (Go deeper's), `fast` the prices of fast mode. The relay gets neither of the last two (InternalAssistController).
    'models' => [
        'claude-haiku-5-5' => [
            'provider' => 'anthropic', 'first_token_timeout_ms' => 2500,
            'price' => ['input' => 0.10, 'cache_write' => 0.125, 'cache_write_1h' => 0.20, 'cache_read' => 0.01, 'output' => 0.50],
            'long_context' => ['above_tokens' => 100000, 'input' => 0.50, 'cache_write' => 0.625, 'cache_write_1h' => 1.00, 'cache_read' => 0.05, 'output' => 2.50],
            'options' => ['effort' => 'low', 'thinking' => 'disabled'],
            'thinking' => ['medium' => ['effort' => 'medium'], 'more' => ['effort' => 'high']],
        ],
        // Held until complete: a safety refusal can come after words have streamed, and a refusal is never shown.
        'claude-sonnet-5-5' => [
            'provider' => 'anthropic', 'hold_until_complete' => true, 'first_token_timeout_ms' => 4000,
            'price' => ['input' => 2.00, 'cache_write' => 2.50, 'cache_write_1h' => 4.00, 'cache_read' => 0.10, 'output' => 10.00],
            'options' => ['effort' => 'low', 'thinking' => 'between_tools'],
            'thinking' => ['medium' => ['effort' => 'medium'], 'more' => ['effort' => 'high']],
        ],
        // On no route yet: here for its price. It can't turn thinking off, so its effort alone controls it.
        'claude-sonnet-5-6' => [
            'provider' => 'anthropic', 'enabled' => false, 'hold_until_complete' => true, 'first_token_timeout_ms' => 4000,
            'price' => ['input' => 2.00, 'cache_write' => 2.50, 'cache_write_1h' => 4.00, 'cache_read' => 0.10, 'output' => 10.00],
            'options' => ['effort' => 'low'],
            'thinking' => ['medium' => ['effort' => 'medium'], 'more' => ['effort' => 'high']],
        ],
        'claude-opus-5-5' => [
            'provider' => 'anthropic', 'hold_until_complete' => true, 'first_token_timeout_ms' => 6000,
            'price' => ['input' => 4.00, 'cache_write' => 5.00, 'cache_write_1h' => 8.00, 'cache_read' => 0.20, 'output' => 20.00],
            // Fast mode, which no request asks for today: twice the price, the cache at its usual shares of the input.
            'fast' => ['input' => 8.00, 'cache_write' => 10.00, 'cache_write_1h' => 16.00, 'cache_read' => 0.40, 'output' => 40.00],
            'options' => ['effort' => 'low'],
            'thinking' => ['medium' => ['effort' => 'medium'], 'more' => ['effort' => 'high']],
        ],
        // Only for their prices: the models Anthropic may hand a declined question to on a route with `fallbacks` (Go
        // deeper), Sonnet 5.5's to Sonnet 5, Opus 5.5's to Opus 5 or 4.8. Read 25 December 2026, both under
        // platform.claude.com/docs/en: build-with-claude/refusals-and-fallback/reference/fallback-models, about-claude/pricing.
        'claude-sonnet-5' => [
            'provider' => 'anthropic', 'enabled' => false, 'first_token_timeout_ms' => 4000,
            'price' => ['input' => 2.00, 'cache_write' => 2.50, 'cache_write_1h' => 4.00, 'cache_read' => 0.20, 'output' => 10.00],
        ],
        'claude-opus-5' => [
            'provider' => 'anthropic', 'enabled' => false, 'first_token_timeout_ms' => 6000,
            'price' => ['input' => 5.00, 'cache_write' => 6.25, 'cache_write_1h' => 10.00, 'cache_read' => 0.50, 'output' => 25.00],
        ],
        'claude-opus-4-8' => [
            'provider' => 'anthropic', 'enabled' => false, 'first_token_timeout_ms' => 6000,
            'price' => ['input' => 5.00, 'cache_write' => 6.25, 'cache_write_1h' => 10.00, 'cache_read' => 0.50, 'output' => 25.00],
        ],
        'openai/gpt-oss-120b' => [
            'provider' => 'groq', 'first_token_timeout_ms' => 2000,
            'price' => ['input' => 0.33, 'cache_write' => 0.33, 'cache_read' => 0.17, 'output' => 0.71],
            'options' => ['reasoning_effort' => 'low'],
            'thinking' => ['medium' => ['reasoning_effort' => 'medium'], 'more' => ['reasoning_effort' => 'high']],
        ],
        'gpt-6-luna' => [
            'provider' => 'openai', 'enabled' => false, 'first_token_timeout_ms' => 2500,
            'price' => ['input' => 0.10, 'cache_write' => 0.125, 'cache_read' => 0.01, 'output' => 0.50],
        ],
        'gemini-3.8-flash' => [
            'provider' => 'gemini', 'enabled' => false, 'first_token_timeout_ms' => 2500,
            'price' => ['input' => 1.50, 'cache_write' => 1.50, 'cache_read' => 0.15, 'output' => 7.50],
            'options' => ['thinking_budget' => 0],
            'thinking' => ['medium' => ['thinking_budget' => 512], 'more' => ['thinking_budget' => 2048]],
        ],
    ],

    // US$ for 1,000 web searches a Claude model makes itself, on top of the call's tokens; one that fails is free
    // (Anthropic's pricing page, read 25 December 2026). No live answer searches the web today.
    'web_search' => 10.00,

    // The card's thinking levels (Less, Medium, More), which older apps still send. Live answers never think (contract
    // 1.9.0-t; relay.toml [thinking]): every level runs each model's plain `options` with its own first-token timeout,
    // and the card hears one expected wait for every level. Each model's `thinking` above is for admin tests only.
    'thinking' => [
        'first_words_ms' => ['less' => 800], 'min_samples' => 5, 'window' => 50,
    ],

    // The most tokens each kind of live answer may write (relay.toml [answers]): an answer, help now and the one-line
    // rewrites, Shorter, More detail, Go deeper and Explain in Urdu; more for the language-help line, a Roman Urdu answer
    // and an answer in Urdu or Arabic script (about a token a letter).
    'answers' => ['natural' => 120, 'shorter' => 120, 'detailed' => 350, 'deeper' => 900, 'translate' => 200, 'language_line' => 80, 'roman_urdu' => 60, 'urdu_script' => 150],

    // HTTP mode (since 1.9.0-q, docs/API_ASSIST.md): the relay's role inside Laravel, one POST per app message.
    // `reserve_suggestions`: a mode needs room for this many suggestions (one in Fast); `upgrade_share`: the share of
    // Balanced suggestions that also go to the upgrade model (the estimate only); `hold_max_ms` / `hold_poll_ms`: how long a
    // question the budget gate can't take yet waits for room, and how often it looks again; `stall_timeout_ms`: a model that
    // has begun to answer and then sends nothing for this long has failed (until its first word, its own
    // `first_token_timeout_ms` counts).
    'http' => [
        'reserve_suggestions' => 3,
        'upgrade_share' => 0.3,
        'hold_max_ms' => 5000,
        'hold_poll_ms' => 150,
        'stall_timeout_ms' => 10000,
        // How often a request writing a suggestion looks at the card to see whether another request has ended it.
        'card_check_ms' => 100,
    ],

    // The relay's own calls beside the suggestions (services/assist-relay/config/relay.toml [background], [practice]): the
    // facts ledger after this many final lines, the running summary at most this often, and what a call may write; and
    // Practice: the questions it asks (one per `practice_next`) and the length of each.
    'background' => ['facts_every_finals' => 3, 'summary_every_secs' => 300, 'max_output_tokens' => 400],
    'practice' => ['questions' => 8, 'max_output_tokens' => 120, 'feedback_max_output_tokens' => 400],
    // Prepared answers (pack 2.1; relay.toml [prepared]): the least match score that shows Me's prepared answer at once,
    // and how long it may be on the card before the fitted answer comes as better_ready instead of replacing it.
    'prepared' => ['match_score' => 0.6, 'swap_ms' => 1500],

    // What a request is made of (services/assist-relay/config/relay.toml [context]): the older transcript is cut into
    // blocks of about this many tokens (a closed block never changes, so it stays cached), the newest turns go word for
    // word, and past `max_transcript_tokens` the oldest blocks are dropped (the running summary covers them).
    'context' => ['block_tokens' => 1500, 'recent_turns' => 8, 'max_transcript_tokens' => 40000],

    // A question is hard when it has at least this many words or contains one of these phrases: in Balanced it also goes
    // to the upgrade model, when the automatic upgrade is on (relay.toml [upgrade] `automatic`; off: Go deeper is asked
    // for instead). Its answer comes as `better_ready` for the draft, never in its place.
    'upgrade' => [
        'automatic' => false,
        'min_words' => 14,
        'phrases' => [
            'why', 'how would', 'how do you', 'explain', 'describe', 'walk me through', 'tell me about a time',
            'what would you do', 'difference between', 'compare', 'kyun', 'kyon', 'kaise', 'samjhao',
            'کیوں', 'کیسے', 'سمجھائیں', 'لماذا', 'كيف', 'اشرح',
        ],
    ],

    // The usage kinds the relay reports (1.9.0-h): a suggestion's (`suggestion`, or the relay's own kind of it) and its
    // background calls. `report` is the server's own: the post-call report (L7). `screen_help`: a screen answer (plan
    // CA-C2), its `trigger` `screen_look` when a picture went to the model (one look of the month) or `screen_text`.
    'usage_kinds' => ['suggestion', 'answer', 'help_now', 'regenerate', 'shorter', 'formal', 'detailed', 'humanize', 'deeper', 'simpler', 'translate', 'upgrade', 'practice_question', 'practice_feedback', 'practice_english', 'facts', 'summary', 'report', 'ask', 'screen_help', 'prep_read', 'prep_build', 'prep_update'],

    // The post-call report (L7): the model that writes its words (from the catalog above, for its price), how much of the
    // transcript it reads, and the coaching numbers' settings.
    'report' => [
        'model' => 'claude-sonnet-5-5',
        'max_output_tokens' => 6000,
        // A report made again (a late post from the relay) asks the model at most this many times in all.
        'max_runs' => 3,
        // The whole call is read, up to this many letters and as long as all that is read stays under this many tokens: 26
        // cents at $2 a million, so a report costs about 30 cents at most with its usual answer. That is a call of about two
        // hours in Urdu, two and a half in Arabic and more than three in English. A longer one loses its middle, and the
        // report says which minutes.
        'transcript_chars' => 600000,
        'most_input_tokens' => 130000,
        // The answer about a call of more than an hour may be longer than max_output_tokens: as far as a whole report stays
        // within so many cents, up to so many tokens (AssistReport::room).
        'most_cents' => 30,
        'most_output_tokens' => 12000,
        // What is read in any case of a longer call, also when the month's allowance has no room left for all of it.
        'short_transcript_chars' => 60000,
        'long_pause_ms' => 3000,
        // Counted as whole words or phrases, ignoring case.
        'filler_words' => ['um', 'uh', 'erm', 'er', 'hmm', 'you know', 'i mean', 'basically', 'actually', 'sort of', 'kind of', 'matlab', 'yaani'],
    ],

    // Ask over a session (L7): a question about one call, answered from its transcript, report and facts, with the
    // moments it rests on. Billed as usage kind "ask" to the session's allowance (Practice's for Practice).
    'ask' => [
        'model' => 'claude-haiku-5-5',
        // 800 for the answer and 4,000 for its thinking, which counts as output (as ClaudeClientAi::THINKING_ROOM).
        'max_output_tokens' => 4800,
        // The whole call up to this many letters; and what is read when the month's allowance has no room left for it.
        'transcript_chars' => 600000,
        'short_transcript_chars' => 40000,
        'question_chars' => 500,
    ],

    // Provider keys the relay knows (services/assist-relay/src/domain.rs ProviderKind); any other key stays here.
    'relay_providers' => ['anthropic', 'openai', 'gemini', 'groq'],

    // The relay token's lifetime (the contract's ceiling), and how long a rotated-out secret still works.
    'token_ttl_seconds' => 900,
    'secret_overlap_seconds' => 900,
    // The report waits this long after the end for the relay's last posts (a later one has it made again).
    'report_delay_seconds' => 30,
    // A live session nobody refreshed a token for in this long is over (the app is gone).
    'abandoned_after_seconds' => 1200,
    // Show on my phone (V23-33): phone tokens a person may ask for in a minute, on all their devices together.
    'companion_per_minute' => 30,
];
