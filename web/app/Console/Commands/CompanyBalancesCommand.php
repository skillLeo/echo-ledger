<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SettingsRepository;
use App\Services\Usage\CompanyBalances;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/** Every hour: whether the prepaid money at AssemblyAI and Soniox gets low (CompanyBalances). By hand it says what is left and takes a new number. */
final class CompanyBalancesCommand extends Command
{
    protected $signature = 'usage:balances
        {company? : assemblyai or soniox; without it, both}
        {--is= : the balance in US$ that you read on the company\'s billing page}
        {--at= : when you read it, in the time zone of the site, such as "2026-12-28 09:08"; without it, now}
        {--tests= : what our own tests spent there since that balance, in US$, all of them together}';

    protected $description = 'Says what is left of the prepaid money at AssemblyAI and Soniox, and tells the owner by mail when it gets low';

    public function handle(CompanyBalances $balances, SettingsRepository $settings): int
    {
        $companies = CompanyBalances::companies();
        $company = $this->argument('company');
        if ($company !== null && ! isset($companies[$company])) {
            return $this->wrong('The company is one of: '.implode(', ', array_keys($companies)).'.');
        }
        ['is' => $is, 'at' => $at, 'tests' => $tests] = $this->options();
        if ($company === null && ($is !== null || $at !== null || $tests !== null)) {
            return $this->wrong('Say which company it is.');
        }
        if (($is !== null && ! self::isMoney($is)) || ($tests !== null && ! self::isMoney($tests))) {
            return $this->wrong('The money is a number in US$, such as 39.76.');
        }
        if ($at !== null && $is === null) {
            return $this->wrong('--at belongs to a balance: say --is too.');
        }
        if ($is !== null) {
            try {
                $read = $at === null ? now() : Carbon::parse((string) $at, $settings->displayTimezone());
            } catch (Throwable) {
                return $this->wrong('--at is no time, such as "2026-12-28 09:08".');
            }
            if ($read->isFuture()) {
                return $this->wrong('--at is in the future.');
            }
            $balances->write($company, (float) $is, $read);
        }
        if ($tests !== null && ! $balances->tests($company, (float) $tests)) {
            return $this->wrong("There is no balance of {$companies[$company]} yet: say --is first.");
        }
        $balances->check();
        foreach ($company === null ? array_keys($companies) : [$company] as $one) {
            $this->line($balances->sentence($one));
        }

        return self::SUCCESS;
    }

    private static function isMoney(mixed $said): bool
    {
        return is_numeric($said) && is_finite((float) $said) && (float) $said >= 0 && (float) $said <= 1_000_000;
    }

    private function wrong(string $why): int
    {
        $this->error($why.' Nothing was changed.');

        return self::FAILURE;
    }
}
