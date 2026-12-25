<?php

declare(strict_types=1);

namespace App\Services\Usage;

/**
 * Since launch (2.3): the server's AI features pause when the month's spend reaches their share of the monthly US$
 * limit (BudgetGuard::aiStopped), and what each says then. Each new paid action asks when it starts: a view, a screen
 * description, project AI (notes, briefs, fixes, PDFs, Ask), an automatic title, Get ready, a Live Assist session, a
 * suggestion, a background call, an Ask about a call, a call's report, and since 2.0.0-cb a Live Translate key. An
 * answer already on its way is never cut, and recording and transcription keep going until the limit itself.
 */
final class AiPause
{
    /** `reason` of a `402 budget_exhausted` (a Live Translate key's `403 budget_exceeded`) that is this pause, not the person's own allowance. */
    public const REASON = 'ai_paused';

    public const VIEWS = 'Views are paused for now: this month\'s AI limit is reached. Try again later.';

    public const AI = 'AI is paused for now: this month\'s AI limit is reached. Try again later.';

    public const LIVE_ASSIST = 'Live Assist is paused for now: this month\'s AI limit is reached. Try again later.';

    public const PRACTICE = 'Practice is paused for now: this month\'s AI limit is reached. Try again later.';

    public const GET_READY = 'Get ready is paused for now: this month\'s AI limit is reached. Try again later.';

    /** Since 2.0.0-cb: no new Live Translate key (`403 budget_exceeded`, as its own budget answers, with this `reason`). */
    public const LIVE_TRANSLATE = 'Live Translate is paused for now: this month\'s AI limit is reached. Try again later.';

    /** During a call: no new suggestions, the call's captions go on. */
    public const SUGGESTIONS = 'Suggestions are paused for now: this month\'s AI limit is reached. Captions continue.';

    public static function on(): bool
    {
        return app(BudgetGuard::class)->aiStopped();
    }
}
