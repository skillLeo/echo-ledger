<?php

declare(strict_types=1);

namespace App\Support;

use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Services\Assist\AssistPlans;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\StudentOffer;
use App\Services\InterfaceFlags;
use Illuminate\Http\Request;

/**
 * The public Pricing page (since v2.1): which currency and period a visitor sees, and each plan on offer as a card and
 * a column of the comparison. The limits are the plan's own (Admin › Plans, Call Assistant's through AssistPlans), the
 * rupee price a month the plan's own too; the yearly and the dollar prices are in config/echoledger.php `site.prices`
 * (the plans table has no column for them). A currency without a price is "Contact us".
 */
final class SitePricing
{
    /** The visitor's own pick of currency, kept a year. Plain (not encrypted): the page's switch sets it in the browser. */
    public const COOKIE = 'el_site_currency';

    public const CURRENCIES = ['pkr', 'usd'];

    public const PERIODS = ['month', 'year'];

    /** Whether /pricing is public: the site switch, or the new design that has its own Pricing. */
    public static function on(Request $request): bool
    {
        return (bool) config('echoledger.site.pricing', true) || WebsiteV2::on($request);
    }

    /**
     * The currency to show: the visitor's pick (the switch, then the kept cookie), else rupees in Pakistan and dollars
     * elsewhere by the proxy's country, else by the browser's languages (Urdu or a Pakistani English). `guessed` says
     * nothing told us, so the page may look at the browser's time zone.
     *
     * @return array{currency: string, picked: string|null, guessed: bool}
     */
    public static function currency(Request $request): array
    {
        $picked = strtolower((string) $request->query('currency'));
        if (in_array($picked, self::CURRENCIES, true)) {
            return ['currency' => $picked, 'picked' => $picked, 'guessed' => false];
        }
        $kept = $request->cookie(self::COOKIE);
        if (is_string($kept) && in_array($kept, self::CURRENCIES, true)) {
            return ['currency' => $kept, 'picked' => null, 'guessed' => false];
        }
        $country = ClientCountry::of($request);
        if ($country !== null) {
            return ['currency' => $country === 'PK' ? 'pkr' : 'usd', 'picked' => null, 'guessed' => false];
        }
        foreach ($request->getLanguages() as $language) {
            if (str_starts_with(strtolower($language), 'ur') || str_ends_with(strtoupper($language), '_PK')) {
                return ['currency' => 'pkr', 'picked' => null, 'guessed' => false];
            }
        }

        return ['currency' => 'usd', 'picked' => null, 'guessed' => true];
    }

    public static function period(Request $request): string
    {
        $period = (string) $request->query('period');

        return in_array($period, self::PERIODS, true) ? $period : 'month';
    }

    /**
     * The plans on offer as Pricing's cards, cheapest first.
     *
     * @param  list<Plan>  $plans
     * @return list<array{key: string, name: string, description: string|null, everything: string|null, lines: list<string>, limits: list<string>, prices: array<string, array{amount: string, per: string|null, note: string|null, contact: bool, saving: int}>, student: array<string, string>, free: bool}>
     */
    public static function cards(array $plans): array
    {
        $cards = [];
        $below = null;
        foreach ($plans as $plan) {
            $description = SitePlans::description($plan);
            // The minutes are said once, in the limits, with whether a team shares them.
            $minutes = ['minutes' => number_format((int) $plan->limit('monthly_minutes'))];
            $minuteLines = [__(':minutes transcription minutes a month, no key needed', $minutes), __(':minutes transcription minutes a month', $minutes)];
            $lines = $below === null ? self::freeLines($plan) : array_values(array_filter(
                UpgradeFlow::highlights($plan, $below),
                fn (string $line): bool => ! in_array($line, $minuteLines, true),
            ));
            $cards[] = [
                'key' => $plan->key,
                'name' => $plan->name,
                'description' => $description === null ? null : Brand::fill(__($description)),
                'everything' => $below !== null && $below->key !== Plan::FREE && ! str_starts_with((string) $plan->description, 'Everything in') ? $below->name : null,
                'lines' => $lines,
                'limits' => self::limits($plan),
                'prices' => self::prices($plan),
                // Since PR-H06: the student price of each currency and period, on the student offer's plan.
                'student' => self::studentPrices($plan),
                'free' => $plan->costsNothing(),
            ];
            $below = $plan;
        }

        return $cards;
    }

