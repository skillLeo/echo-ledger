<?php

declare(strict_types=1);

namespace App\Filament\Pages\Upgrade;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\FreemiusLicense;
use App\Models\User;
use App\Services\CardPayments\Freemius;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\ConsoleAccess;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Http\Request;
use Livewire\Attributes\Locked;

/**
 * Where Freemius's checkout sends the person back after paying by card (behind the card_payments flag; its address is
 * set in the Freemius dashboard). Freemius adds what was bought and a signature to the address: only a good signature
 * for the signed-in person's own email says "Payment received", then "You're on {Pro}" once the signed webhook has
 * switched the plan on (the page checks every few seconds until then). Anything else gets one neutral line and no
 * detail. Nothing here changes a plan: only the webhook does (CardPaymentEvents).
 */
class CardPaymentDone extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'settings/plan/card-payment';

    protected string $view = 'filament.upgrade.card-done';

    /** Whether Freemius signed this address, for the signed-in person's own email. */
    #[Locked]
    public bool $confirmed = false;

    /** The Freemius license and plan the address names (digits), once it is confirmed. */
    #[Locked]
    public string $licenseId = '';

    #[Locked]
    public string $fsPlanId = '';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'upgrade.card-done';
    }

    public static function canAccess(): bool
    {
        return ConsoleAccess::open() && SettingsContext::current() !== null && auth()->user() instanceof User;
    }

    public function mount(): void
    {
        $request = request();
        $user = auth()->user();
        // While card payments are off for the person, the page is not there (404), as Pay by card is
        // (CardCheckoutController): a 403 would say they lack a role, which is not why.
        abort_unless($user instanceof User && app(InterfaceFlags::class)->active(InterfaceFlags::CARD_PAYMENTS, $user), 404);
        $email = $request->query('email');
        $this->confirmed = is_string($email) && $email !== ''
            && mb_strtolower(trim($email)) === mb_strtolower(trim((string) $user->email))
            && self::signed($request);
        if ($this->confirmed) {
            $this->licenseId = Freemius::id($request->query('license_id')) ?? '';
            $this->fsPlanId = Freemius::id($request->query('plan_id')) ?? '';
        }
    }

    /**
     * Whether Freemius signed the address as it was opened: the HMAC of the whole address, the signature taken out.
     * Checked as this server sees its own address and as APP_URL names it, so a proxy in front changes nothing.
     */
    private static function signed(Request $request): bool
    {
        $freemius = app(Freemius::class);
        if (! $freemius->configured()) {
            return false;
        }
        $origins = [$request->getSchemeAndHttpHost()];
        $app = parse_url((string) config('app.url'));
        if (is_array($app) && isset($app['scheme'], $app['host'])) {
            $origins[] = $app['scheme'].'://'.$app['host'].(isset($app['port']) ? ':'.$app['port'] : '');
        }
        foreach (array_unique($origins) as $origin) {
            if ($freemius->signsUrl($origin.$request->getRequestUri())) {
                return true;
            }
        }

        return false;
    }

    public function getTitle(): string
    {
        return __('Card payment');
    }

    public function getHeading(): string
    {
        return '';
    }

    /** The person's own license this payment made, once the webhook has it. */
    private function license(): ?FreemiusLicense
    {
        if (! $this->confirmed || ($this->licenseId === '' && $this->fsPlanId === '')) {
            return null;
        }

        return FreemiusLicense::query()->with('workspace')->where('user_id', (int) auth()->id())
            ->when($this->licenseId !== '', fn ($q) => $q->where('fs_license_id', $this->licenseId), fn ($q) => $q->where('fs_plan_id', $this->fsPlanId))
            ->latest('updated_at')->first();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $license = $this->license();
        $workspace = $license?->workspace;
        $until = $workspace?->plan_expires_at;
        $active = $license !== null && $workspace !== null && $workspace->plan()->value('key') === $license->plan_key && ($until === null || $until->isFuture());
        $planKey = $active ? $license->plan_key : app(Freemius::class)->planFor($this->fsPlanId !== '' ? $this->fsPlanId : null)?->key;
        $plan = $planKey !== null ? UpgradeFlow::planName($planKey) : null;

        return [
            'state' => ! $this->confirmed ? 'unconfirmed' : ($active ? 'active' : 'pending'),
            'plan' => $plan,
            'line' => match (true) {
                ! $this->confirmed => __('Your plan starts once the payment is confirmed.'),
                $active => $until !== null ? __('Thank you. :plan is on until :date.', ['plan' => $plan, 'date' => UpgradeFlow::longDay($until)]) : __('Thank you. :plan is on.', ['plan' => $plan]),
                $plan !== null => __(':plan starts in a moment. This page updates when it does.', ['plan' => $plan]),
                default => __('Your plan starts in a moment. This page updates when it does.'),
            },
            'backUrl' => EditProfile::settingsUrl('plan'),
            'backLabel' => ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage'),
        ];
    }
}
