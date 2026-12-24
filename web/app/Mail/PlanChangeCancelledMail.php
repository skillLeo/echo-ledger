<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Since 2.0.0-ap: a plan change approved to start later was cancelled, by the workspace's owner or an admin, or by
 * our team (with their reason). The workspace stays on its plan.
 */
final class PlanChangeCancelledMail extends AccountMail
{
    public function __construct(
        public readonly string $plan,
        public readonly string $current,
        public readonly ?string $reply,
        public readonly bool $byTeam,
        public readonly string $url,
    ) {}

    protected function subjectLine(): string
    {
        return __('Your move to :plan is cancelled', ['plan' => $this->plan]);
    }

    protected function template(): string
    {
        return 'mail.plan-change-cancelled';
    }

    protected function data(): array
    {
        return ['plan' => $this->plan, 'current' => $this->current, 'reply' => $this->reply, 'byTeam' => $this->byTeam, 'url' => $this->url];
    }
}
