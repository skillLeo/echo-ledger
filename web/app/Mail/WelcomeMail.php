<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/**
 * Once per account, to someone who made it themselves (App\Services\Accounts\Welcome): what the app does in one line,
 * three steps to start, the plan they are on with its numbers from the plan itself, where to get help, and why the
 * email came. No tracking and nothing to sell. Plain strings only, in the person's language.
 */
final class WelcomeMail extends AccountMail
{
    /**
     * @param  int|null  $minutes  transcription minutes a month (null = no limit)
     * @param  string|null  $storage  the plan's storage as written ("5 GB"; null = no limit)
     * @param  int|null  $trialDays  the free trial's length when one is running, with the day it ends ([$trialUntil])
     */
    public function __construct(
        public readonly string $plan,
        public readonly ?int $minutes,
        public readonly ?string $storage,
        public readonly ?int $trialDays,
        public readonly ?string $trialUntil,
        public readonly string $appsUrl,
        public readonly string $helpUrl,
        public readonly string $contactUrl,
    ) {}

    protected function subjectLine(): string
    {
        return __('Welcome to :app', ['app' => Brand::name()]);
    }

    protected function template(): string
    {
        return 'mail.welcome';
    }

    protected function data(): array
    {
        $parts = array_values(array_filter([
            match (true) {
                $this->minutes === null => __('no limit on transcription minutes'),
                $this->minutes > 0 => __(':minutes transcription minutes a month', ['minutes' => number_format($this->minutes)]),
                default => null,
            },
            $this->storage === null ? __('no limit on storage') : __(':size of storage', ['size' => $this->storage]),
        ]));
        $what = count($parts) === 2 ? __(':first and :second', ['first' => $parts[0], 'second' => $parts[1]]) : $parts[0];
        $planLine = $this->trialDays !== null && $this->trialUntil !== null
            ? __('Your free :days-day :plan trial is on until :date, with :what. No payment needed.', ['days' => $this->trialDays, 'plan' => $this->plan, 'date' => $this->trialUntil, 'what' => $what])
            : __('You\'re on the :plan plan, with :what.', ['plan' => $this->plan, 'what' => $what]);

        return ['app' => Brand::name(), 'planLine' => $planLine, 'appsUrl' => $this->appsUrl, 'helpUrl' => $this->helpUrl, 'contactUrl' => $this->contactUrl];
    }
}
