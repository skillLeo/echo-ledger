<?php

declare(strict_types=1);

/*
 * The hourly spend alert to the super admins (App\Services\Usage\SpendAlerts, `usage:spend-alerts`). Here until they
 * move to Admin → Settings.
 */
return [
    // A customer is unusual when their last 24 hours cost more than this many times their daily average...
    'multiple' => (float) env('SPEND_ALERT_MULTIPLE', 5),
    // ... over this many days before that...
    'history_days' => (int) env('SPEND_ALERT_HISTORY_DAYS', 7),
    // ... and at least this many US$ in those 24 hours (so small spends and new customers' first steps stay quiet).
    'min_usd' => (float) env('SPEND_ALERT_MIN_USD', 5),
    // The server's US$ a day. Empty: the monthly budget alert (or the monthly US$ limit) divided by the month's days.
    'daily_usd' => env('SPEND_ALERT_DAILY_USD'),
    // One mail when so many US$ or fewer are left of the prepaid money at a company (App\Services\Usage\CompanyBalances,
    // `usage:balances`).
    'balances' => [
        'assemblyai' => (float) env('BALANCE_WARN_ASSEMBLYAI_USD', 20),
        'soniox' => (float) env('BALANCE_WARN_SONIOX_USD', 8),
    ],
];
