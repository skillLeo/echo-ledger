<?php

declare(strict_types=1);

namespace App\Mail;

/** The super admin approved or declined a person's upgrade request (since v1.6). */
final class UpgradeDecidedMail extends AccountMail
{
    public function __construct(
        public readonly bool $approved,
        public readonly string $plan,
        public readonly ?string $until,
        public readonly ?string $reply,
        public readonly string $url,
        // Since 2.0.0-ap: a lower plan approved to start when the paid one ends, from this day.
        public readonly ?string $startsOn = null,
    ) {}

    protected function subjectLine(): string
    {
        return match (true) {
            $this->approved && $this->startsOn !== null => __('You move to :plan on :from', ['plan' => $this->plan, 'from' => $this->startsOn]),
            $this->approved => __('You are on :plan now', ['plan' => $this->plan]),
            default => __('About your request for :plan', ['plan' => $this->plan]),
        };
    }

    protected function template(): string
    {
        return 'mail.upgrade-decided';
    }

    protected function data(): array
    {
        return ['approved' => $this->approved, 'plan' => $this->plan, 'until' => $this->until, 'reply' => $this->reply, 'url' => $this->url, 'startsOn' => $this->startsOn];
    }
}
