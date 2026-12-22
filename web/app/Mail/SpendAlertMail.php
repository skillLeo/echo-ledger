<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/**
 * The hourly spend alert to the super admins (SpendAlerts): customer [$customer] spending far above their usual day
 * ([$compare] is their daily average over [$days] days), or with no customer the server's last 24 hours past its daily
 * budget ([$compare]). An account number and sums only, never a name or an email.
 */
final class SpendAlertMail extends AccountMail
{
    public function __construct(
        public readonly float $spent,
        public readonly float $compare,
        public readonly string $url,
        public readonly ?int $customer = null,
        public readonly int $days = 0,
    ) {}

    public function title(): string
    {
        return $this->customer !== null ? 'Unusual spend' : 'Spend is over the daily budget';
    }

    /** One sentence, for the email and the notice. */
    public function line(): string
    {
        return $this->customer !== null
            ? sprintf('Customer #%d has spent $%s in the last 24 hours. Their daily average over the %d days before is $%s.', $this->customer, number_format($this->spent, 2), $this->days, number_format($this->compare, 2))
            : sprintf('The server has spent $%s in the last 24 hours. The daily budget is $%s.', number_format($this->spent, 2), number_format($this->compare, 2));
    }

    protected function subjectLine(): string
    {
        return Brand::name().': '.mb_strtolower($this->title());
    }

    protected function template(): string
    {
        return 'mail.spend-alert';
    }

    protected function data(): array
    {
        return ['title' => $this->title(), 'line' => $this->line(), 'url' => $this->url, 'customer' => $this->customer !== null];
    }
}
