<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Auth\EditProfile;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\NavFrame;
use App\Models\User;
use App\Services\OnboardingChecklist;
use Filament\Widgets\Widget;

/** The setup checklist on the dashboard (plan B19); see {@see OnboardingChecklist}. */
class OnboardingChecklistWidget extends Widget
{
    protected static ?int $sort = -10;

    /** Rendered with the page: a card that pops in after the dashboard has loaded would shift everything below it. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.onboarding-checklist';

    public static function canView(): bool
    {
        $user = auth()->user();

        return app(OnboardingChecklist::class)->visibleTo($user instanceof User ? $user : null);
    }

    public function dismiss(): void
    {
        app(OnboardingChecklist::class)->dismiss();
    }

    /**
     * The steps for the view: title, hint, link and whether each is done.
     *
     * @return list<array{id: string, title: string, hint: string, link: string, url: string, done: bool}>
     */
    public function steps(): array
    {
        $user = auth()->user();

        return self::stepsFor($user instanceof User ? $user : null);
    }

    /**
     * [$user]'s steps, as this card shows them; Settings › Setup & health lists the open ones too (DES-07), from the
     * [$status] it has read. In the new frame Devices is Setup & health's tab.
     *
     * @param  array<string, bool>|null  $status
     * @return list<array{id: string, title: string, hint: string, link: string, url: string, done: bool}>
     */
    public static function stepsFor(?User $user, ?array $status = null): array
    {
        $status ??= $user !== null ? app(OnboardingChecklist::class)->status($user) : [];
        $devices = ConsoleV2::frame() ? (collect(NavFrame::setupTabs())->firstWhere('key', 'devices')['url'] ?? null) : null;
        $copy = [
            'two_factor' => ['Turn on two-step sign-in', 'Protects the console with an authenticator app or a passkey.', 'Open Sign-in & security', EditProfile::settingsUrl('security', 'security.two_step')],
            'provider_key' => ['Add a provider key', 'Needed for live captions and transcripts.', 'Open API Credentials', ApiCredentials::getUrl(panel: 'admin')],
            'cert_pins' => ['Set certificate pins', 'Lets phones and computers check that they talk to this server.', 'Open Settings', Settings::getUrl(panel: 'admin')],
            'first_device' => ['Sign in your first device', 'Scan the code from the phone or desktop app.', 'Open Devices', $devices ?? DeviceResource::getUrl()],
            'retention' => ['Choose how long to keep recordings', 'Pick a retention time and save it.', 'Open Settings', Settings::getUrl(panel: 'admin')],
        ];

        return array_map(
            fn (string $id): array => [
                'id' => $id,
                // Since v2.0 in the console's language (English is unchanged).
                'title' => __($copy[$id][0]),
                'hint' => __($copy[$id][1]),
                'link' => __($copy[$id][2]),
                'url' => $copy[$id][3],
                'done' => $status[$id] ?? false,
            ],
            OnboardingChecklist::STEPS,
        );
    }
}
