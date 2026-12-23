<?php

declare(strict_types=1);

namespace App\Filament\Auth\Settings;

use App\Exceptions\ApiError;
use App\Filament\Pages\Usage;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\PromoCodes;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\Trials;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Support\Brand;
use App\Support\Formats;
use App\Support\SitePricing;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/**
 * Settings › Plan & usage: the current plan, the request while one is open or just decided, this month's use, what
 * the plan includes (and every feature of every plan), the plans above it, and Payments with the promo code.
 */
trait ManagesPlanPage
{
    /** @return array<string, mixed> */
    public function planData(): array
    {
        $context = $this->context();
        $plan = $context->plan();
        $workspace = $context->workspace();
        $request = $context->latestRequest();
        $open = $context->openRequest();
        $showCard = $request !== null && ($open !== null || UpgradeFlow::showsDecided($request, $context));
        $higher = $context->higherPlans();
        $buyer = $context->flag('buyer');
        $free = $plan->key === Plan::FREE || (float) $plan->price_usd <= 0 && ! $plan->allows('platform_transcription');
        $expires = $workspace?->plan_expires_at;
        $offered = app(Entitlements::class)->offered();

        // Since PR-H06: the free trial, while it runs (the plan is then the trial's, the cards start from the plan paid for).
        $trialEnd = $context->trialEndsAt();
        $paid = $context->paidPlan();
        $cards = [];
        $below = $trialEnd !== null ? $paid : $plan;
        foreach ($higher as $p) {
            $studentPrice = UpgradeFlow::studentPriceText($context->user, $p);
            $cards[] = ['key' => $p->key, 'name' => $p->name, 'price' => $studentPrice ?? UpgradeFlow::priceText($p), 'was' => $studentPrice !== null ? UpgradeFlow::priceText($p) : null, 'everything' => $below->key === Plan::FREE || ! $below->allows('platform_transcription') ? null : $below->name,
                'lines' => UpgradeFlow::highlights($p, $below), 'url' => UpgradeFlow::chooseUrl($p->key)];
            $below = $p;
        }
        $matrixPlans = array_values(array_filter($offered, fn (Plan $p): bool => $p->key !== 'personal'));
        $features = app(Entitlements::class)->features($context->workspaceId(), $context->user->id);
        // Payments only: a move to a lower plan with nothing to pay is no payment (Plan & billing says when it starts).
        $history = UpgradeRequest::query()->forPlans()->where('user_id', $context->user->id)
            ->where(fn ($q) => $q->whereNull('direction')->orWhere('direction', '!=', UpgradeRequest::LOWER)->orWhere('amount_due_pkr', '>', 0))
            ->orderByDesc('created_at')->limit(5)->get();
        $planNames = UpgradeFlow::planNames($history->pluck('plan')->all());
        $trial = app(Entitlements::class)->trialMinutesLeft($context->workspaceId(), $context->user->id);
        $owner = $context->flag('member') && $workspace !== null ? User::query()->find(Entitlements::ownerOf($workspace->id)) : null;
        // A change waiting to start (a lower plan from the day this one ends).
        $waiting = Entitlements::nextPayload($context->workspaceId());

        return [
            'plan' => $plan,
            'free' => $free,
            'trialEnd' => $trialEnd,
            'priceLine' => match (true) {
                $trialEnd !== null => __('Free for :count days. No payment needed.', ['count' => Trials::days()]),
                $free => UpgradeFlow::freeLine($plan),
                default => UpgradeFlow::priceText($plan),
            },
            'untilLine' => match (true) {
                $trialEnd !== null => trans_choice(':count day left, until :date|:count days left, until :date', Trials::daysLeft($trialEnd),
                    ['count' => Trials::daysLeft($trialEnd), 'date' => UpgradeFlow::day($trialEnd)]),
                $free => null,
                default => $expires !== null ? __('Paid until :date', ['date' => UpgradeFlow::day($expires, year: true)]) : __('No end date'),
            },
            'footer' => match (true) {
                $trialEnd !== null && Trials::keptDays($paid) !== null => __('After your trial you are on :plan again. Then recordings older than :days days move to Trash; we email you 3 days before, and anything you keep forever stays. There is nothing to cancel.', ['plan' => $paid->name, 'days' => Trials::keptDays($paid)]),
                $trialEnd !== null => __('After your trial you are on :plan again. Your recordings stay. There is nothing to cancel.', ['plan' => $paid->name]),
                // Not while a change waits: the plan moves then (the line above says so), and Cancel this change is there.
                ! $free && $expires !== null && $waiting === null => __('Your plan stops on :date. There is nothing to cancel.', ['date' => UpgradeFlow::longDay($expires)]),
                default => null,
            },
            'trial' => $trial > 0 ? __(':minutes trial minutes left', ['minutes' => number_format($trial)]) : null,
            'managed' => $owner !== null ? __(':workspace is on :plan. Managed by :owner.', ['workspace' => $workspace->name, 'plan' => $plan->name, 'owner' => $owner->name]) : null,
            'buyer' => $buyer && ! $context->flag('member'),
            // Since 2.0.0-ap a plan change waiting to start counts as open: no Upgrade, Choose or promo code until it
            // starts or is cancelled (it shows with its Cancel instead).
            'open' => $open !== null || $context->waitingChange() !== null,
            'next' => $higher[0] ?? null,
            'top' => $higher === [],
            'upgradeUrl' => UpgradeFlow::chooseUrl($higher[0]->key ?? null),
            // Since 2.0.0-ap: Change plan, to a plan below this one (the nearest chosen), and the change waiting to start.
            'changeUrl' => $context->flag('can_change_plan') ? UpgradeFlow::chooseUrl(($lowerPlans = $context->lowerPlans()) !== [] ? $lowerPlans[array_key_last($lowerPlans)]->key : null) : null,
            'cancelChange' => $context->flag('can_cancel_change'),
            'nextLine' => $waiting !== null
                ? __('Your plan moves to :plan on :date.', ['plan' => $waiting['name'], 'date' => UpgradeFlow::longDay($waiting['starts_at'])]) : null,
            'request' => $showCard ? UpgradeFlow::card($request) : null,
            'requestUrl' => $request !== null ? UpgradeFlow::statusUrl($request) : null,
            'meters' => UpgradeFlow::meters($context),
            'resetsFooter' => ($context->plan()->limit('monthly_minutes') ?? 1) > 0 ? __("Minutes reset on the 1st of each month. Unused minutes don't carry over.") : null,
            'included' => $this->included($plan),
            'usageUrl' => $buyer && Usage::canAccess() ? Usage::getUrl(panel: 'app') : null,
            'cards' => $context->flag('member') ? [] : $cards,
            'matrixPlans' => array_map(fn (Plan $p): array => ['key' => $p->key, 'name' => $p->name, 'yours' => $p->is($plan),
                'features' => array_values(array_filter(Features::keys(), fn (string $f): bool => $p->allows($f))), 'plan' => $p], $matrixPlans),
            // Each name translated before the brand goes in, as its key has it ("Transcription on {brand}").
            'features' => array_map(fn (string $key): array => ['key' => $key, 'name' => Brand::fill(__(Features::ALL[$key]['name'])), 'has' => (bool) ($features[$key] ?? false)], Features::keys()),
            // Since V23-15 (contract 2.0.0-aw): Call Assistant's counts and tiers in the matrix, for the people ca_tiers is
            // on for; none (the matrix as before) for everyone else.
            'assistRows' => app(InterfaceFlags::class)->active(InterfaceFlags::CA_TIERS, $context->user, $context->workspaceId() ?: null)
                ? SitePricing::callAssistantRows($matrixPlans) : [],
            'student' => $context->flag('student_offer') ? $this->studentData($context->user) : null,
            // Since V23-15: the super admin's "View Call Assistant as", to test a plan's models, counts and minutes.
            'viewAs' => $context->user->is_super_admin
                ? ['current' => app(AssistPlans::class)->viewAs($context->user->id), 'choices' => AssistPlans::viewAsChoices()] : null,
            'history' => $history->map(fn (UpgradeRequest $r): array => [
                'id' => $r->id, 'title' => __(':plan, 1 month', ['plan' => $planNames[(string) $r->plan] ?? UpgradeFlow::planName(null)]), 'value' => UpgradeFlow::amount($r),
                'line' => match (UpgradeFlow::stage($r)) {
                    'approved' => __('Approved on :date', ['date' => UpgradeFlow::day($r->decided_at ?? $r->created_at, year: true)]),
                    'declined' => __('Not approved on :date', ['date' => UpgradeFlow::day($r->decided_at ?? $r->created_at, year: true)]),
                    'cancelled' => __('Cancelled on :date', ['date' => UpgradeFlow::day($r->decided_at ?? $r->created_at, year: true)]),
                    'in_review' => __('In review since :date', ['date' => UpgradeFlow::day(UpgradeFlow::payment($r)['paid_at'] ?? $r->created_at)]),
                    'needs_receipt' => __('Needs a new receipt'),
                    default => __('Waiting for payment since :date', ['date' => UpgradeFlow::day($r->created_at)]),
                },
                'url' => UpgradeFlow::statusUrl($r),
            ])->all(),
        ];
    }