    /**
     * The comparison table: one row a limit, then one a feature; each value a text, or true / false for a feature.
     *
     * @param  list<Plan>  $plans
     * @return list<array{label: string, values: list<string|bool>}>
     */
    public static function comparison(array $plans): array
    {
        $none = '—';
        $rows = [];
        $row = function (string $label, callable $value) use ($plans, &$rows): void {
            $rows[] = ['label' => $label, 'values' => array_map($value, $plans)];
        };
        $row(__('Transcription minutes a month'), function (Plan $plan) use ($none): string {
            $minutes = $plan->limit('monthly_minutes');

            return match (true) {
                $minutes === null => __('No limit'),
                $minutes <= 0 => $none,
                self::shared($plan) => __(':minutes, shared', ['minutes' => number_format((int) $minutes)]),
                default => number_format((int) $minutes),
            };
        });
        $row(AssistName::site('Call Assistant during calls'), function (Plan $plan) use ($none): string {
            $assist = self::assist($plan);
            if ($assist['live'] <= 0) {
                return $none;
            }

            return self::shared($plan) ? __(':time per person', ['time' => self::duration($assist['live'])]) : self::duration($assist['live']);
        });
        $row(__('Interview practice'), fn (Plan $plan): string => self::assist($plan)['practice'] > 0 ? self::duration(self::assist($plan)['practice']) : $none);
        // Since V23-15: Call Assistant's counts and tiers, where "See plans" leads, once ca_tiers is on for everyone
        // (contract 2.0.0-aw); the table is as before until then.
        if (app(InterfaceFlags::class)->forEveryone(InterfaceFlags::CA_TIERS)) {
            foreach (self::callAssistantRows($plans) as $assistRow) {
                $rows[] = $assistRow;
            }
        }
        $row(__('People'), fn (Plan $plan): string => self::count($plan->limit('seats')));
        $row(__('Devices'), fn (Plan $plan): string => self::count($plan->limit('devices')));
        $row(__('Storage'), fn (Plan $plan): string => $plan->limit('storage_bytes') === null ? __('No limit') : Formats::size((int) $plan->limit('storage_bytes')));
        $row(__('Recordings kept'), fn (Plan $plan): string => $plan->limit('retention_days') === null
            ? __('For good') : __(':count days', ['count' => number_format((int) $plan->limit('retention_days'))]));
        $row(__('Longest recording'), fn (Plan $plan): string => $plan->limit('max_file_minutes') === null ? __('No limit') : self::duration((int) $plan->limit('max_file_minutes')));
        foreach (array_keys(Features::ALL) as $key) {
            $row(self::featureName($key), fn (Plan $plan): string|bool => ($key === 'platform_transcription' ? self::minutesThenOwnKey($plan) : null) ?? $plan->allows($key));
        }

        return $rows;
    }

