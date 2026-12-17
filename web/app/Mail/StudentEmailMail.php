<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/** The student offer's link (PR-H06), sent to the university address to confirm it. In the person's language. */
final class StudentEmailMail extends AccountMail
{
    public function __construct(public readonly string $url, public readonly int $hours, public readonly int $percent, public readonly string $plan, public readonly int $months = 12, public readonly string $account = '') {}

    protected function subjectLine(): string
    {
        return __('Confirm your university email for :brand', ['brand' => Brand::name()]);
    }

    protected function template(): string
    {
        return 'mail.student-email';
    }

    protected function data(): array
    {
        return ['url' => $this->url, 'hours' => $this->hours, 'percent' => $this->percent, 'plan' => $this->plan, 'months' => $this->months, 'account' => $this->account];
    }
}