    /**
     * Since V23-15, Settings › Plan › View Call Assistant as (the super admin only): [$planKey], a plan on offer, or
     * '' for everything with no limits. Their usage is still recorded. True once saved.
     */
    public function viewAssistAs(string $planKey): bool
    {
        $user = $this->context()->user;
        if (! $user->is_super_admin || ($planKey !== '' && ! array_key_exists($planKey, AssistPlans::viewAsChoices()))) {
            return false;
        }
        app(AssistPlans::class)->setViewAs($user, $planKey === '' ? null : $planKey);

        return true;
    }

    /**
     * Since PR-H06, Settings › Plan & billing › Student offer: what to show for [$user]'s university email. A running
     * offer keeps its row (and Remove) while a new link waits; the waiting link shows under it.
     *
     * @return array{status: string, title: string, sub: string, value: string|null, active: bool, waiting: string|null}
     */
    private function studentData(User $user): array
    {
        $percent = StudentOffer::percent();
        $plan = (string) StudentOffer::plan()?->name;
        $status = StudentOffer::status($user);
        $waiting = $status === 'pending' ? __('We sent a link to :email. Open it within :hours hours.', ['email' => (string) $user->student_pending_email, 'hours' => StudentOffer::LINK_HOURS]) : null;
        if (StudentOffer::active($user)) {
            return ['status' => 'active', 'title' => __('Student offer'), 'value' => __(':percent% off :plan', ['percent' => $percent, 'plan' => $plan]),
                'sub' => __(':email · until :date', ['email' => (string) $user->student_email, 'date' => UpgradeFlow::day(StudentOffer::until($user), year: true)]),
                'active' => true, 'waiting' => $waiting];
        }

        return match ($status) {
            'pending' => ['status' => $status, 'title' => __('Check your university email'), 'value' => null, 'sub' => (string) $waiting, 'active' => false, 'waiting' => null],
            'expired' => ['status' => $status, 'title' => __('Student offer ended'), 'value' => __('Confirm again'),
                'sub' => __('Confirm your university email again to keep :percent% off :plan.', ['percent' => $percent, 'plan' => $plan]), 'active' => false, 'waiting' => null],
            default => ['status' => $status, 'title' => __('Student? Get :percent% off :plan', ['percent' => $percent, 'plan' => $plan]), 'value' => __('Add'),
                'sub' => __('Add your university email to get the student price.'), 'active' => false, 'waiting' => null],
        };
    }