    /**
     * Since V23-15: Call Assistant's rows for the pricing table and the plan page's matrix, from each plan's own counts
     * (Admin › Plans, else config/assist.php): Get ready and Go deeper a month, screen help's looks, the Best model and the
     * project folder. A plan shared by a team says "per person": each person has their own counts. Screen help and the
     * project folder show only while ca_screen_help and ca_project_folder are on for everyone: no plan offers what
     * nobody can use yet.
     *
     * @param  list<Plan>  $plans
     * @return list<array{label: string, values: list<string|bool>}>
     */
    public static function callAssistantRows(array $plans): array
    {
        // None is `false`, as the table's other rows have it: no mark, and "Not included" for screen readers.
        $count = function (Plan $plan, string $key): string|false {
            $value = AssistPlans::config($plan->key, $plan)[$key];
            if ($value <= 0) {
                return false;
            }

            return self::shared($plan) ? __(':count per person', ['count' => number_format($value)]) : number_format($value);
        };
        $flags = app(InterfaceFlags::class);
        $rows = [];
        foreach ([
            'prep_builds' => __('Get ready (prepare from your files and voice notes)'),
            'deeper_units' => __('Go deeper (fuller answers from a stronger model)'),
            ...($flags->forEveryone(InterfaceFlags::CA_SCREEN_HELP) ? ['screen_looks' => __('Screen help (looks a month)')] : []),
        ] as $key => $label) {
            $rows[] = ['label' => $label, 'values' => array_map(fn (Plan $plan): string|false => $count($plan, $key), $plans)];
        }
        $rows[] = ['label' => __('Best model'), 'values' => array_map(fn (Plan $plan): bool => in_array('best', AssistPlans::config($plan->key, $plan)['tiers'], true), $plans)];
        if ($flags->forEveryone('ca_project_folder')) {
            $rows[] = ['label' => __('Project folder'), 'values' => array_map(fn (Plan $plan): bool => in_array('project_folder', AssistPlans::config($plan->key, $plan)['features'], true), $plans)];
        }

        return $rows;
    }

    /**
     * The most a year saves on any plan, in whole percent (0 when no plan has a yearly price).
     *
     * @param  list<array{prices: array<string, array{saving: int}>}>  $cards
     */
    public static function bestYearSaving(array $cards): int
    {
        $best = 0;
        foreach ($cards as $card) {
            foreach (self::CURRENCIES as $currency) {
                $best = max($best, $card['prices'][$currency.'-year']['saving'] ?? 0);
            }
        }

        return $best;
    }

    /**
     * Since PR-H01, for the Interview coach page: what Call Assistant gives on each plan on offer, from the plan's own
     * allowances (Admin › Plans), with the plan's price a month in rupees and US dollars ("Contact us" without one).
     *
     * @param  list<Plan>  $plans
     * @return list<array{key: string, name: string, live: string|null, practice: string|null, pkr: string, usd: string, free: bool}>
     */
    public static function coach(array $plans): array
    {
        $rows = [];
        foreach (self::cards($plans) as $i => $card) {
            $plan = $plans[$i];
            $assist = self::assist($plan);
            $rows[] = [
                'key' => $plan->key,
                'name' => $plan->name,
                'live' => $assist['live'] > 0 ? (self::shared($plan) ? __(':time a month per person', ['time' => self::duration($assist['live'])]) : __(':time a month', ['time' => self::duration($assist['live'])])) : null,
                'practice' => $assist['practice'] > 0 ? __(':time a month', ['time' => self::duration($assist['practice'])]) : null,
                'pkr' => $card['prices']['pkr-month']['amount'],
                'usd' => $card['prices']['usd-month']['amount'],
                'free' => $card['free'],
            ];
        }

        return $rows;
    }

    /** Minutes as people say them: "30 minutes", "5 hours", "1 hour 30 minutes". */
    public static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $h = $hours > 0 ? trans_choice(':count hour|:count hours', $hours, ['count' => number_format($hours)]) : null;
        $m = $rest > 0 || $hours === 0 ? trans_choice(':count minute|:count minutes', $rest, ['count' => $rest]) : null;

