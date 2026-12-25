<?php

declare(strict_types=1);

namespace App\Filament\Pages\Storage;

use App\Exceptions\ApiError;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\StorageAddon;
use App\Models\UpgradeRequest;
use App\Models\UserAddon;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\ConsoleAccess;
use App\Support\Formats;
use App\Support\Limits;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Validation\ValidationException;

/**
 * Settings › Storage › Get more storage (STO-D, docs/PLAN_STORAGE.md §5): the storage add-ons the person's plan takes, as
 * radio cards, a month or a year, beside the next plan up so they choose freely; their running add-ons; and "Request
 * +5 GB storage" with what they will pay. The bank details, the receipt and the request's page are the upgrade flow's.
 * With a storage request open the page goes to it. A plan without add-ons says so and offers the plans.
 */
class GetMoreStorage extends Page
{
    protected static ?string $slug = 'settings/storage/more';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.storage.get-more';

    public ?int $pack = null;

    public string $period = 'month';

    public ?string $error = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'storage.more';
    }

    public static function canAccess(): bool
    {
        return ConsoleAccess::open() && SettingsContext::current() !== null;
    }

    public function getTitle(): string
    {
        return __('Get more storage');
    }

    public function getHeading(): string
    {
        return '';
    }

    public function mount(): void
    {
        $open = app(StorageAddons::class)->openFor($this->context()->user);
        if ($open instanceof UpgradeRequest) {
            $this->redirect(UpgradeFlow::statusUrl($open));

            return;
        }
        // A Renew link chooses the pack and the period it had (a period the pack no longer sells falls back to a month).
        $wanted = (int) request()->query('pack', '0');
        $packs = $this->packs();
        $this->pack = in_array($wanted, array_map(fn (StorageAddon $p): int => $p->id, $packs), true) ? $wanted : ($packs[0]->id ?? null);
        $this->period = 'month';
        $this->choosePeriod((string) request()->query('period', 'month'));
    }

    /** @return list<StorageAddon> */
    public function packs(): array
    {
        return array_values(app(StorageAddons::class)->packsFor($this->context()->user)->all());
    }

    public function selected(): ?StorageAddon
    {
        foreach ($this->packs() as $pack) {
            if ($pack->id === $this->pack) {
                return $pack;
            }
        }

        return null;
    }

    public function choose(int $id): void
    {
        if (! in_array($id, array_map(fn (StorageAddon $p): int => $p->id, $this->packs()), true)) {
            return;
        }
        $this->pack = $id;
        $this->error = null;
        if ($this->selected()?->yearly_price === null) {
            $this->period = 'month';
        }
    }

    public function choosePeriod(string $period): void
    {
        if (in_array($period, StorageAddons::PERIODS, true) && ($period === 'month' || $this->selected()?->yearly_price !== null)) {
            $this->period = $period;
        }
    }

    /** Request +5 GB storage: the request is made, the bank details are next. */
    public function submit(): void
    {
        $this->error = null;
        $context = $this->context();
        $pack = $this->selected();
        if ($pack === null) {
            $this->error = __('This add-on isn\'t available right now. Please choose another.');

            return;
        }
        // The same daily bucket as POST /api/v1/storage/addon-requests and /api/upgrade-requests (throttle:upgrade-request).
        // One refused here made nothing, so it gives its place back, as on Choose plan.
        $key = StorageAddons::requestLimiterKey($context->user->id);
        try {
            $request = Limits::attempt($key, StorageAddons::REQUESTS_A_DAY, fn (): UpgradeRequest => app(StorageAddons::class)->request($context->user, $context->workspaceId(), $pack->id, $this->period), 86400);
        } catch (ApiError $e) {
            $pending = $e->extra()['request']['id'] ?? null;
            if ($e->apiCode() === 'request_pending' && is_string($pending)) {
                $this->redirect(UpgradeFlow::statusUrl($pending));

                return;
            }
            $this->error = match ($e->apiCode()) {
                'addons_not_allowed' => __("Your plan doesn't include storage add-ons."),
                'rate_limited' => __('Too many tries today. Please try again later.'),
                default => __('This add-on isn\'t available right now. Please choose another.'),
            };

            return;
        } catch (ValidationException) {
            $this->error = __('This add-on isn\'t available right now. Please choose another.');

            return;
        }
        if (! $request instanceof UpgradeRequest) {
            $this->error = __('Too many tries today. Please try again later.');

            return;
        }
        SettingsContext::forget();
        $this->redirect(UpgradeFlow::payUrl($request));
    }

    /** A pack's price in the console's language: "Rs 500 a month", "Rs 5,000 a year". */
    public static function priceText(StorageAddon $pack, string $period): ?string
    {
        $amount = $pack->priceFor($period);
        if ($amount === null) {
            return null;
        }
        $money = StorageAddon::money($amount, $pack->currency);

        return $period === 'year' ? __(':amount a year', ['amount' => $money]) : __(':amount a month', ['amount' => $money]);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $context = $this->context();
        $user = $context->user;
        $account = app(StorageAccount::class);
        $addons = app(StorageAddons::class);
        $used = $account->usedBytes($user->id);
        $total = $account->totalBytes($user->id);
        $plan = $account->plan($user->id);
        $selected = $this->selected();
        $cards = array_map(fn (StorageAddon $pack): array => [
            'id' => $pack->id,
            'size' => StorageAddons::size($pack->bytes),
            'name' => $pack->name !== StorageAddons::size($pack->bytes) ? $pack->name : null,
            'price' => self::priceText($pack, 'month'),
            'yearly' => self::priceText($pack, 'year'),
        ], $this->packs());
        // Side by side (§5): the next plan up, with its storage and price, so the person can choose a plan instead.
        $next = $context->flag('buyer') && ! $context->flag('member') ? ($context->higherPlans()[0] ?? null) : null;
        $amount = $selected?->priceFor($this->period);

        return [
            'allowed' => $plan->addons_allowed,
            'usedLine' => $total === null ? __(':used used', ['used' => Formats::size($used)]) : __(':used of :total used', ['used' => Formats::size($used), 'total' => Formats::size($total)]),
            'percent' => $total !== null && $total > 0 ? min(100, (int) floor($used * 100 / $total)) : null,
            'planLine' => $plan->storage_bytes === null
                ? __(':plan plan: unlimited storage', ['plan' => $plan->name])
                : __(':plan plan: :size', ['plan' => $plan->name, 'size' => Formats::size((int) $plan->storage_bytes)]),
            'running' => $addons->running($user->id)->map(fn (UserAddon $addon): array => [
                'size' => StorageAddons::size($addon->bytes),
                'until' => $addon->ends_at !== null ? __('Until :date', ['date' => UpgradeFlow::day($addon->ends_at, year: true)]) : __('No end date'),
            ])->all(),
            // Renewals approved before the current one ends: they start then.
            'upcoming' => $addons->upcoming($user->id)->map(fn (UserAddon $addon): array => [
                'size' => StorageAddons::size($addon->bytes),
                'until' => $addon->ends_at !== null
                    ? __('From :from until :date', ['from' => UpgradeFlow::day($addon->starts_at, year: true), 'date' => UpgradeFlow::day($addon->ends_at, year: true)])
                    : __('From :from', ['from' => UpgradeFlow::day($addon->starts_at, year: true)]),
            ])->all(),
            'cards' => $cards,
            'selected' => $selected,
            'yearly' => $selected?->yearly_price !== null,
            'toPay' => $selected !== null && $amount !== null ? StorageAddon::money($amount, $selected->currency) : null,
            'payLine' => $selected !== null ? ($this->period === 'year' ? __('for 1 year') : __('for 1 month')) : null,
            'requestLabel' => $selected !== null ? __('Request :plan', ['plan' => __(':size storage', ['size' => StorageAddons::size($selected->bytes)])]) : __('Get more storage'),
            'next' => $next instanceof Plan ? [
                'name' => $next->name,
                'line' => $next->storage_bytes === null
                    ? __(':plan: unlimited storage for :price', ['plan' => $next->name, 'price' => UpgradeFlow::priceText($next)])
                    : __(':plan: :size for :price', ['plan' => $next->name, 'size' => Formats::size((int) $next->storage_bytes), 'price' => UpgradeFlow::priceText($next)]),
                'url' => UpgradeFlow::entryUrl($context, $next->key),
            ] : null,
            'backUrl' => EditProfile::settingsUrl('storage'),
        ];
    }

    private function context(): SettingsContext
    {
        $context = SettingsContext::current();
        abort_if($context === null, 403);

        return $context;
    }
}
