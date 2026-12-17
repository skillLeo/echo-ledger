<?php

declare(strict_types=1);

namespace App\Mail;

/** The free trial is over (PR-H06): the account is on its own plan again, its recordings kept. In the person's language. */
final class TrialEndedMail extends AccountMail
{
    public function __construct(public readonly string $trialPlan, public readonly string $plan, public readonly string $url, public readonly ?int $days = null) {}

    protected function subjectLine(): string
    {
        return __('Your :plan trial has ended', ['plan' => $this->trialPlan]);
    }

    protected function template(): string
    {
        return 'mail.trial-ended';
    }

    protected function data(): array
    {
        return ['trialPlan' => $this->trialPlan, 'plan' => $this->plan, 'url' => $this->url, 'days' => $this->days];
    }
}
