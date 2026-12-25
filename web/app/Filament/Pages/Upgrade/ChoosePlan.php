<?php

declare(strict_types=1);

namespace App\Filament\Pages\Upgrade;

use App\Exceptions\ApiError;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\AssistantPlanRows;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\PlanChange;
use App\Services\Entitlements\PromoCodes;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\ConsoleAccess;
use App\Support\Brand;
use App\Support\Formats;
use App\Support\Limits;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Upgrade, step 1 (since v1.7): the plans above yours as radio cards (the next one chosen, or the lowest with the
 * feature that opened it), a promo code, a note for our team, and "Request {Pro}" with what you will pay. Since
 * 2.0.0-ap the plans below yours too ("Change plan"): a lower one shows what changes before it is asked for (when
 * it starts, storage, minutes, devices, people, keeping recordings and the features that go), and one that keeps
 * recordings for fewer days needs the box ticked.
 */
class ChoosePlan extends Page
{
    protected static ?string $slug = 'settings/plan/upgrade';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Upgrade';

    protected string $view = 'filament.upgrade.choose';

    public string $plan = '';

    public ?string $feature = null;

    public string $promo = '';

    public bool $promoOpen = false;

    /**
     * The code Apply checked (with its limit, PromoCodes::checkThrottled()). Locked: the browser can't put a code here
     * itself and send it with Request, past the limit.
     *
     * @var array{code: string, plan: string, plan_name: string, percent: int, free: bool, months: int}|null
     */
    #[Locked]
    public ?array $promoApplied = null;

    public ?string $promoError = null;

    public string $note = '';

    public ?string $error = null;

    /** Since 2.0.0-ap: the person has read that the plan keeps recordings for fewer days. */
    public bool $confirmRetention = false;

