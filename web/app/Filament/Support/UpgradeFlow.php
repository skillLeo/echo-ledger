<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Pages\Upgrade\PayForPlan;
use App\Filament\Pages\Upgrade\RequestStatus;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\PromoCodes;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAddons;
use App\Support\AssistName;
use App\Support\Formats;
use App\Support\SitePricing;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * The upgrade flow of the console (since v1.7, docs/API.md "Payment receipts"): Plan & usage, then Upgrade (choose a
 * plan, a promo code, a note), Pay for {Pro} (the bank details, the amount, the reference), Send receipt (up to 3
 * screenshots or PDFs and the transaction ID) and the request's status. Its copy and each stage's card live here,
 * so Settings, the pages of the flow and the avatar menu say the same thing.
 */
final class UpgradeFlow
{
    /** A paid feature as one short line on a plan card (the English key; shown through the translator). */
    public const HIGHLIGHTS = [
        'views' => 'Roman Urdu, English and Urdu side by side',
        'double_check' => 'A second check on words that were unclear',
        'screen_moments' => 'Screenshots of shared screens, placed in the transcript',
        'connector' => 'Ask your AI assistant about your recordings',
        'premium_engines' => 'More accurate transcription for difficult audio',
        'live_translate' => 'Live Translate for games and videos',
        'ai_notes' => 'AI notes for projects',
    ];

    /** The stages of a request still open. */
    public const OPEN = ['awaiting_payment', 'in_review', 'needs_receipt'];

    /** How long a decided request stays on Plan & usage. */
    public const SHOW_APPROVED_DAYS = 7;

    public const SHOW_DECLINED_DAYS = 14;

    public static function stage(UpgradeRequest $request): string
    {
        return $request->stage();
    }

    public static function isOpen(UpgradeRequest $request): bool
    {
        return in_array(self::stage($request), self::OPEN, true);
    }

    /** @return array<string, mixed> the request as the API answers it */
    public static function payload(UpgradeRequest $request): array
    {
        return app(UpgradeRequests::class)->payload($request);
    }

    /** @return array<string, mixed> the payment part of the request (bank details, receipts), or empty */
    public static function payment(UpgradeRequest $request): array
    {
        $payment = self::payload($request)['payment'] ?? [];

        return is_array($payment) ? $payment : [];
    }

    public static function planName(?string $key): string
    {
        if ($key === null || $key === '') {
            return __('a plan');
        }

        return self::planNames([$key])[$key];
    }

    /**
     * What the request is for, in the console's language: the plan's name, or since STO-D "+5 GB storage" for a storage
     * add-on.
     */
    public static function requestName(UpgradeRequest $request): string
    {
        return $request->isStorage() ? __(':size storage', ['size' => self::addonSize($request)]) : self::planName($request->plan);
    }

    /** A storage request's size, "+5 GB". */
    public static function addonSize(UpgradeRequest $request): string
    {
        return StorageAddons::size($request->addonBytes());
    }

