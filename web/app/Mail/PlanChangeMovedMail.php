<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Since 2.0.0-ap: our team gave the workspace a new end date on its plan while a change waited to start, so the
 * change now starts on that date (its own end moved with it).
 */
final class PlanChangeMovedMail extends AccountMail
{
    public function __construct(
        public readonly string $plan,
        public readonly string $current,
        public readonly string $startsOn,
        public readonly ?string $until,
        public readonly string $url,
    ) {}

    protected function subjectLine(): string
    {
        return __('Your move to :plan now starts on :from', ['plan' => $this->plan, 'from' => $this->startsOn]);
    }

    protected function template(): string
    {
        return 'mail.plan-change-moved';
    }

    protected function data(): array
    {
        return ['plan' => $this->plan, 'current' => $this->current, 'from' => $this->startsOn, 'until' => $this->until, 'url' => $this->url];
    }
}