    /**
     * Since 2.0.0-ap: what changes on the chosen lower plan, worked out once per plan chosen (not on every render).
     *
     * @var array{plan: string, data: array<string, mixed>|null}|null
     */
    #[Locked]
    public ?array $changeFor = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'upgrade';
    }

    public function getTitle(): string
    {
        // "Upgrade" as the page's name (the noun); lang/ur.json's "Upgrade" is the button's verb. With plans below
        // yours too (since 2.0.0-ap), "Change plan".
        $context = SettingsContext::current();

        return $context !== null && $context->lowerPlans() !== [] ? __('Change plan') : __('upgrade_context.page_title');
    }

    public static function canAccess(): bool
    {
        $context = SettingsContext::current();

        return ConsoleAccess::open() && $context !== null && $context->flag('buyer') && ! $context->flag('member');
    }

    public function mount(): void
    {
        $context = $this->context();
        if (($open = $context->openRequest()) !== null) {
            $this->redirect(UpgradeFlow::statusUrl($open));

            return;
        }
        $plans = $this->plans();
        if ($plans === []) {
            $this->redirect(EditProfile::settingsUrl('plan'));

            return;
        }
        $feature = (string) request()->query('feature', '');
        $this->feature = isset(Features::ALL[$feature]) ? $feature : null;
        $wanted = (string) request()->query('plan', '');
        $keys = array_map(fn (Plan $p): string => $p->key, $plans);
        $withFeature = $this->feature !== null ? array_values(array_filter($plans, fn (Plan $p): bool => $p->allows((string) $this->feature)))[0] ?? null : null;
        // The plan asked for, else the lowest with the feature, else the next higher one (or, at the top, the next lower).
        $this->plan = in_array($wanted, $keys, true) ? $wanted : ($withFeature->key ?? $keys[0]);
        $promo = strtoupper(trim((string) request()->query('promo', '')));
        if ($promo !== '') {
            $this->promo = $promo;
            $this->promoOpen = true;
            $this->applyPromo();
        }
    }

    /** @return list<Plan> the plans above yours, then (since 2.0.0-ap) the ones below it, the nearest first */
    public function plans(): array
    {
        return [...$this->context()->higherPlans(), ...array_reverse($this->context()->lowerPlans())];
    }

    /** Since 2.0.0-ap: whether the chosen plan is below the current one. */
    public function lower(): bool
    {
        $plan = $this->selected();

        return $plan !== null && Plan::changeBetween($this->context()->paidPlan(), $plan) === Plan::LOWER;
    }

    public function selected(): ?Plan
    {
        foreach ($this->plans() as $plan) {
            if ($plan->key === $this->plan) {
                return $plan;
            }
        }

        return null;
    }

    public function choose(string $key): void
    {
        if (! in_array($key, array_map(fn (Plan $p): string => $p->key, $this->plans()), true)) {
            return;
        }
        $this->plan = $key;
        $this->error = null;
        $this->confirmRetention = false;
        if ($this->promoApplied !== null || $this->promoError !== null) {
            $this->applyPromo();
        }
    }

    /** The promo code, checked for the chosen plan; a code for another plan says which and is not sent. */
    public function applyPromo(): void
    {
        $this->promoError = null;
        $this->promoApplied = null;
        $code = strtoupper(trim($this->promo));
        if (mb_strlen($code) < 6 || mb_strlen($code) > 24 || preg_match('/^[A-Z0-9-]+$/', $code) !== 1) {
            $this->promoError = __("We don't know this code. Check the spelling.");

            return;
        }
        try {
            $answer = app(PromoCodes::class)->checkThrottled($this->context()->user, $code, $this->plan, request()->ip());
        } catch (ApiError $e) {
            $this->promoError = EditProfile::promoError($e);

            return;
        }
        $this->promo = $answer['code'];
        $this->promoApplied = ['code' => $answer['code'], 'plan' => $answer['plan'], 'plan_name' => $answer['plan_name'], 'percent' => $answer['percent'], 'free' => $answer['free'], 'months' => $answer['months']];
    }

    public function removePromo(): void
    {
        $this->promo = '';
        $this->promoApplied = null;
        $this->promoError = null;
    }

    /** Request {Pro}: the request is made; the bank details are next (or, with a 100 % code, the plan is on). */
    public function submit(): void
    {
        $this->error = null;
        $context = $this->context();
        $plan = $this->selected();
        if ($plan === null) {
            $this->error = __("This plan isn't available right now. Please choose another.");

            return;
        }
        // The same daily bucket as POST /api/upgrade-requests and Get more storage (throttle:upgrade-request): each
        // request reaches the staff by email, so the website must not make more of them than the apps can. One refused
        // here (the box not ticked, another request waiting) made nothing, so it gives its place back.
        $key = StorageAddons::requestLimiterKey($context->user->id);
        try {
            // A lower plan that costs nothing has nothing to pay, so no promo code goes with it.
            $promo = $this->lower() && $plan->costsNothing() ? null : ($this->promoApplied['code'] ?? null);
            $request = Limits::attempt($key, StorageAddons::REQUESTS_A_DAY, fn (): UpgradeRequest => app(UpgradeRequests::class)->create($context->user, $context->workspaceId(), $plan->key,
                trim($this->note) !== '' ? mb_substr(trim($this->note), 0, 500) : null, $promo, confirmRetention: $this->confirmRetention), 86400);
        } catch (ApiError $e) {
            $pending = $e->extra()['request']['id'] ?? null;
            if ($e->apiCode() === 'request_pending' && is_string($pending) && UpgradeRequest::query()->where('user_id', $context->user->id)->whereKey($pending)->exists()) {
                $this->redirect(UpgradeFlow::statusUrl($pending));

                return;
            }
            // The preview may have changed (another member asked meanwhile): worked out again on the next render.
            $this->changeFor = null;
            $this->error = match ($e->apiCode()) {
                'request_pending' => self::pendingError($e),
                'not_allowed' => __('Only the owner or an admin can change this workspace\'s plan.'),
                'plan_change_waiting' => self::waitingLine($e->extra()),
                'needs_confirm' => __('Tick the box to say you have read what happens to older recordings.'),
                'rate_limited' => __('Too many tries today. Please try again later.'),
                'promo_other_plan', 'invalid_promo_code' => EditProfile::promoError($e),
                default => __("This plan isn't available right now. Please choose another."),
            };

            return;
        } catch (ValidationException) {
            $this->error = __("This plan isn't available right now. Please choose another.");

            return;
        }
        if (! $request instanceof UpgradeRequest) {
            $this->error = __('Too many tries today. Please try again later.');

            return;
        }
        SettingsContext::forget();
        app(Entitlements::class)->forget();
        $this->redirect($request->status === UpgradeRequest::APPROVED ? UpgradeFlow::statusUrl($request) : UpgradeFlow::payUrl($request));
    }

    /** UpgradeRequests' "still waiting" answer in the console's language (the API's own words stay English). */
    private static function pendingError(ApiError $e): string
    {
        $key = $e->extra()['request']['plan'] ?? null;
        if (! is_string($key) || $key === '') {
            return $e->getMessage();
        }

        // The plan's name as UpgradeRequests writes it: its name, else its key.
        return __('Your request for :plan is still waiting. We will tell you once it is decided.',
            ['plan' => (string) (Plan::query()->where('key', $key)->value('name') ?? $key)]);
    }

    /**
     * UpgradeRequests' `plan_change_waiting` answer in the console's language.
     *
     * @param  array<string, mixed>  $extra
     */
    private static function waitingLine(array $extra): string
    {
        $key = is_string($extra['plan'] ?? null) ? $extra['plan'] : '';
        $name = (string) (Plan::query()->where('key', $key)->value('name') ?? $key);

        return is_string($extra['starts_at'] ?? null)
            ? __('Your plan moves to :plan on :date. To choose another plan, cancel that change on Plan & billing first.', ['plan' => $name, 'date' => UpgradeFlow::longDay($extra['starts_at'])])
            : __('A change to :plan is already set. To choose another plan, cancel it on Plan & billing first.', ['plan' => $name]);
    }

    /**
     * Since 2.0.0-ap, for a lower plan: what changes, as Settings rows (PlanChange's preview, in the console's
     * language). Rows over the new plan's limits say what happens; nothing is deleted.
     *
     * @return array{rows: list<array{title: string, value: string|null, sub: string|null, tone: string|null}>, needs_confirm: bool, payment: bool}|null
     */
    public function changeData(): ?array
    {
        $plan = $this->selected();
        if ($plan === null) {
            return null;
        }
        if (($this->changeFor['plan'] ?? null) !== $plan->key) {
            $this->changeFor = ['plan' => $plan->key, 'data' => $this->lower() || $this->keepsLess($plan) ? $this->workOutChange($plan) : null];
        }

        return $this->changeFor['data'];
    }

    /** Whether [$plan] keeps the workspace's recordings for fewer days (a higher plan may too): the box is then asked. */
    private function keepsLess(Plan $plan): bool
    {
        $context = $this->context();

        return app(PlanChange::class)->keeping($context->user, $context->workspaceId(), $plan)['shorter'];
    }

    /**
     * @return array{rows: list<array{title: string, value: string|null, sub: string|null, tone: string|null}>, needs_confirm: bool, payment: bool}
     */
    private function workOutChange(Plan $plan): array
    {
        $context = $this->context();
        $preview = app(PlanChange::class)->preview($context->user, $context->workspaceId(), $plan);
        $current = $context->plan()->name;
        $name = $plan->name;
        $rows = [];
        $rows[] = ['title' => __('Starts'), 'value' => match (true) {
            is_string($preview['starts_at']) => UpgradeFlow::day($preview['starts_at'], year: true),
            ! $preview['payment'] => __('Now'),
            default => __('Once approved'),
        }, 'sub' => is_string($preview['starts_at']) ? __('Until then you keep :plan.', ['plan' => $current]) : null, 'tone' => null];
        $storage = $preview['storage'];
        if (is_int($storage['total_bytes'])) {
            $rows[] = ['title' => __('Storage'), 'value' => __(':used of :limit', ['used' => Formats::size($storage['used_bytes']), 'limit' => Formats::size($storage['total_bytes'])]),
                'sub' => $storage['over'] ? __('Nothing is deleted. New recordings wait on your devices until you free up space or get more storage.') : null,
                'tone' => $storage['over'] ? 'warning' : null];
        }
        $minutes = $preview['monthly_minutes'];
        // A plan with no minutes of its own (Free: your own key) says so under "does not have".
        if (is_int($minutes['limit']) && $minutes['limit'] > 0) {
            $rows[] = ['title' => __('Transcription minutes'), 'value' => __(':used of :limit min', ['used' => number_format($minutes['used']), 'limit' => number_format($minutes['limit'])]),
                'sub' => $minutes['over'] ? __('Transcription pauses until the 1st of next month.') : null, 'tone' => $minutes['over'] ? 'warning' : null];
        }
        $devices = $preview['devices'];
        if (is_int($devices['limit'])) {
            $rows[] = ['title' => __('Devices'), 'value' => __(':used of :limit', ['used' => number_format($devices['used']), 'limit' => number_format($devices['limit'])]),
                'sub' => $devices['over'] ? __('Your devices stay signed in. A new one can sign in once you remove one.') : null, 'tone' => $devices['over'] ? 'warning' : null];
        }
        $seats = $preview['seats'];
        if (is_int($seats['limit']) && ($seats['used'] > 1 || $seats['limit'] > 1)) {
            $rows[] = ['title' => __('Team members'), 'value' => __(':used of :limit', ['used' => number_format($seats['used']), 'limit' => number_format($seats['limit'])]),
                'sub' => $seats['over'] ? __('Everyone stays. Nobody new can join.') : null, 'tone' => $seats['over'] ? 'warning' : null];
        }
        $keep = $preview['retention_days'];
        if ($keep['shorter'] && is_int($keep['new'])) {
            $rows[] = ['title' => __('Keep recordings for'), 'value' => __(':days days', ['days' => number_format($keep['new'])]),
                'sub' => PlanChange::keepingLine($keep['new'], (string) $keep['scope'], (int) $keep['recordings'], (int) $keep['bytes'], app()->getLocale()), 'tone' => 'warning'];
        }
        $lost = array_map(fn (string $f): string => Brand::fill(__(Features::ALL[$f]['name'] ?? $f)), $preview['features_lost']);
        if ($storage['addons_lost']) {
            // The add-ons running keep counting until they end; none can be bought or renewed on the new plan.
            $lost[] = __('Storage add-ons (yours run until they end)');
        }
        if ($lost !== []) {
            $rows[] = ['title' => __(':plan does not have', ['plan' => $name]), 'value' => null, 'sub' => implode(__(', '), $lost), 'tone' => null];
        }

        return ['rows' => $rows, 'needs_confirm' => (bool) $preview['needs_confirm'], 'payment' => (bool) $preview['payment']];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $context = $this->context();
        $plans = $this->plans();
        $selected = $this->selected();
        $percent = $this->promoApplied !== null && $this->promoApplied['plan'] === $this->plan ? $this->promoApplied['percent'] : 0;
        // Since PR-H06: without a code, the student offer on its plan (UpgradeRequests::create() prices the request so).
        $student = $percent === 0 && $selected !== null && ! $this->lower() ? StudentOffer::percentFor($context->user, $selected) : 0;
        $percent = $percent > 0 ? $percent : $student;
        $cards = [];
        $below = $context->paidPlan();
        foreach ($context->higherPlans() as $plan) {
            $cards[] = ['key' => $plan->key, 'name' => $plan->name, 'price' => UpgradeFlow::studentPriceText($context->user, $plan) ?? UpgradeFlow::priceText($plan),
                'everything' => $below->key === Plan::FREE || ! $below->allows('platform_transcription') ? null : $below->name, 'lines' => UpgradeFlow::highlights($plan, $below)];
            $below = $plan;
        }
        // Since 2.0.0-ap: the plans below yours, highest first; what changes shows under them once one is chosen.
        $lowerCards = array_map(fn (Plan $plan): array => ['key' => $plan->key, 'name' => $plan->name,
            'price' => $plan->costsNothing() ? UpgradeFlow::freeLine($plan) : UpgradeFlow::priceText($plan), 'everything' => null, 'lines' => []],
            array_reverse($context->lowerPlans()));
        $change = $this->changeData();
        $lower = $change !== null;
        $noPayment = $lower && ! $change['payment'];
        $waiting = Entitlements::nextPayload($context->workspaceId());
        $months = $this->promoApplied['months'] ?? 1;
        // Since PR-H06 during the free trial "a Pro trial", what the person has now.
        $current = $context->trialEndsAt() !== null ? __(':plan trial', ['plan' => $context->plan()->name]) : $context->plan()->name;
        $lowest = $this->feature !== null ? (app(Entitlements::class)->lowestPlan($this->feature)->name ?? null) : null;
        $workspace = $context->workspace()->name ?? null;

        return [
            'context' => $context,
            'current' => $context->plan(),
            'cards' => $cards,
            'lowerCards' => $lowerCards,
            'title' => $lowerCards !== [] ? __('Change plan') : __('upgrade_context.page_title'),
            'change' => $change,
            // Call Assistant's counts and features on the plan in use and the one chosen (ca_tiers), as the apps' sheet.
            'assistant' => AssistantPlanRows::for($context, $selected),
            'lower' => $lower,
            'noPayment' => $noPayment,
            'waitingLine' => $waiting !== null ? __('Your plan moves to :plan on :date.', ['plan' => $waiting['name'], 'date' => UpgradeFlow::longDay($waiting['starts_at'])]) : null,
            'selected' => $selected,
            'featureLine' => match (true) {
                $this->feature === null => __("You're on :plan.", ['plan' => $current]),
                $lowest !== null => __(":feature is in :plan. You're on :current.", ['feature' => __(Features::name($this->feature)), 'plan' => $lowest, 'current' => $current]),
                default => __(":feature is in a bigger plan. You're on :current.", ['feature' => __(Features::name($this->feature)), 'current' => $current]),
            },
            'workspaceLine' => $context->user->workspaces()->count() > 1
                ? ($workspace !== null ? __('Upgrading :workspace', ['workspace' => $workspace]) : __('Upgrading this workspace'))
                : null,
            'price' => $selected !== null ? UpgradeFlow::price($selected) : null,
            'toPay' => $selected !== null ? UpgradeFlow::price($selected, $percent) : null,
            'percent' => $percent,
            'free' => $percent >= 100,
            'studentLine' => $student > 0 ? __('Student offer: :percent% off :plan', ['percent' => $student, 'plan' => $selected->name]) : null,
            'promoLine' => $this->promoApplied !== null
                ? ($this->promoApplied['plan'] === $this->plan
                    ? trans_choice(':code: :percent% off :plan for 1 month|:code: :percent% off :plan for :count months', $months,
                        ['code' => $this->promoApplied['code'], 'percent' => (string) $this->promoApplied['percent'], 'plan' => $this->promoApplied['plan_name']])
                    : __('This code is for :plan.', ['plan' => $this->promoApplied['plan_name']]))
                : null,
            'promoOk' => $this->promoApplied !== null && $this->promoApplied['plan'] === $this->plan,
            'firstMonths' => $student > 0 ? __('Student price') : trans_choice('for the first month|for the first :count months', $months),
            'backUrl' => EditProfile::settingsUrl('plan'),
        ];
    }

    public function getHeading(): string
    {
        return '';
    }

    private function context(): SettingsContext
    {
        $context = SettingsContext::current();
        abort_if($context === null, 403);

        return $context;
    }
}