    /** Since PR-H06: Student offer › Add (or Send again): the university email, then the link goes there. */
    public function studentOfferAction(): Action
    {
        return Action::make('studentOffer')->label(__('University email'))
            ->modalHeading(__('Student price'))->modalWidth('sm')
            ->modalDescription(fn (): string => __('We send a link to your university email. Open it and you get :percent% off :plan.', ['percent' => StudentOffer::percent(), 'plan' => (string) StudentOffer::plan()?->name]))
            ->fillForm(fn (): array => ['email' => $this->account()->student_pending_email ?? ''])
            ->schema([TextInput::make('email')->label(__('University email'))->email()->required()->maxLength(255)->autocomplete('email')
                ->placeholder('name@university.edu.pk')->helperText(__('Addresses ending in .edu, .edu.pk, .ac.uk and similar work.'))])
            ->modalSubmitActionLabel(__('Send link'))
            ->action(function (array $data): void {
                abort_unless($this->context()->flag('student_offer'), 403);
                try {
                    app(StudentOffer::class)->send($this->account(), (string) ($data['email'] ?? ''));
                } catch (ApiError $e) {
                    throw ValidationException::withMessages(['mountedActions.0.data.email' => match ($e->apiCode()) {
                        'not_university_email' => __('Use your university email, for example name@university.edu.pk.'),
                        'student_email_in_use' => __('This university email is used by another account.'),
                        default => __('Too many tries. Please try again later.'),
                    }]);
                }
                SettingsContext::forget();
                Notification::make()->title(__('Link sent. Check your university email.'))->success()->send();
            });
    }

