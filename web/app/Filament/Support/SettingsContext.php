<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\GetTheApps;
use App\Filament\Pages\Security;
use App\Filament\Pages\WorkspaceSettings;
use App\Models\CallRule;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountSessions;
use App\Services\Accounts\EmailPreferences;
use App\Services\Accounts\GoogleSignIn;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use App\Services\CallRules;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\TranscriptionKeys;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\Storage\StorageAccount;
use App\Services\WebSessions;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\LanguageChoice;
use App\Support\Formats;
use App\Support\Labels\LabelsV2;
use Illuminate\Support\Carbon;

/**
 * Settings for one person (since v1.7): which registry entries they have (the plan, the role, two-step sign-in, a
 * key, a request), the value each row shows at its right, and where each entry opens. Read once per request.
 */
final class SettingsContext
{
    /** @var array<string, bool> */
    private array $flags;

    private ?Plan $plan = null;

    private ?Plan $paidPlan = null;

    private ?UpgradeRequest $request = null;

    private bool $requestRead = false;

    private ?UpgradeRequest $waiting = null;

    private bool $waitingRead = false;

    public function __construct(public readonly User $user)
    {
        $workspace = $this->workspaceId();
        $limits = app(PlanLimits::class);
        $entitlements = app(Entitlements::class);
        $role = app(Workspaces::class)->roleOf($user, $workspace);
        $platform = $workspace > 0 && $limits->allows($workspace, 'platform_transcription', $user->id);
        $key = app(TranscriptionKeys::class)->describe($user)['set'];
        $buyer = $role === null || $role->manages();
        $higher = $this->higherPlans() !== [];
        $seats = $workspace > 0 ? $limits->limit($workspace, 'seats', $user->id) : 1;
        $team = $workspace > 0 && ($limits->seatsUsed($workspace) > 1 || $user->workspaces()->count() > 1);

        $this->flags = [
            // The key page: on a plan without included transcription, on Free (the key takes over after the minutes), or
            // once a key is saved. 'needs_key': nothing is transcribed until one is saved.
            'free_or_key' => ! $platform || $key || $entitlements->takesOwnKeyAfterMinutes($workspace, $user->id),
            'needs_key' => ! $platform && ! $key,
            'key_after_minutes' => $workspace > 0 && $entitlements->takesOwnKeyAfterMinutes($workspace, $user->id),
            'key' => $key,
            'buyer' => $buyer,
            // Since 2.0.0-ap not while a plan change waits to start in the workspace (one at a time).
            'can_upgrade' => $buyer && $higher && ! $this->hasOpenRequest() && $this->waitingChange() === null,
            // Since 2.0.0-ap: a plan below this one to move to (the owner's or an admin's to ask for).
            'can_change_plan' => $buyer && $role !== null && $role->manages() && $this->lowerPlans() !== [] && ! $this->hasOpenRequest() && $this->waitingChange() === null,
            // Since 2.0.0-ap: the change waiting to start may be cancelled here (by the owner or an admin).
            'can_cancel_change' => $role !== null && $role->manages() && $this->waitingChange() !== null,
            'seats' => $seats === null || $seats > 1,
            'team_member' => $team,
            'madad' => PeoplePages::open(),
            'two_step' => $user->hasTwoFactor(),
            'full_console' => ConsoleAccess::full(),
            'google' => app(GoogleSignIn::class)->configured() || $user->google_id !== null,
            'workspace_admin' => $role?->manages() === true && WorkspaceSettings::canAccess() && ($team || ($seats === null || $seats > 1)),
            'deleting' => $user->deletes_at !== null,
            'browsers' => WebSessions::available(),
            'member' => $role !== null && ! $role->manages(),
            // Since PR-H06: the student offer, for whoever buys the plan, unless it is above the offer's plan already.
            'student_offer' => $buyer && ($role === null || $role->manages()) && ($offer = StudentOffer::on() ? StudentOffer::plan() : null) !== null
                && ! $this->paidPlan()->ranksAbove($offer),
            // Their own recordings to change (Free up space): what the API's ownContent allows (no workspace: their own).
            'own_content' => $workspace === 0 || $role?->records() === true,
            // BE-06: the initials' colours need the new design's colours; the console's language, the new frame.
            // PR-C02: Call Assistant's time left shows under Plan & usage for a person who has Call Assistant.
            'live_assist' => $workspace > 0 && app(InterfaceFlags::class)->active(InterfaceFlags::LIVE_ASSIST, $user, $workspace),
            // Since 2.0.0-au: screen help's looks show on the meter only while its flag is on for the person.
            'ca_screen_help' => $workspace > 0 && app(InterfaceFlags::class)->active(InterfaceFlags::CA_SCREEN_HELP, $user, $workspace),
            'v2' => ConsoleV2::any(),
            'v2_shell' => ConsoleV2::shell(),
            // The rail, its panels and the page's tabs (the new frame and the new Library together).
            'v2_frame' => ConsoleV2::frame(),
            // labels_v2: Settings › Labels, with the label editor and the suggested labels.
            'labels_v2' => LabelsV2::on($user),
            // Since 2.0.0-cg: the person's own sidebar (sidebar_custom), whose settings replace Compact rail.
            'sidebar' => ConsoleV2::frame() && app(InterfaceFlags::class)->active(InterfaceFlags::SIDEBAR_CUSTOM, $user, $workspace > 0 ? $workspace : null),
            // The account's call rules (Settings › Calls & meetings), as the apps have them.
            'call_rules' => app(InterfaceFlags::class)->active(InterfaceFlags::CALL_RULES, $user, $workspace > 0 ? $workspace : null),
            // Since V23-15: Settings › Plan › View as, the super admin's way to try Call Assistant as a plan.
            'super_admin' => (bool) $user->is_super_admin,
        ];
    }