    /**
     * The names of several plans in one query (a list of requests), each as planName() gives it.
     *
     * @param  list<string|null>  $keys
     * @return array<string, string> key => name, for the keys that are not empty
     */
    public static function planNames(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, fn (?string $key): bool => $key !== null && $key !== '')));
        $names = $keys === [] ? [] : Plan::query()->whereIn('key', $keys)->pluck('name', 'key')->all();
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = (string) ($names[$key] ?? ucfirst($key));
        }

        return $out;
    }

    /** The amount to pay, "Rs 2,999". */
    public static function amount(UpgradeRequest $request): string
    {
        $payload = self::payload($request);
        if (is_int($payload['amount_due_pkr'] ?? null)) {
            return Formats::rupees($payload['amount_due_pkr']);
        }

        return trim(str_replace([' a month', ' / month', ' a year', ' / year'], '', (string) ($payload['amount_due'] ?? '')));
    }

    /** The amount as digits only, for the copy button ("2999"). */
    public static function amountDigits(UpgradeRequest $request): string
    {
        $payload = self::payload($request);

        return is_int($payload['amount_due_pkr'] ?? null) ? (string) $payload['amount_due_pkr'] : (string) preg_replace('/\D+/', '', self::amount($request));
    }

    public static function reference(UpgradeRequest $request): ?string
    {
        $code = self::payload($request)['reference_code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    public static function chooseUrl(?string $plan = null, ?string $feature = null, ?string $promo = null): string
    {
        return ChoosePlan::getUrl(array_filter(['plan' => $plan, 'feature' => $feature, 'promo' => $promo]), panel: 'app');
    }

    public static function statusUrl(UpgradeRequest|string $request): string
    {
        return RequestStatus::getUrl(['request' => $request instanceof UpgradeRequest ? $request->id : $request], panel: 'app');
    }

    public static function payUrl(UpgradeRequest|string $request): string
    {
        return PayForPlan::getUrl(['request' => $request instanceof UpgradeRequest ? $request->id : $request], panel: 'app');
    }

    public static function receiptUrl(UpgradeRequest|string $request): string
    {
        return SendReceipt::getUrl(['request' => $request instanceof UpgradeRequest ? $request->id : $request], panel: 'app');
    }

    /** Where Upgrade goes: the flow, or the request still open. */
    public static function entryUrl(?SettingsContext $context, ?string $plan = null, ?string $feature = null): string
    {
        $open = $context?->openRequest();

        return $open !== null ? self::statusUrl($open) : self::chooseUrl($plan, $feature);
    }

    /** Whether a decided request still shows on Plan & usage (approved 7 days, declined 14, until dismissed). */
    public static function showsDecided(UpgradeRequest $request, ?SettingsContext $context = null): bool
    {
        $stage = self::stage($request);
        $decided = $request->decided_at ?? $request->created_at;
        if (self::dismissed($request, $context)) {
            return false;
        }

        return match ($stage) {
            'approved' => $decided->greaterThan(now()->subDays(self::SHOW_APPROVED_DAYS)),
            'declined' => $decided->greaterThan(now()->subDays(self::SHOW_DECLINED_DAYS)),
            default => false,
        };
    }

    public static function dismissed(UpgradeRequest $request, ?SettingsContext $context = null): bool
    {
        $user = $context !== null ? $context->user : $request->user;
        $dismissed = is_array($user->console_preferences) ? ($user->console_preferences['dismissed_requests'] ?? []) : [];

        return is_array($dismissed) && in_array($request->id, $dismissed, true);
    }

    /**
     * The request card (Plan & usage, the request's page): title, stage tag, body lines and its actions. The words are
     * in the console's language; an action's label stays the English key (pages tell the actions apart by it) and is
     * shown through the translator.
     *
     * @return array{stage: string, title: string, tag: string, tone: string, body: list<string>, primary: array{label: string, url: string}|null, secondary: array{label: string, url?: string, action?: string, danger?: bool}|null}
     */
    public static function card(UpgradeRequest $request): array
    {
        $stage = self::stage($request);
        $payload = self::payload($request);
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
        $plan = (string) ($payload['plan_name'] ?? self::requestName($request));
        $reference = self::reference($request);
        $reply = is_string($payload['reply'] ?? null) && trim((string) $payload['reply']) !== '' ? trim((string) $payload['reply']) : null;

        return match ($stage) {
            'in_review' => ['stage' => $stage, 'title' => __('Checking your payment'), 'tag' => __('In review'), 'tone' => 'neutral',
                'body' => array_filter([
                    ($paid = $payment['paid_at'] ?? null) !== null ? __('We got your receipt on :date at :time.', ['date' => self::day((string) $paid), 'time' => self::clock((string) $paid)]) : __('We got your receipt.'),
                    is_string($payment['review_hours'] ?? null) ? (string) $payment['review_hours'] : null,
                ]),
                'primary' => ['label' => 'View request', 'url' => self::statusUrl($request)], 'secondary' => null],
            'needs_receipt' => ['stage' => $stage, 'title' => __('We need another receipt'), 'tag' => __('Action needed'), 'tone' => 'warning',
                'body' => array_values(array_filter([
                    is_array($payment['proof_request'] ?? null) ? (string) ($payment['proof_request']['note'] ?? '') : null,
                    __("Your request is still open. You don't need to pay again."),
                ])),
                'primary' => ['label' => 'Add receipt', 'url' => self::receiptUrl($request)], 'secondary' => ['label' => 'Payment details', 'url' => self::payUrl($request)]],
            'declined' => ['stage' => $stage, 'title' => __("We couldn't confirm your payment"), 'tag' => __('Not approved'), 'tone' => 'neutral',
                'body' => array_values(array_filter([$reply, __("If you've paid, reply to our email with your transaction ID and we'll look again.")])),
                'primary' => ['label' => 'Request again', 'url' => $request->isStorage() ? StorageAddons::packsUrl() : self::chooseUrl($request->plan)], 'secondary' => ['label' => 'Dismiss', 'action' => 'dismissRequest']],
            'approved' => ['stage' => $stage, 'title' => match (true) {
                $request->isStorage() => __(':size storage added', ['size' => self::addonSize($request)]),
                // Since 2.0.0-ap: a lower plan approved while the paid one runs starts when it ends.
                UpgradeRequests::waitsToStart($request) => __('You move to :plan on :date', ['plan' => $plan, 'date' => self::longDay($request->starts_at)]),
                default => __("You're on :plan", ['plan' => $plan]),
            }, 'tag' => __('Approved'), 'tone' => 'success',
                'body' => [self::approvedLine($request, $plan)],
                'primary' => null, 'secondary' => ['label' => 'Dismiss', 'action' => 'dismissRequest']],
            // Since 2.0.0-ap: a plan change approved to start later, then cancelled (by the workspace or by our team).
            'cancelled' => $request->starts_at !== null && $request->started_at === null && $request->approved_plan !== null
                ? ['stage' => $stage, 'title' => __('Your move to :plan is cancelled', ['plan' => $plan]), 'tag' => __('upgrade_context.tag_cancelled'), 'tone' => 'neutral',
                    'body' => [match (true) {
                        $request->reply === UpgradeRequests::TEAM_CHANGED => __(UpgradeRequests::TEAM_CHANGED),
                        $request->decided_by !== null && filled($request->reply) => (string) $request->reply,
                        default => __('You stay on your plan. Nothing is deleted.'),
                    }], 'primary' => null, 'secondary' => null]
                : ['stage' => $stage, 'title' => __('You cancelled your :plan request', ['plan' => $plan]), 'tag' => __('upgrade_context.tag_cancelled'), 'tone' => 'neutral',
                    'body' => [__('You can start again any time.')], 'primary' => null, 'secondary' => null],
            default => ['stage' => 'awaiting_payment', 'title' => __(':plan requested', ['plan' => $plan]), 'tag' => __('Waiting for payment'), 'tone' => 'neutral',
                'body' => [$reference !== null
                    ? __('Send :amount to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt. Reference :reference.', ['amount' => self::amount($request), 'reference' => $reference])
                    : __('Send :amount to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt.', ['amount' => self::amount($request)])],
                'primary' => ['label' => 'Payment details', 'url' => self::payUrl($request)], 'secondary' => ['label' => 'Cancel request', 'action' => 'cancelRequest', 'danger' => true]],
        };
    }

    /**
     * A day as Formats::shortDate writes it, in the console's language: "17 Nov" (this year) or "17 Nov 2026", in Urdu
     * "17 نومبر" or "17 نومبر 2026". English is Formats' own format, byte for byte.
     */
    public static function day(DateTimeInterface|string|null $at, bool $year = false): string
    {
        $date = Formats::local($at);
        if ($date === null) {
            return '';
        }
        $withYear = $year || $date->year !== Formats::local(now())?->year;

        return ConsoleDates::format($date, $withYear ? 'j M Y' : 'j M', $withYear ? 'j F Y' : 'j F');
    }

    /** A day as Formats::longDate writes it ("9 December 2026"), in Urdu "9 دسمبر 2026". */
    public static function longDay(DateTimeInterface|string|null $at): string
    {
        $date = Formats::local($at);

        return $date !== null ? ConsoleDates::format($date, 'j F Y', 'j F Y') : '';
    }

    /** A time as Formats::time writes it ("3:42 PM" or "15:42", as the person chose), in Urdu "3:42 شام". */
    public static function clock(DateTimeInterface|string|null $at): string
    {
        $date = Formats::local($at);
        if ($date === null || ! ConsoleDates::urdu()) {
            return Formats::time($at);
        }

        return ConsoleDates::time($date, Shell::timeFormat());
    }

    public static function approvedLine(UpgradeRequest $request, string $plan): string
    {
        if (UpgradeRequests::waitsToStart($request)) {
            return __('Your plan stays as it is until then. Nothing is deleted.');
        }

        return $request->approved_until !== null
            ? __('Thank you. :plan is on until :date.', ['plan' => $plan, 'date' => self::longDay($request->approved_until)])
            : __('Thank you. :plan is on.', ['plan' => $plan]);
    }

    /**
     * The request's steps: Requested, Receipt sent, (New receipt asked for), Checked by our team, {Pro} on; a
     * declined or cancelled request ends with one final step.
     *
     * @return list<array{label: string, state: string, at: string|null, note: string|null}>
     */
    public static function timeline(UpgradeRequest $request): array
    {
        $payload = self::payload($request);
        $stage = self::stage($request);
        $plan = (string) ($payload['plan_name'] ?? self::requestName($request));
        $times = [];
        foreach ((array) ($payload['timeline'] ?? []) as $step) {
            if (is_array($step) && is_string($step['step'] ?? null)) {
                $times[$step['step']] = $step['at'] ?? null;
            }
        }
        $times['requested'] ??= $request->created_at->toAtomString();
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
        $times['receipt_sent'] ??= $payment['paid_at'] ?? null;
        $when = fn (?string $at): ?string => $at !== null ? __(':date, :time', ['date' => self::day($at), 'time' => self::clock($at)]) : null;

        $steps = [['label' => __('Requested'), 'state' => 'done', 'at' => $when($times['requested']), 'note' => null]];
        $sent = $times['receipt_sent'] !== null;
        $steps[] = ['label' => __('Receipt sent'), 'state' => $sent ? 'done' : ($stage === 'awaiting_payment' ? 'current' : 'upcoming'), 'at' => $sent ? $when((string) $times['receipt_sent']) : null, 'note' => null];
        if (isset($times['receipt_requested'])) {
            $note = is_array($payment['proof_request'] ?? null) ? (string) ($payment['proof_request']['note'] ?? '') : null;
            $steps[] = ['label' => __('New receipt asked for'), 'state' => $stage === 'needs_receipt' ? 'current' : 'done', 'at' => $when((string) $times['receipt_requested']), 'note' => $note !== '' ? $note : null];
        }
        $decided = $request->decided_at?->toAtomString() ?? ($times['decided'] ?? null);

        return match ($stage) {
            'declined' => [...$steps, ['label' => __('upgrade_context.step_not_approved'), 'state' => 'done', 'at' => $when($decided), 'note' => null]],
            'cancelled' => [...$steps, ['label' => __('Cancelled by you'), 'state' => 'done', 'at' => $when($times['cancelled'] ?? $decided), 'note' => null]],
            'approved' => [...$steps,
                ['label' => __('Checked by our team'), 'state' => 'done', 'at' => $when($decided), 'note' => null],
                UpgradeRequests::waitsToStart($request)
                    ? ['label' => __(':plan on', ['plan' => $plan]), 'state' => 'upcoming', 'at' => self::day($request->starts_at, year: true), 'note' => null]
                    : ['label' => __(':plan on', ['plan' => $plan]), 'state' => 'done', 'at' => $request->approved_until !== null ? __('until :date', ['date' => self::day($request->approved_until, year: true)]) : null, 'note' => null]],
            default => [...$steps,
                ['label' => __('Checked by our team'), 'state' => $stage === 'in_review' ? 'current' : 'upcoming', 'at' => null, 'note' => null],
                ['label' => __(':plan on', ['plan' => $plan]), 'state' => 'upcoming', 'at' => null, 'note' => null]],
        };
    }

    /**
     * The state row under the profile card (one, the most urgent), or null.
     *
     * @return array{icon: string, tone: string, text: string, url: string, dismiss: string|null, action: array{label: string, url: string}|null}|null
     */
    public static function stateRow(SettingsContext $context): ?array
    {
        $user = $context->user;
        if ($user->deletes_at !== null) {
            return ['icon' => 'heroicon-o-exclamation-triangle', 'tone' => 'warning', 'text' => __('Your account will be deleted on :date.', ['date' => self::day($user->deletes_at)]),
                'url' => EditProfile::settingsUrl('privacy', 'privacy.cancel_deletion'), 'dismiss' => null, 'action' => ['label' => __('Cancel deletion'), 'url' => EditProfile::settingsUrl('privacy', 'privacy.cancel_deletion')]];
        }
        $request = $context->latestRequest();
        $stage = $request !== null ? self::stage($request) : null;
        $plan = $request !== null ? self::planName($request->plan) : '';
        $row = match (true) {
            $request === null => null,
            $stage === 'needs_receipt' => ['icon' => 'heroicon-o-exclamation-circle', 'tone' => 'warning', 'text' => __('We need another receipt for :plan', ['plan' => $plan]), 'url' => self::statusUrl($request), 'dismiss' => null],
            $stage === 'declined' && self::showsDecided($request, $context) => ['icon' => 'heroicon-o-information-circle', 'tone' => 'muted', 'text' => __("Your :plan request wasn't approved", ['plan' => $plan]), 'url' => self::statusUrl($request), 'dismiss' => $request->id],
            $stage === 'awaiting_payment' => ['icon' => 'heroicon-o-clock', 'tone' => 'muted', 'text' => __(':plan requested. Waiting for your payment', ['plan' => $plan]), 'url' => self::payUrl($request), 'dismiss' => null],
            $stage === 'in_review' => ['icon' => 'heroicon-o-clock', 'tone' => 'muted', 'text' => __('Checking your payment for :plan', ['plan' => $plan]), 'url' => self::statusUrl($request), 'dismiss' => null],
            default => null,
        };
        if ($row !== null) {
            return [...$row, 'action' => null];
        }
        $expires = $context->workspace()?->plan_expires_at;
        $current = $context->plan();
        if ($expires !== null && $current->key !== Plan::FREE && $expires->isFuture() && $expires->lessThanOrEqualTo(now()->addDays(7))) {
            return ['icon' => 'heroicon-o-calendar', 'tone' => 'warning', 'text' => __(':plan ends on :date.', ['plan' => $current->name, 'date' => self::day($expires)]), 'url' => EditProfile::settingsUrl('plan'), 'dismiss' => null, 'action' => null];
        }
        if ($request !== null && $stage === 'approved' && self::showsDecided($request, $context)) {
            $on = self::planName($request->approved_plan ?? $request->plan);
            $text = $request->approved_until !== null
                ? __("You're on :plan until :date", ['plan' => $on, 'date' => self::day($request->approved_until, year: true)])
                : __("You're on :plan", ['plan' => $on]);

            return ['icon' => 'heroicon-o-check-circle', 'tone' => 'success', 'text' => $text,
                'url' => EditProfile::settingsUrl('plan'), 'dismiss' => $request->id, 'action' => null];
        }
        if ($context->flag('needs_key')) {
            return ['icon' => 'heroicon-o-key', 'tone' => 'muted', 'text' => __('Set up free transcription (2 minutes)'), 'url' => EditProfile::settingsUrl('transcription-key'), 'dismiss' => null, 'action' => null];
        }

        return null;
    }

    /**
     * "This month", the one place Settings shows the month's use (under Plan & billing; the Overview shows part of it):
     * the minutes (a meter on a plan with minutes; the person's own key on Free), Call Assistant's time, Screen help's
     * looks, storage, devices, team members (when the plan has seats) and uploads a day (from 80 %).
     *
     * @return list<array{id: string, title: string, value: string, percent: int|null, tone: string, line: string|null, link: array{label: string, url: string}|null, after: string|null, label: string}>
     */
    public static function meters(SettingsContext $context): array
    {
        $payload = app(Entitlements::class)->payload($context->user, $context->workspaceId());
        $limits = (array) $payload['limits'];
        $open = $context->hasOpenRequest();
        $buyer = $context->flag('buyer') && ! $open && $context->higherPlans() !== [];
        $upgradeUrl = self::chooseUrl();
        $minutes = (array) ($limits['monthly_minutes'] ?? []);
        $resets = self::resetsAt($minutes['resets_at'] ?? null);
        $out = [];

        $limit = $minutes['limit'] ?? null;
        if ($limit === 0 || $limit === 0.0) {
            $key = $context->flag('key');
            $out[] = ['id' => 'plan.usage.minutes', 'title' => 'Transcription', 'value' => __('Your Groq key'), 'percent' => null, 'tone' => 'neutral',
                'line' => $key ? __('Key added') : __('Not added.'), 'link' => $key ? null : ['label' => __('Add key'), 'url' => EditProfile::settingsUrl('transcription-key')], 'after' => null,
                'label' => $key ? __('Transcription, with your own Groq key, key added') : __('Transcription, with your own Groq key, not added')];
        } else {
            $used = (int) ($minutes['used'] ?? 0);
            $meter = self::meter($used, $limit === null ? null : (int) $limit);
            // What is left, as the Call Assistant and Screen help rows under it count (BW-59); the bar still fills as they
            // are used. In the console's language: "370 of 600 min left" · "600 میں سے 370 منٹ باقی"; "Resets 1 Dec" · "1 دسمبر کو
            // دوبارہ شروع ہوگا". Without a limit, the minutes used.
            $value = $limit === null ? __(':n min', ['n' => number_format($used)])
                : __(':left of :limit min left', ['left' => number_format(max(0, (int) $limit - $used)), 'limit' => number_format((int) $limit)]);
            // "1 Dec" · "1 دسمبر"; the screen readers' "1 December" · "1 دسمبر".
            $day = ConsoleDates::format($resets, 'j M', 'j F');
            $near = $meter['percent'] !== null && $meter['percent'] >= 80 && $meter['percent'] < 100;
            $line = match (true) {
                $meter['percent'] !== null && $meter['percent'] >= 100 => $context->flag('key') && $context->flag('key_after_minutes')
                    ? __('Your own Groq key is used until :date.', ['date' => $day]) : __('Transcription is paused until :date.', ['date' => $day]),
                $near => $buyer ? __("You've used :percent% of your minutes.", ['percent' => $meter['percent']])
                    : __("You've used :percent% of your minutes. They reset on :date.", ['percent' => $meter['percent'], 'date' => $day]),
                default => __('Resets :date', ['date' => $day]),
            };
            $out[] = ['id' => 'plan.usage.minutes', 'title' => 'Transcription', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
                'line' => $line, 'link' => $near && $buyer ? ['label' => __('Upgrade'), 'url' => $upgradeUrl] : null, 'after' => $near && $buyer ? ' '.__('or wait until :date.', ['date' => $day]) : null,
                'label' => __($limit === null ? 'Transcription, :value used, resets :date' : 'Transcription, :value, resets :date', ['value' => $value, 'date' => ConsoleDates::format($resets, 'j F', 'j F')])];
        }

        $assist = self::assistMeter($context, $buyer, $upgradeUrl);
        if ($assist !== null) {
            $out[] = $assist;
        }
        $looks = self::screenHelpMeter($context, $buyer, $upgradeUrl);
        if ($looks !== null) {
            $out[] = $looks;
        }

        // The person's storage as Settings › Storage and its panel line say it (StorageAccount: the counter uploads are
        // checked against, of the plan, bonus and add-ons), so Settings has one number for it.
        $account = app(StorageAccount::class);
        $used = $account->usedBytes($context->user->id);
        $total = $account->totalBytes($context->user->id);
        $meter = self::meter($used, $total);
        $value = self::ofLimit(Formats::size($used), $total !== null ? Formats::size($total) : null);
        $out[] = ['id' => 'plan.usage.storage', 'title' => 'Storage', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
            'line' => $meter['percent'] !== null && $meter['percent'] >= 100 ? ($buyer ? __("New recordings can't upload until you free up space or upgrade.") : __("New recordings can't upload until you free up space.")) : null,
            'link' => null, 'after' => null, 'label' => __('Storage, :value used', ['value' => $value])];

        $devices = (array) ($limits['devices'] ?? []);
        $meter = self::meter((int) ($devices['used'] ?? 0), isset($devices['limit']) ? (int) $devices['limit'] : null);
        $value = self::ofLimit(number_format((int) ($devices['used'] ?? 0)), isset($devices['limit']) ? number_format((int) $devices['limit']) : null);
        $out[] = ['id' => 'plan.usage.devices', 'title' => 'Devices', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
            'line' => $meter['percent'] !== null && $meter['percent'] >= 100 ? __('Sign out a device to add another.') : null, 'link' => null, 'after' => null, 'label' => __('Devices, :value signed in', ['value' => $value])];

        $seats = (array) ($limits['seats'] ?? []);
        if (! isset($seats['limit']) || (int) $seats['limit'] > 1) {
            $value = self::ofLimit(number_format((int) ($seats['used'] ?? 1)), isset($seats['limit']) ? number_format((int) $seats['limit']) : null);
            $meter = self::meter((int) ($seats['used'] ?? 1), isset($seats['limit']) ? (int) $seats['limit'] : null);
            $out[] = ['id' => 'plan.usage.members', 'title' => 'Team members', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['percent'] !== null && $meter['percent'] >= 100 ? 'warning' : $meter['tone'],
                'line' => null, 'link' => null, 'after' => null, 'label' => __('Team members, :value', ['value' => $value])];
        }

        $uploads = (array) ($limits['uploads_per_day'] ?? []);
        if (isset($uploads['limit']) && (int) $uploads['limit'] > 0 && (int) ($uploads['used'] ?? 0) * 100 >= 80 * (int) $uploads['limit']) {
            $meter = self::meter((int) $uploads['used'], (int) $uploads['limit']);
            $value = self::ofLimit(number_format((int) $uploads['used']), number_format((int) $uploads['limit']));
            $out[] = ['id' => 'plan.usage.uploads', 'title' => 'Uploads in the last 24 hours', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
                'line' => null, 'link' => null, 'after' => null, 'label' => __('Uploads in the last 24 hours, :value', ['value' => $value])];
        }

        return $out;
    }

    /**
     * Call Assistant's time this month (PR-C02), for a person who has Call Assistant: what is left of the live minutes, the
     * bar filling as they are used, and Practice's own time left under it; a plan without live minutes shows Practice's.
     * Time left is 0 once the month's AI budget is spent too, as Call Assistant itself then stops (AssistPlans::assertLeft).
     * While a call or a practice is on it counts up to now, and the line says that it is on: a second one waits for it.
     *
     * @return array{id: string, title: string, value: string, percent: int|null, tone: string, line: string|null, link: array{label: string, url: string}|null, after: string|null, label: string}|null
     */
    private static function assistMeter(SettingsContext $context, bool $buyer, string $upgradeUrl): ?array
    {
        $workspace = $context->workspaceId();
        if ($workspace <= 0 || ! $context->flag('live_assist')) {
            return null;
        }
        $plans = app(AssistPlans::class);
        $plan = $plans->for($workspace, (int) $context->user->id);
        // The token of the one that is on holds the rest of the AI budget for it (AssistPlans::held()): held, not spent.
        $on = $plans->onNow((int) $context->user->id);
        $left = function (bool $practice) use ($plans, $workspace, $context, $on): int {
            $left = $plans->left($workspace, (int) $context->user->id, $practice, $on?->id);

            return $left['cents_left'] > 0 ? intdiv($left['seconds_left'], 60) : 0;
        };
        $time = fn (int $minutes): string => SitePricing::duration($minutes);
        // The name as the ca_names flag says for the person (Live Assist until then).
        $name = fn (string $new, array $replace = []): string => AssistName::t($new, $replace, $context->user);
        // The super admin has no time limit (AssistPlans::hasNoLimit()): said in words, as Call Assistant sessions says it,
        // not as the thousands of hours a limit without an end comes to.
        if ($plans->hasNoLimit((int) $context->user->id)) {
            $live = $plan['live_modes'] !== [];
            $practice = __('Practice: No time limit');

            return ['id' => 'plan.usage.live_assist', 'title' => AssistName::key('Call Assistant', $context->user), 'value' => $live ? __('No time limit') : $practice,
                'percent' => null, 'tone' => 'neutral', 'line' => $live ? $practice : $name('Call Assistant in calls is not in your plan'), 'link' => null, 'after' => null,
                'label' => $live ? $name('Call Assistant in calls, :value', ['value' => __('No time limit')]) : $name('Call Assistant, :value', ['value' => $practice])];
        }
        $practiceTotal = intdiv($plan['practice']['seconds'], 60);
        $practice = $practiceTotal > 0 ? __('Practice: :time left', ['time' => $time($left(true))]).($on?->practice ? ' · '.__('On now') : '') : null;
        $liveTotal = $plan['live_modes'] === [] ? 0 : intdiv($plan['seconds'], 60);
        if ($liveTotal <= 0) {
            if ($practice === null) {
                return null;
            }

            return ['id' => 'plan.usage.live_assist', 'title' => AssistName::key('Call Assistant', $context->user), 'value' => $practice, 'percent' => null, 'tone' => 'neutral',
                'line' => $name('Call Assistant in calls is not in your plan'), 'link' => $buyer ? ['label' => __('Upgrade'), 'url' => $upgradeUrl] : null, 'after' => null,
                'label' => $name('Call Assistant, :value', ['value' => $practice])];
        }
        $liveLeft = min($liveTotal, $left(false));
        $meter = self::meter($liveTotal - $liveLeft, $liveTotal);
        // The same words as the Transcription row above (BW-68): "12 of 15 min left" · "15 میں سے 12 منٹ باقی".
        $value = __(':left of :limit min left', ['left' => number_format($liveLeft), 'limit' => number_format($liveTotal)]);
        $day = ConsoleDates::format(self::resetsAt(null), 'j M', 'j F');
        $line = $liveLeft <= 0 ? __('Used up until :date. Captions keep working.', ['date' => $day])
            // The day first: after the call it could be read as the day on which the call goes on.
            : __('Resets :date', ['date' => $day]).($on?->practice === false ? ' · '.__('A call is running now') : '');
        $near = $meter['percent'] !== null && $meter['percent'] >= 80;

        return ['id' => 'plan.usage.live_assist', 'title' => AssistName::key('Call Assistant', $context->user), 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
            'line' => $line.($practice !== null ? ' · '.$practice : ''), 'link' => $near && $buyer ? ['label' => __('Upgrade'), 'url' => $upgradeUrl] : null, 'after' => null,
            'label' => $name('Call Assistant in calls, :value', ['value' => $value])];
    }

    /**
     * Screen help's looks this month (CA-A10: the pictures of a window sent to Call Assistant), while the ca_screen_help
     * flag is on for the person: what is left of the plan's looks and the bar filling as they are used, from the same
     * numbers as GET /api/me/entitlements' `limits.screen_looks`. "No limit" without a bar for the super admin; nothing
     * on a plan without looks.
     *
     * @return array{id: string, title: string, value: string, percent: int|null, tone: string, line: string|null, link: array{label: string, url: string}|null, after: string|null, label: string}|null
     */
    private static function screenHelpMeter(SettingsContext $context, bool $buyer, string $upgradeUrl): ?array
    {
        $workspace = $context->workspaceId();
        if ($workspace <= 0 || ! $context->flag('ca_screen_help')) {
            return null;
        }
        $looks = app(AssistPlans::class)->screenMeter($workspace, (int) $context->user->id);
        if ($looks['limit'] === null) {
            return ['id' => 'plan.usage.screen_help', 'title' => 'Screen help', 'value' => __('No limit'), 'percent' => null, 'tone' => 'neutral',
                'line' => null, 'link' => null, 'after' => null, 'label' => __('Screen help, :value', ['value' => __('No limit')])];
        }
        if ($looks['limit'] <= 0) {
            return null;
        }
        $left = max(0, $looks['limit'] - $looks['used']);
        $meter = self::meter($looks['used'], $looks['limit']);
        $value = __(':left of :limit looks left', ['left' => number_format($left), 'limit' => number_format($looks['limit'])]);
        $near = $meter['percent'] !== null && $meter['percent'] >= 80;

        return ['id' => 'plan.usage.screen_help', 'title' => 'Screen help', 'value' => $value, 'percent' => $meter['percent'], 'tone' => $meter['tone'],
            'line' => $left <= 0 ? __('Used up until :date.', ['date' => ConsoleDates::format(self::resetsAt($looks['resets_at']), 'j M', 'j F')]) : null,
            'link' => $near && $buyer ? ['label' => __('Upgrade'), 'url' => $upgradeUrl] : null, 'after' => null,
            'label' => __('Screen help, :value', ['value' => $value])];
    }

    /** "4 MB of 1 GB" · "1 GB میں سے 4 MB", or the amount alone when there is no limit. */
    private static function ofLimit(string $used, ?string $limit): string
    {
        return $limit === null ? $used : __(':used of :limit', ['used' => $used, 'limit' => $limit]);
    }

    /** @return array{percent: int|null, tone: string} */
    private static function meter(int $used, ?int $limit): array
    {
        if ($limit === null || $limit <= 0) {
            return ['percent' => null, 'tone' => 'neutral'];
        }
        $percent = min(100, (int) floor($used * 100 / $limit));

        return ['percent' => $percent, 'tone' => $percent >= 100 ? 'danger' : ($percent >= 80 ? 'warning' : 'neutral')];
    }

    /** When the minutes reset: the server's date, else the 1st of next month in the console's time zone. */
    public static function resetsAt(mixed $at): Carbon
    {
        if (is_string($at) && $at !== '') {
            // The day as the server wrote it (the 1st, in its own time zone), not moved to another zone.
            return Carbon::parse($at);
        }

        return now(app(SettingsRepository::class)->displayTimezone())->startOfMonth()->addMonth();
    }

    /** The price of a plan as its card writes it ("Rs 2,999 a month"; the amount kept whole in Urdu, "⁨Rs 2,999⁩ ماہانہ"). */
    public static function priceText(Plan $plan): string
    {
        $card = Entitlements::planCard($plan);
        if (is_int($card['price_pkr'] ?? null)) {
            return __(':amount a month', ['amount' => Formats::rupees($card['price_pkr'])]);
        }

        return is_string($card['price_text'] ?? null) && $card['price_text'] !== '' ? (string) $card['price_text'] : $plan->displayPrice();
    }

    /**
     * A free plan's line where a price would be, from the plan's own row (Admin › Plans): its transcription minutes when
     * EchoLedger makes its transcripts ("120 transcription minutes a month, free."), else the person's own Groq key.
     */
    public static function freeLine(Plan $plan): string
    {
        $minutes = $plan->limit('monthly_minutes');

        return $plan->allows('platform_transcription') && $minutes !== null && (int) $minutes > 0
            ? __(':minutes transcription minutes a month, free.', ['minutes' => number_format((int) $minutes)])
            : __('Transcripts use your own free Groq key.');
    }

    /**
     * Since PR-H06: the plan's price for [$user] with the student offer ("Rs 2,099 a month"), or null when they don't
     * have it for this plan.
     */
    public static function studentPriceText(?User $user, Plan $plan): ?string
    {
        $percent = StudentOffer::percentFor($user, $plan);
        $price = $percent > 0 ? self::price($plan, $percent) : null;

        return $price !== null ? __(':amount a month', ['amount' => $price]) : null;
    }

    /** The amount alone, "Rs 2,999", or null when the plan has no price. */
    public static function price(Plan $plan, int $percent = 0): ?string
    {
        $card = Entitlements::planCard($plan);
        if (is_int($card['price_pkr'] ?? null)) {
            return Formats::rupees((int) round($card['price_pkr'] * (100 - $percent) / 100));
        }
        $text = trim(str_replace([' a month', ' / month'], '', $percent > 0 ? PromoCodes::discounted($plan, $percent) : $plan->displayPrice()));

        return preg_match('/\d/', $text) === 1 ? $text : null;
    }

    /**
     * What a plan card lists: its minutes, then what it adds to the plan below it (at most 5 lines).
     *
     * @return list<string>
     */
    public static function highlights(Plan $plan, ?Plan $below): array
    {
        $card = Entitlements::planCard($plan);
        if (is_array($card['highlights'] ?? null) && $card['highlights'] !== []) {
            return array_slice(array_values(array_filter($card['highlights'], 'is_string')), 0, 5);
        }
        $lines = [];
        $minutes = $plan->limit('monthly_minutes');
        if ($minutes !== null && $minutes > 0 && ($below === null || $below->limit('monthly_minutes') !== $minutes)) {
            $lines[] = $below === null || ! $below->allows('platform_transcription')
                ? __(':minutes transcription minutes a month, no key needed', ['minutes' => number_format((int) $minutes)])
                : __(':minutes transcription minutes a month', ['minutes' => number_format((int) $minutes)]);
        }
        $seats = $plan->limit('seats');
        if (($seats === null || $seats > 1) && ($below === null || $below->limit('seats') !== $seats)) {
            $lines[] = $seats === null ? __('A team of any size') : __('A team of up to :count people', ['count' => number_format((int) $seats)]);
        }
        foreach (Features::paid() as $feature) {
            if (in_array($feature, ['platform_transcription', 'team'], true) || ! $plan->allows($feature) || ($below !== null && $below->allows($feature))) {
                continue;
            }
            $lines[] = __(self::HIGHLIGHTS[$feature] ?? Features::all()[$feature]['description']);
        }

        return array_slice($lines, 0, 5);
    }
}