    /** Since PR-H06: Student offer › Remove (the offer, or the link waiting). */
    public function removeStudentOfferAction(): Action
    {
        return Action::make('removeStudentOffer')->label(__('Remove'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(__('Remove the student offer?'))
            ->modalDescription(__('Plans you already asked for keep their price. You can add your university email again later.'))
            ->modalCancelActionLabel(__('Keep it'))->modalSubmitActionLabel(__('Remove'))
            ->action(function (): void {
                app(StudentOffer::class)->remove($this->account());
                SettingsContext::forget();
                Notification::make()->title(__('Student offer removed'))->success()->send();
            });
    }

    /** @return list<array{title: string, value: string}> what the plan includes, as facts */
    private function included(Plan $plan): array
    {
        $retention = $plan->limit('retention_days');
        $file = $plan->limit('max_file_minutes');
        $uploads = $plan->limit('uploads_per_day');
        $seats = $plan->limit('seats');

        return [
            ['title' => __('settings_context.recordings_kept'), 'value' => $retention === null ? __('Until you delete them') : Formats::days((int) $retention)],
            ['title' => __('Longest recording'), 'value' => $file === null ? __('No limit') : Formats::fileLength((int) $file)],
            ['title' => __('Uploads a day'), 'value' => $uploads === null ? __('No limit') : __('Up to :count', ['count' => number_format((int) $uploads)])],
            ['title' => __('Team members'), 'value' => $seats === null ? __('No limit') : ((int) $seats <= 1 ? __('Just you') : __('Up to :count people', ['count' => number_format((int) $seats)]))],
        ];
    }

    /** Payments › Promo code: one field; a good code opens the upgrade on its plan with the code applied. */
    public function promoCodeAction(): Action
    {
        return Action::make('promoCode')->label(__('Promo code'))
            ->modalHeading(__('Promo code'))->modalWidth('sm')
            ->schema([TextInput::make('code')->label(__('Code'))->required()->minLength(6)->maxLength(24)->autocomplete('off')
                ->extraInputAttributes(['style' => 'text-transform: uppercase', 'autocapitalize' => 'characters', 'spellcheck' => 'false'])])
            ->modalSubmitActionLabel(__('Apply'))
            ->action(function (array $data, Action $action): void {
                $code = strtoupper(trim((string) ($data['code'] ?? '')));
                try {
                    $answer = app(PromoCodes::class)->checkThrottled($this->account(), $code, null, request()->ip());
                } catch (ApiError $e) {
                    throw ValidationException::withMessages(['mountedActions.0.data.code' => self::promoError($e)]);
                }
                $this->redirect(UpgradeFlow::chooseUrl($answer['plan'], promo: $answer['code']));
            });
    }

    public static function promoError(ApiError $e): string
    {
        return match ($e->apiCode()) {
            'promo_other_plan' => self::otherPlanError($e),
            'rate_limited' => __('Too many tries. Please try again in a minute.'),
            default => __("We don't know this code. Check the spelling."),
        };
    }

    /** PromoCodes::otherPlan's "This code is for {plan}." in the console's language: the plan by the key it carries. */
    private static function otherPlanError(ApiError $e): string
    {
        $key = $e->extra()['plan'] ?? null;
        $name = is_string($key) ? Plan::query()->where('key', $key)->value('name') : null;

        return is_string($name) ? __('This code is for :plan.', ['plan' => $name]) : $e->getMessage();
    }

    /** The request card's Dismiss (an approved or declined request). */
    public function dismissRequest(): void
    {
        $request = $this->context()->latestRequest();
        if ($request === null) {
            return;
        }
        $user = $this->account();
        $preferences = is_array($user->console_preferences) ? $user->console_preferences : [];
        $dismissed = is_array($preferences['dismissed_requests'] ?? null) ? $preferences['dismissed_requests'] : [];
        $preferences['dismissed_requests'] = array_values(array_unique([...array_slice($dismissed, -19), $request->id]));
        $user->forceFill(['console_preferences' => $preferences])->save();
        SettingsContext::forget();
    }

    /** Cancel request, from the request card while it waits for the payment. */
    public function cancelRequestAction(): Action
    {
        return Action::make('cancelRequest')->label(__('Cancel request'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(__('Cancel this request?'))
            ->modalDescription(__("If you've already paid, add your receipt instead. Cancelling doesn't refund a payment."))
            ->modalCancelActionLabel(__('Keep request'))->modalSubmitActionLabel(__('Cancel request'))
            ->action(function (): void {
                $request = $this->context()->openRequest();
                if ($request === null) {
                    return;
                }
                try {
                    app(PaymentProofs::class)->cancel($request, $this->account());
                } catch (ApiError $e) {
                    Notification::make()->title($e->apiCode() === 'request_decided' ? __('This request has already been decided.') : __("Couldn't reach :brand. Try again.", ['brand' => Brand::name()]))->danger()->send();

                    throw new Halt;
                }
                SettingsContext::forget();
                Notification::make()->title(__('Request cancelled'))->success()->send();
            });
    }

    /** Since 2.0.0-ap: the owner or an admin cancels the plan change waiting to start; the workspace keeps its plan. */
    public function cancelPlanChangeAction(): Action
    {
        return Action::make('cancelPlanChange')->label(__('Cancel this change'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(fn (): string => __('Stay on :plan?', ['plan' => $this->context()->plan()->name]))
            ->modalDescription(__('The change is cancelled and nothing else changes. If you paid for it, write to us and we will refund it.'))
            ->modalCancelActionLabel(__('Keep the change'))->modalSubmitActionLabel(__('Cancel this change'))
            ->action(function (): void {
                $context = $this->context();
                try {
                    app(UpgradeRequests::class)->cancelWaiting($context->workspaceId(), $context->user);
                } catch (ApiError $e) {
                    Notification::make()->title(match ($e->apiCode()) {
                        'not_allowed' => __('Only the owner or an admin can change this workspace\'s plan.'),
                        'plan_change_started' => __('This change has started already.'),
                        default => __('No plan change is waiting.'),
                    })->danger()->send();

                    throw new Halt;
                }
                SettingsContext::forget();
                Notification::make()->title(__('Change cancelled'))->success()->send();
            });
    }
}