        return implode(' ', array_filter([$h, $m]));
    }

    /**
     * Each currency and period's price on the card: the amount, what it is for, a note under it, and whether it is
     * "Contact us" (no price in that currency).
     *
     * @return array<string, array{amount: string, per: string|null, note: string|null, contact: bool, saving: int}>
     */
    private static function prices(Plan $plan): array
    {
        $prices = [];
        $own = (array) (config('echoledger.site.prices.'.$plan->key) ?? []);
        foreach (self::CURRENCIES as $currency) {
            $set = $own[$currency] ?? null;
            $month = $currency === 'pkr' && $plan->pricePkr() !== null ? $plan->pricePkr() : (is_array($set) && is_numeric($set['month'] ?? null) ? (int) $set['month'] : null);
            $year = is_array($set) && is_numeric($set['year'] ?? null) ? (int) $set['year'] : null;
            foreach (self::PERIODS as $period) {
                $prices[$currency.'-'.$period] = match (true) {
                    $plan->costsNothing() => ['amount' => self::money($currency, 0), 'per' => __('a month'), 'note' => __('No payment details needed'), 'contact' => false, 'saving' => 0],
                    $month === null => ['amount' => __('Contact us'), 'per' => null, 'note' => self::shared($plan) ? __('Team prices in US dollars are on their way. Write to us and we will set your team up.') : __('Write to us for the price.'), 'contact' => true, 'saving' => 0],
                    $period === 'year' && $year !== null => self::yearly($currency, $month, $year),
                    default => ['amount' => self::money($currency, $month), 'per' => __('a month'), 'note' => $period === 'year' ? __('Paid monthly. For a yearly plan, contact us.') : self::teamNote($plan), 'contact' => false, 'saving' => 0],
                };
            }
        }

        return $prices;
    }

    /**
     * Since PR-H06: "Students: Rs 2,099 a month" for each currency and period of the student offer's plan (rupees
     * whole, dollars with cents when they have them), or [] for another plan or while the offer is off.
     *
     * @return array<string, string>
     */
    private static function studentPrices(Plan $plan): array
    {
        if (! StudentOffer::on() || $plan->key !== StudentOffer::plan()?->key || $plan->costsNothing()) {
            return [];
        }
        $out = [];
        foreach (self::prices($plan) as $variant => $price) {
            $amount = $price['contact'] ? null : self::amountOf($price['amount']);
            if ($amount === null) {
                continue;
            }
            [$currency, $period] = explode('-', $variant);
            $paidYearly = $period === 'year' && $price['per'] === __('a year');
            $student = StudentOffer::discount($amount);
            $money = $currency === 'pkr' ? Plan::rupees((int) round($student)) : '$'.number_format($student, fmod($student, 1.0) === 0.0 ? 0 : 2);
            $out[$variant] = $paidYearly ? __('Students: :amount a year', ['amount' => $money]) : __('Students: :amount a month', ['amount' => $money]);
        }

        return $out;
    }

    /** The number in a price as written ("Rs 2,999", "$12"), or null. */
    private static function amountOf(string $amount): ?float
    {
        $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', $amount));

        return is_string($digits) && $digits !== '' && is_numeric($digits) ? (float) $digits : null;
    }

    /** @return array{amount: string, per: string, note: string, contact: bool, saving: int} */
    private static function yearly(string $currency, int $month, int $year): array
    {
        $saving = $month > 0 ? (int) round(($month * 12 - $year) / ($month * 12) * 100) : 0;
        // A year that doesn't split into whole months is "about" its rounded month ($108 is $9; Rs 29,990 about Rs 2,499).
        $perMonth = self::money($currency, (int) round($year / 12));
        $exact = $year % 12 === 0;
        $note = match (true) {
            $saving > 0 && $exact => __(':amount a month, paid once a year. Save :saving%.', ['amount' => $perMonth, 'saving' => $saving]),
            $saving > 0 => __('About :amount a month, paid once a year. Save :saving%.', ['amount' => $perMonth, 'saving' => $saving]),
            $exact => __(':amount a month, paid once a year.', ['amount' => $perMonth]),
            default => __('About :amount a month, paid once a year.', ['amount' => $perMonth]),
        };

        return ['amount' => self::money($currency, $year), 'per' => __('a year'), 'note' => $note, 'contact' => false, 'saving' => max(0, $saving)];
    }

    private static function teamNote(Plan $plan): ?string
    {
        $seats = $plan->limit('seats');

        return self::shared($plan) && $seats !== null ? __('For a team of up to :count people', ['count' => number_format((int) $seats)]) : null;
    }

    private static function money(string $currency, int $amount): string
    {
        return $currency === 'pkr' ? Plan::rupees($amount) : '$'.number_format($amount);
    }

    /** A plan for more than one person: its minutes are the team's. */
    private static function shared(Plan $plan): bool
    {
        $seats = $plan->limit('seats');

        return $seats === null || $seats > 1;
    }

    /** @return array{live: int, practice: int} Call Assistant's minutes a month, live during calls and in practice */
    private static function assist(Plan $plan): array
    {
        $config = AssistPlans::config($plan->key, $plan);

        return [
            'live' => $config['live_modes'] === [] ? 0 : intdiv($config['seconds'], 60),
            'practice' => intdiv($config['practice']['seconds'], 60),
        ];
    }

    private static function count(int|float|null $value): string
    {
        return $value === null ? __('No limit') : number_format((int) $value);
    }

    /**
     * The first plan's own features, in the features registry's words.
     *
     * @return list<string>
     */
    private static function freeLines(Plan $plan): array
    {
        return array_values(array_map(fn (string $f): string => self::featureName($f),
            array_filter(array_keys(Features::ALL), fn (string $f): bool => $plan->allows($f))));
    }

    /** "120 minutes a month, then your own Groq key": the free plan, while it has transcription on EchoLedger; else null. */
    public static function minutesThenOwnKey(?Plan $plan): ?string
    {
        $minutes = $plan?->limit('monthly_minutes');

        return $plan !== null && $plan->costsNothing() && $plan->allows('platform_transcription') && $minutes > 0
            ? __(':minutes minutes a month, then your own Groq key', ['minutes' => number_format((int) $minutes)]) : null;
    }

    /** A feature's name in the page's language, with the product's name where it has one. */
    private static function featureName(string $feature): string
    {
        return Brand::fill(__(Features::ALL[$feature]['name']));
    }

    /** @return list<string> the plan's limits: minutes (and whether the team shares them), Call Assistant, storage, devices, keeping */
    private static function limits(Plan $plan): array
    {
        $minutes = $plan->limit('monthly_minutes');
        $storage = $plan->limit('storage_bytes');
        $devices = $plan->limit('devices');
        $days = $plan->limit('retention_days');
        $assist = self::assist($plan);
        $perPerson = self::shared($plan);

        return array_values(array_filter([
            match (true) {
                $minutes === null => __('Transcription minutes: no limit'),
                $minutes <= 0 => null,
                $perPerson => __(':minutes transcription minutes a month, shared by the team', ['minutes' => number_format((int) $minutes)]),
                default => __(':minutes transcription minutes a month', ['minutes' => number_format((int) $minutes)]),
            },
            $assist['live'] > 0 ? ($perPerson
                ? AssistName::site('Call Assistant during calls: :time a month per person', replace: ['time' => self::duration($assist['live'])])
                : AssistName::site('Call Assistant during calls: :time a month', replace: ['time' => self::duration($assist['live'])])) : null,
            $assist['practice'] > 0 ? __('Interview practice: :time a month', ['time' => self::duration($assist['practice'])]) : null,
            $storage === null ? __('Storage: no limit') : __(':size of storage', ['size' => Formats::size((int) $storage)]),
            $devices === null ? __('Devices: no limit') : trans_choice(':count device|:count devices', (int) $devices, ['count' => number_format((int) $devices)]),
            $days === null ? __('Recordings kept for good') : __('Recordings kept :days days', ['days' => number_format((int) $days)]),
        ]));
    }
}