    public static function current(): ?self
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }
        $cached = request()->attributes->get('el.settings.context');
        if ($cached instanceof self && $cached->user->is($user)) {
            return $cached;
        }
        $context = new self($user);
        request()->attributes->set('el.settings.context', $context);

        return $context;
    }

    /** Forgets the person's context read for this request (after a change it depends on). */
    public static function forget(): void
    {
        request()->attributes->remove('el.settings.context');
    }

    public function flag(string $name): bool
    {
        return $this->flags[$name] ?? false;
    }

    public function workspaceId(): int
    {
        return (int) (CurrentWorkspace::id() ?? $this->user->current_workspace_id ?? 0);
    }

    public function plan(): Plan
    {
        return $this->plan ??= app(Entitlements::class)->plan($this->workspaceId());
    }

    /** Since PR-H06: the plan without the free trial, which plan changes start from (Entitlements::paidPlan()). */
    public function paidPlan(): Plan
    {
        return $this->paidPlan ??= app(Entitlements::class)->paidPlan($this->workspaceId());
    }

    /** Since PR-H06: when the free trial ends while the workspace is on it, else null. */
    public function trialEndsAt(): ?Carbon
    {
        return app(Entitlements::class)->trialEndsAt($this->workspaceId());
    }

    /** @return list<Plan> the plans on offer ranked above the current one (the one paid for), cheapest first */
    public function higherPlans(): array
    {
        $current = $this->paidPlan();

        return array_values(array_filter(app(Entitlements::class)->offered(), fn (Plan $p): bool => Plan::changeBetween($current, $p) === Plan::HIGHER));
    }

    /** @return list<Plan> since 2.0.0-ap: the plans on offer ranked below the current one, cheapest first */
    public function lowerPlans(): array
    {
        $current = $this->paidPlan();

        return array_values(array_filter(app(Entitlements::class)->offered(), fn (Plan $p): bool => Plan::changeBetween($current, $p) === Plan::LOWER));
    }

    /** The person's newest upgrade request for a plan, open or decided (a storage add-on's is on Settings › Storage). */
    public function latestRequest(): ?UpgradeRequest
    {
        if (! $this->requestRead) {
            $this->request = UpgradeRequest::query()->forPlans()->where('user_id', $this->user->id)->orderByDesc('created_at')->orderByDesc('id')->first();
            $this->requestRead = true;
        }

        return $this->request;
    }

    public function openRequest(): ?UpgradeRequest
    {
        $request = $this->latestRequest();

        return $request !== null && $request->status === UpgradeRequest::PENDING ? $request : null;
    }

    public function hasOpenRequest(): bool
    {
        return $this->openRequest() !== null;
    }

    /** Since 2.0.0-ap: the plan change approved to start later in the workspace, or null. */
    public function waitingChange(): ?UpgradeRequest
    {
        if (! $this->waitingRead) {
            $workspace = $this->workspaceId();
            $this->waiting = $workspace > 0 ? UpgradeRequests::waitingFor($workspace) : null;
            $this->waitingRead = true;
        }

        return $this->waiting;
    }

    /**
     * UX-18: the account's problem the rail's avatar shows as its dot, or null. On the web you are signed in while you
     * see it, so the one there is is a payment that failed: staff asked for another receipt (needs_receipt).
     */
    public function accountProblem(): ?string
    {
        return $this->openRequest()?->stage() === UpgradeRequest::STAGE_NEEDS_RECEIPT ? 'payment' : null;
    }

    /**
     * Whether the entry's requirements hold for this person.
     *
     * @param  array<string, mixed>  $entry
     */
    public function available(array $entry): bool
    {
        foreach ((array) ($entry['requires'] ?? []) as $flag => $wanted) {
            if ($this->flag((string) $flag) !== (bool) $wanted) {
                return false;
            }
        }
        $page = $entry['page'] ?? null;
        if (is_string($page) && $entry['id'] !== (SettingsRegistry::PAGES[$page] ?? null)) {
            $root = SettingsRegistry::byId()[SettingsRegistry::PAGES[$page] ?? ''] ?? null;
            if ($root !== null && ! $this->available($root)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> the registry entries this person has, in order, with the dynamic ones */
    public function entries(): array
    {
        $out = [];
        foreach (SettingsRegistry::entries() as $entry) {
            if ($this->available($entry)) {
                $out[] = NavFrame::withSetupWords($entry);
            }
        }
        foreach ($this->dynamicEntries() as $entry) {
            $out[] = $entry;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> the person's devices and the features of the plans, as entries */
    private function dynamicEntries(): array
    {
        $base = ['section' => null, 'description' => '', 'options' => [], 'aliases' => [], 'ru' => [], 'ur' => [], 'requires' => [], 'resettable' => false, 'default' => null];
        $out = [];
        foreach (app(AccountSessions::class)->devices($this->user) as $device) {
            $out[] = [...$base, 'id' => 'devices.item.'.$device->id, 'title' => $device->readableName(), 'page' => 'devices', 'kind' => 'action',
                'keywords' => ['rename', 'remove', 'sign out device'], 'ru' => ['naam badlo']];
        }
        $features = app(Entitlements::class)->features($this->workspaceId(), $this->user->id);
        foreach (Features::all() as $key => $feature) {
            $out[] = [...$base, 'id' => 'plan.feature.'.$key, 'title' => $feature['name'], 'page' => 'plan', 'kind' => 'info',
                'description' => $feature['description'], 'keywords' => [], 'locked' => ! ($features[$key] ?? false), 'feature' => $key];
        }

        return $out;
    }

    public function index(): SettingsIndex
    {
        return new SettingsIndex($this->entries());
    }

    /**
     * The address an entry opens: its page, scrolled to it and highlighted.
     *
     * @param  array<string, mixed>  $entry
     */
    public function url(array $entry): string
    {
        $id = (string) $entry['id'];
        $open = $this->openRequest();
        if (str_starts_with($id, 'help.article.')) {
            $target = SettingsRegistry::byId()[(string) ($entry['target'] ?? '')] ?? null;

            return $target !== null && $this->available($target) ? $this->url($target) : EditProfile::settingsUrl('help', $id);
        }

        return match (true) {
            $id === 'workspace' => WorkspaceSettings::getUrl(panel: 'app'),
            $id === 'help.apps' => GetTheApps::getUrl(panel: 'app'),
            $id === 'security.activity' => Security::getUrl(panel: 'app'),
            $id === 'signout' => EditProfile::settingsUrl(null, 'signout'),
            in_array($id, ['plan.request', 'plan.history'], true) && $open !== null => UpgradeFlow::statusUrl($open),
            $id === 'plan.payment_details' && $open !== null => UpgradeFlow::payUrl($open),
            $id === 'plan.receipt' && $open !== null => UpgradeFlow::receiptUrl($open),
            in_array($id, ['plan.request', 'plan.payment_details', 'plan.receipt'], true) => EditProfile::settingsUrl('plan', $this->flag('can_upgrade') ? 'plan.upgrade' : 'plan.current'),
            SettingsIndex::isRoot($entry) && is_string($entry['page'] ?? null) => EditProfile::settingsUrl((string) $entry['page']),
            default => EditProfile::settingsUrl(is_string($entry['page'] ?? null) ? (string) $entry['page'] : null, (string) ($entry['anchor'] ?? $id)),
        };
    }

    /**
     * The value a row shows at its right ("Free", "2 signed in"), or null.
     *
     * @param  array<string, mixed>  $entry
     */
    public function value(array $entry): ?string
    {
        $workspace = $this->workspaceId();
        $limits = app(PlanLimits::class);

        // In the console's language (the same English as always).
        return match ((string) $entry['id']) {
            'transcription.language' => __($this->languageName(Shell::preferences($this->user)['language'])),
            'key' => $this->flag('key') ? __('Added') : __('Not added'),
            'notifications' => __(':on of :total emails on', ['on' => $this->emailsOn(), 'total' => count(EmailPreferences::CATEGORIES)]),
            // Calls & meetings: After each call's choice, as the apps' row says it; the rules counted.
            'calls', 'calls.after' => $this->callChoiceWords(),
            'calls.ask_when' => __(app(CallRules::class)->settings($this->user)['ask_when'] === 'at_start' ? 'At the start of the call' : 'After the call (recommended)'),
            'calls.short_calls' => app(CallRules::class)->settings($this->user)['short_calls'] === 'keep' ? __('Off') : __('On'),
            'calls.rules' => (string) CallRule::query()->where('user_id', $this->user->id)->count(),
            // The person's storage, as Settings › Storage says it (StorageAccount).
            'storage' => $this->storageValue(),
            'plan', 'plan.current' => $this->plan()->name,
            'security' => $this->flag('two_step') ? __('Two-step on') : __('Two-step off'),
            'security.two_step' => $this->flag('two_step') ? __('On') : __('Off'),
            'devices' => __(':count signed in', ['count' => $limits->devicesUsed($workspace, $this->user->id)]),
            'workspace' => trans_choice('1 person|:count people', $n = $limits->seatsUsed($workspace), ['count' => $n]),
            'appearance.sidebar' => ConsoleV2::shell() ? __(Shell::STYLES[ConsoleV2Nav::style($this->user)]) : Shell::STYLES[Shell::preferences($this->user)['style']],
            'appearance.density' => __(Shell::DENSITIES[Shell::preferences($this->user)['density']]),
            'appearance.clock' => Shell::preferences($this->user)['clock'] === '24h' ? __('24-hour') : __('12-hour'),
            'appearance.compact_rail' => Shell::preferences($this->user)['compact_rail'] ? __('On') : __('Off'),
            'appearance.sidebar_names' => (NavFrame::sidebar()['names'] ?? true) ? __('On') : __('Off'),
            'appearance.library_view' => __(Shell::LAYOUTS[Shell::preferences($this->user)['layout']]),
            default => null,
        };
    }

    /** After each call's choice in the apps' words (Ask me while none was chosen). */
    private function callChoiceWords(): string
    {
        $after = app(CallRules::class)->settings($this->user)['after_call'];

        return __(EditProfile::CALL_CHOICES[$after === 'dont_record' ? 'off' : ($after ?? 'ask')][0] ?? 'Ask me');
    }

    /**
     * The tag a locked row shows ("Pro"), or null.
     *
     * @param  array<string, mixed>  $entry
     */
    public function tag(array $entry): ?string
    {
        if (($entry['locked'] ?? false) !== true || ! is_string($entry['feature'] ?? null)) {
            return null;
        }

        return app(Entitlements::class)->lowestPlan((string) $entry['feature'])?->name;
    }

    public function languageName(string $code): string
    {
        if ($code === '') {
            return 'Automatic';
        }
        $names = ['en' => 'English', 'ur' => 'Urdu', 'ar' => 'Arabic', ...LanguageChoice::MORE];

        return $names[$code] ?? $code;
    }

    /** "1.2 GB of 15 GB" (the plan, bonus and add-ons), or what is used when the storage is Unlimited. */
    private function storageValue(): string
    {
        $account = app(StorageAccount::class);
        $used = Formats::size($account->usedBytes($this->user->id));
        $total = $account->totalBytes($this->user->id);

        return $total !== null ? __(':used of :limit', ['used' => $used, 'limit' => Formats::size($total)]) : $used;
    }

    public function emailsOn(): int
    {
        return count(array_filter(EmailPreferences::rows($this->user), fn (array $row): bool => $row['on']));
    }

    public function role(): ?WorkspaceRole
    {
        return app(Workspaces::class)->roleOf($this->user, $this->workspaceId());
    }

    public function workspace(): ?Workspace
    {
        return Workspace::query()->find($this->workspaceId());
    }
}
