<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttUseCase;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Help\WhatsAppSupport;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\Retention\RetentionChoice;
use App\Services\Sidebar\SidebarLayout;
use App\Services\System\PlatformNotices;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\LanguageChoice;
use App\Stt\SttManager;
use App\Support\UnsureMarkers;

/** Body of GET /api/config (docs/API.md). Never contains secrets. */
final class DeviceConfigPayload
{
    /** Contract version the server speaks; clients fall back to the v1 flows when it is absent. */
    public const API_VERSION = '1.1';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SttManager $stt,
    ) {}

    /** @return array<string, mixed> */
    public function build(Device $device): array
    {
        $providers = [];
        foreach (SttUseCase::cases() as $useCase) {
            if ($useCase->isLiveTranslate()) {
                continue; // always Soniox, with a key from POST /api/live-translate/token
            }
            $key = $this->settings->providerFor($useCase);
            $caps = $this->stt->driver($key)->capabilities();
            $entry = ['provider' => $key->value];
            if ($useCase->isStreaming()) {
                $entry['mode'] = $caps->liveMode;
            } else {
                $entry['mode'] = $caps->mode->value;
                $entry['required_artifacts'] = $this->stt->requiredArtifacts($key);
                $entry['preferred_primary'] = $this->stt->preferredPrimary($key);
            }
            $providers[$useCase->value] = $entry;
        }

        return [
            'api_version' => self::API_VERSION,
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'platform' => $device->platform->value,
                'source_device' => $device->sourceDevice()->value,
            ],
            'server_time' => now()->toAtomString(),
            // Since 2.0.0-am (STO-A): the person's own (their choice, held to the plan); 0 = never deleted.
            'retention_days' => app(RetentionChoice::class)->effectiveDays($device->user, $device->workspace_id) ?? 0,
            'upload' => [
                'chunk_size_bytes' => ChunkedUploadService::advertisedChunkSize(),
                'max_recording_bytes' => (int) config('echoledger.max_recording_bytes'),
                'accepted_mimes' => array_values((array) config('echoledger.accepted_mimes')),
            ],
            // Since 2.0.0-r (BE-03): when the apps retry a failed upload on their own.
            'upload_retry' => UploadRetries::schedule(),
            'providers' => $providers,
            'captions' => ['channels' => $this->settings->captionChannels()],
            'markers' => ['tags' => $this->settings->markerTags()],
            // Since v1.3 (plan A4): how unsure words appear in copied text ([?word] / word(?) / off), below which
            // confidence a word is unsure, and whether copies start with the note line ("Copy for AI" always does).
            'unsure' => UnsureMarkers::settings($this->settings) + ['note_text' => UnsureMarkers::note(UnsureMarkers::settings($this->settings)['style'])],
            // Since v1.1.2: the language choices (value, label, chip) and the console default, so every app offers the
            // same list on its language chip. A null value = automatic.
            // Since v1.2: Auto, English, Urdu, Arabic first, then the "More languages" (`more`: true); `auto` lists the
            // languages Auto may pick. Hindi and the mixed choices are gone (they read as Urdu).
            'languages' => [
                'default' => LanguageChoice::normalize($this->settings->get('default_language')),
                'options' => array_map(fn (string $value): array => [
                    'value' => $value === '' ? null : $value,
                    'label' => LanguageChoice::OFFERED[$value],
                    'chip' => LanguageChoice::CHIPS[$value],
                    'more' => array_key_exists($value, LanguageChoice::MORE),
                ], array_keys(LanguageChoice::OFFERED)),
                'auto' => LanguageChoice::autoLanguages($this->settings),
            ],
            'pins' => $this->settings->pins(),
            'usage' => app(UsageSummary::class)->toArray($device->workspace_id),
            // Since v1.3 (Phase B): the console's Live Translate defaults and this month's Live Translate spending.
            'live_translate' => app(LiveTranslateBudget::class)->defaults() + ['budget' => app(LiveTranslateBudget::class)->state($device->workspace_id)],
            // Since v1.5 (docs/API.md "Plans and features"): every v1.5 server sends both, and the desktop takes a config
            // without a plan for a server older than screen moments.
            'plan' => $this->plan($device),
            'workspace' => $this->workspace($device),
            // Since v1.6 (P2.7): the lowest app version for this device's platform, the banner for everyone, and
            // maintenance (null when there is none).
            'app_update' => app(PlatformNotices::class)->updateFor($device),
            'announcement' => app(PlatformNotices::class)->announcement(),
            'maintenance' => app(PlatformNotices::class)->maintenance(),
            // Since 2.0.0-b: how long a deleted recording can be restored, the bin's own length (never a fixed number).
            'trash' => ['keep_hours' => CaptureSession::binHours()],
            // Since 2.0.0-ar (PR-H09): the WhatsApp support number and its wa.me link; both null when there is none.
            'support' => WhatsAppSupport::payload(),
            // Since 2.0.0-a (docs/API.md "Interface flags"): each flag's answer for this person in this workspace, and
            // whether they chose "Switch back to classic".
            ...self::uiFlags($device->user, $device->workspace_id),
            // Since 2.0.0-w (docs/API.md "Call rules"): the person's After each call settings and the rules' version, only
            // while the call_rules flag is on for them.
            ...(app(InterfaceFlags::class)->active(InterfaceFlags::CALL_RULES, $device->user, $device->workspace_id)
                ? ['call_rules' => app(CallRules::class)->settings($device->user)] : []),
            // Since 2.0.0-cg (docs/API.md "Customizing the sidebar"): the version of the person's sidebar, only while the
            // sidebar_custom flag is on for them; an app holding an older one reads GET /api/settings/sidebar.
            ...(app(InterfaceFlags::class)->active(InterfaceFlags::SIDEBAR_CUSTOM, $device->user, $device->workspace_id)
                ? ['sidebar' => app(SidebarLayout::class)->config($device->user)] : []),
            // Since 1.9.0-g (docs/API_ASSIST.md): the relay host's pins, only while Live Assist is on for this person.
            ...(app(InterfaceFlags::class)->active(InterfaceFlags::LIVE_ASSIST, $device->user, $device->workspace_id)
                ? ['relay_pins' => $this->settings->relayPins()] : []),
        ];
    }

    /**
     * `ui_flags` and `ui_classic` for [$user] in [$workspaceId] (GET /api/config, PUT /api/account/ui).
     *
     * @return array{ui_flags: array<string, bool>, ui_classic: bool}
     */
    public static function uiFlags(User $user, ?int $workspaceId): array
    {
        $flags = app(InterfaceFlags::class);
        $design = $flags->design($user, $workspaceId);

        // Since 2.0.0-g: the design switch (`ui_design`); ui_classic is its "classic" choice.
        return ['ui_flags' => $flags->for($user, $workspaceId), 'ui_classic' => $design['choice'] === 'classic', 'ui_design' => $design];
    }

    /**
     * The workspace's plan: its features (a plan that names none has them all, as the contract reads a missing one) and
     * its limits, `null` for none. Storage counts every person's recordings and screens in the workspace.
     *
     * @return array<string, mixed>
     */
    private function plan(Device $device): array
    {
        $limits = app(PlanLimits::class);
        $plan = $limits->plan($device->workspace_id);
        // Since v1.6 made from the person's entitlements (overrides included), with the four features v1.5 apps read.
        $features = [];
        foreach (Plan::V15_FEATURES as $feature) {
            $features[$feature] = $limits->allows($device->workspace_id, $feature, $device->user_id);
        }
        $limit = fn (string $key): int|float|null => $limits->limit($device->workspace_id, $key, $device->user_id);

        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'features' => $features,
            'limits' => [
                'monthly_minutes' => $limit('monthly_minutes'),
                'storage_bytes' => $limit('storage_bytes'),
                'retention_days' => $limit('retention_days'),
                'seats' => $limit('seats'),
            ],
            'used' => [
                'minutes' => (int) round($limits->minutesUsed($device->workspace_id)),
                'storage_bytes' => $limits->storageUsed($device->workspace_id),
            ],
        ];
    }

    /** @return array{id: int, name: string|null, role: string|null} the device's workspace and its person's role there */
    private function workspace(Device $device): array
    {
        $role = app(Workspaces::class)->roleOf($device->user, $device->workspace_id);

        return [
            'id' => $device->workspace_id,
            'name' => Workspace::query()->whereKey($device->workspace_id)->value('name'),
            'role' => $role?->value,
        ];
    }
}
