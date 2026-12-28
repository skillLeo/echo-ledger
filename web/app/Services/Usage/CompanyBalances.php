<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The prepaid money at the companies that hear for us. No key of ours can ask them for it, so it is counted: the last balance
 * that somebody read on the company's page (Admin › Server usage › Money left, or `usage:balances --is=`), less what the
 * usage ledger has for that company since, less what our own tests spent there since (`usage:balances --tests=`).
 *
 * When US$ `warn_usd` or less are left (config/usage_alerts.php), the owner gets one mail while there is still enough, and
 * one when a new balance above it is written down (AlarmKind::LowCredit). Nothing stops here.
 *
 * @phpstan-type Left array{company: string, usd: float, read: float, at: Carbon, customers: float, tests: float, days: int}
 */
final readonly class CompanyBalances
{
    /** After so many days a mail says that the last number that somebody read there is old. */
    private const OLD_DAYS = 14;

    private const SETTING = 'balances.';

    public function __construct(private SettingsRepository $settings, private CredentialVault $vault) {}

    /** @return array<string, string> the companies whose balance is counted: key => name */
    public static function companies(): array
    {
        return array_map(static fn (string $key): string => self::name($key),
            array_combine($keys = [SttProviderKey::AssemblyAi->value, SttProviderKey::Soniox->value], $keys));
    }

    /** Somebody read [$usd] at [$company] at [$at]. What was spent before, by customers or by tests, is in it. */
    public function write(string $company, float $usd, Carbon $at): void
    {
        $this->settings->set(self::SETTING.$company, ['usd' => round($usd, 2), 'at' => $at->copy()->utc()->toIso8601String(), 'tests' => 0]);
    }

    /** Our own tests spent [$usd] at [$company] since the balance that is written down, all of them together. False: there is none. */
    public function tests(string $company, float $usd): bool
    {
        $written = $this->written($company);
        if ($written === null) {
            return false;
        }
        $this->settings->set(self::SETTING.$company, ['usd' => $written['usd'], 'at' => $written['at']->toIso8601String(), 'tests' => round($usd, 2)]);

        return true;
    }

    /** @return Left|null what is left at [$company], or null when nobody wrote a balance down */
    public function left(string $company): ?array
    {
        $written = $this->written($company);
        if ($written === null) {
            return null;
        }
        $customers = (float) UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('billable', true)->where('provider', $company)
            // By the server's clock. The index: a row written since then is dated at most MAX_REPORT_AGE_DAYS before it (UsageLedger).
            ->where('occurred_at', '>=', $written['at']->copy()->subDays(UsageLedger::MAX_REPORT_AGE_DAYS))
            ->where('created_at', '>=', $written['at'])->sum('cost_usd');

        return ['company' => self::name($company), 'usd' => round($written['usd'] - $customers - $written['tests'], 2), 'read' => $written['usd'], 'at' => $written['at'],
            'customers' => round($customers, 2), 'tests' => $written['tests'], 'days' => (int) floor($written['at']->diffInDays(now(), true))];
    }

    /** What is left at [$company], in words for whoever runs the server. */
    public function sentence(string $company): string
    {
        $left = $this->left($company);
        if ($left === null) {
            return self::name($company).': not known. Nobody wrote its balance down yet.';
        }

        return sprintf('%s: about %s left. Written down: %s on %s, %s. Since then: customers %s, our tests %s.', $left['company'], self::money($left['usd']), self::money($left['read']),
            $left['at']->copy()->setTimezone($this->settings->consoleTimezone())->format('j M Y H:i T'),
            match ($left['days']) {
                0 => 'today', 1 => '1 day ago', default => $left['days'].' days ago'
            }, self::money($left['customers']), self::money($left['tests']));
    }

    /**
     * The look of each hour, and after a balance was written down: tells the owner when the money gets low, and that it is
     * over. With [$now] false the mail goes with the next minute's run of the alarms: somebody waits for a page.
     */
    public function check(bool $now = true): void
    {
        foreach (array_keys(self::companies()) as $company) {
            $left = $this->left($company);
            if ($left === null) {
                // For whoever reads the log: without a first number nobody would ever be warned.
                if ($this->vault->has($company, 'api_key')) {
                    Log::warning('The balance of '.self::name($company)." is not known, so nobody can be warned before it is used up: php artisan usage:balances {$company} --is=<US\$ on its billing page>");
                }

                continue;
            }
            $key = Alarms::companyKey($company, AlarmKind::LowCredit);
            if ($left['usd'] > (float) config("usage_alerts.balances.{$company}")) {
                ErrorAlerts::over($key, $now);

                continue;
            }
            ErrorAlerts::problem($key, $left['company'].': the prepaid money is getting low', [$this->sentence($company)], AlarmKind::LowCredit, [
                ...AlarmKind::company($company), 'left' => self::money($left['usd']),
                'old' => $left['at']->lt(now()->subDays(self::OLD_DAYS)) ? " The last number that somebody read there is {$left['days']} days old, so please look there first." : '',
            ], $now);
        }
    }

    /** @return array{usd: float, at: Carbon, tests: float}|null */
    private function written(string $company): ?array
    {
        $written = $this->settings->get(self::SETTING.$company);

        return is_array($written) && isset($written['usd'], $written['at'])
            ? ['usd' => (float) $written['usd'], 'at' => Carbon::parse((string) $written['at'])->utc(), 'tests' => (float) ($written['tests'] ?? 0)] : null;
    }

    private static function name(string $company): string
    {
        return AlarmKind::company($company)['company'];
    }

    private static function money(float $usd): string
    {
        return ($usd < 0 ? 'minus ' : '').'US$'.number_format(abs($usd), 2);
    }
}
