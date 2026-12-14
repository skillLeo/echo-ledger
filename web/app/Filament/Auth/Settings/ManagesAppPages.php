<?php

declare(strict_types=1);

namespace App\Filament\Auth\Settings;

use App\Exceptions\ApiError;
use App\Filament\Pages\GetTheApps;
use App\Filament\Pages\RecentlyDeleted;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\ConsoleV2Nav;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\NoticeTargets;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Filament\Support\StorageSettings;
use App\Filament\Support\UpgradeFlow;
use App\Models\CaptureSession;
use App\Models\UserAddon;
use App\Services\Accounts\EmailPreferences;
use App\Services\Accounts\SettingsRegistry;
use App\Services\Entitlements\TranscriptionKeys;
use App\Services\InterfaceFlags;
use App\Services\Storage\FreeUp;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAddons;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\LanguageChoice;
use App\Support\Formats;
use Filament\Actions\Action;
use Illuminate\Support\HtmlString;

/**
 * Settings › Language, Transcription key, Appearance, Notifications, Storage, Keyboard shortcuts and Help.
 */
trait ManagesAppPages
{
    /** What the Groq key box holds (Transcription key). */
    public string $groqKey = '';

    /** Why the key could not be saved, under the box. */
    public ?string $groqKeyError = null;

    /** @return array<string, mixed> Appearance and Language */
    public function appearanceData(): array
    {
        $prefs = Shell::preferences($this->account());
        // Since the parity work the new frame offers the sidebar's style too; it starts on Soft grey, its own look.
        if (ConsoleV2::shell()) {
            $prefs['style'] = ConsoleV2Nav::style($this->account());
        }

        return [
            'prefs' => $prefs,
            'rows' => [
                'style' => ['appearance.sidebar', ConsoleV2::shell() ? array_map(fn (string $label): string => __($label), Shell::STYLES) : Shell::STYLES],
                'density' => ['appearance.density', Shell::DENSITIES],
                'clock' => ['appearance.clock', ['12h' => '12-hour', '24h' => '24-hour']],
                'layout' => ['appearance.library_view', Shell::LAYOUTS],
            ],
            'languages' => ['' => 'Automatic', 'en' => 'English', 'ur' => 'Urdu', 'ar' => 'Arabic'],
            // Since 2.0.0-g: the design switch both ways (classic: Try the new design; v2: Switch back to classic).
            'design' => app(InterfaceFlags::class)->design($this->account()),
            'more' => LanguageChoice::MORE,
        ];
    }

    /** One preference, saved at once. */
    public function setPreference(string $key, string $value): bool
    {
        // Since v2.0 the console's language too, under the new frame only.
        $keys = ['style', 'density', 'clock', 'layout', 'language', ...(ConsoleV2::shell() ? ['app_language'] : [])];
        if (! in_array($key, $keys, true) || ! Shell::remember($this->account(), $key, $value)) {
            return false;
        }
        $this->account()->refresh();
        SettingsContext::forget();
        // The control already shows the choice: the group's page is not drawn again for it.
        $this->skipRender();
        if ($key === 'style') {
            $this->js('document.getElementById("fi-main-sidebar")?.setAttribute("data-style", '.json_encode($value).')');
        }
        if ($key === 'density') {
            $this->js('document.documentElement.dataset.density = '.json_encode($value));
        }
        if ($key === 'app_language') {
            // Every word and the direction change: the page is drawn again in the new language.
            $this->js('setTimeout(() => window.location.reload(), 400)');
        }

        return true;
    }

    /**
     * "Reset to defaults" at the end of a page: only the settings on that page that the registry marks resettable. On a
     * group's page each section's Reset names its page ({ page: 'language' }); only the group's own pages can be named.
     */
    public function resetPageAction(): Action
    {
        return Action::make('resetPage')->label(__('Reset to defaults'))->color('gray')->link()
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(fn (array $arguments): string => __('Reset :page to defaults?', ['page' => __(SettingsRegistry::pageTitle($this->pageToReset($arguments)))]))
            ->modalDescription(null)->modalSubmitActionLabel(__('settings_context.reset_page'))
            ->action(function (array $arguments): void {
                $user = $this->account();
                $page = $this->pageToReset($arguments);
                $columns = ['appearance.sidebar' => 'style', 'appearance.density' => 'density', 'appearance.clock' => 'clock', 'appearance.library_view' => 'layout', 'transcription.language' => 'language'];
                foreach (SettingsRegistry::entries() as $entry) {
                    if (($entry['page'] ?? null) !== $page || ($entry['resettable'] ?? false) !== true) {
                        continue;
                    }
                    $id = (string) $entry['id'];
                    if ($id === 'appearance.sidebar' && ConsoleV2::shell()) {
                        // The new frame's own default is Soft grey: the choice is forgotten, so each design shows its default.
                        $preferences = is_array($user->console_preferences) ? $user->console_preferences : [];
                        unset($preferences['shell']['style']);
                        $user->forceFill(['console_preferences' => $preferences])->save();
                    } elseif (isset($columns[$id])) {
                        Shell::remember($user, $columns[$id], $entry['default']);
                    } elseif (str_starts_with($id, 'notifications.email.')) {
                        EmailPreferences::set($user, substr($id, strlen('notifications.email.')), (bool) $entry['default']);
                    } elseif ($id === 'appearance.theme') {
                        $this->js("window.dispatchEvent(new CustomEvent('theme-changed', { detail: 'system' }))");
                    }
                }
                $user->refresh();
                SettingsContext::forget();
                $prefs = Shell::preferences($user);
                if (ConsoleV2::shell()) {
                    $prefs['style'] = ConsoleV2Nav::style($user);
                }
                $this->js('document.getElementById("fi-main-sidebar")?.setAttribute("data-style", '.json_encode($prefs['style']).'); document.documentElement.dataset.density = '.json_encode($prefs['density']));
                Notification::make()->title(__(':page reset to defaults', ['page' => __(SettingsRegistry::pageTitle($page))]))->success()->send();
            });
    }

    /**
     * The page a Reset is for: the one its section names when it is one of the open group's pages, else the open page.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function pageToReset(array $arguments): string
    {
        $page = $arguments['page'] ?? null;

        return is_string($page) && in_array($page, $this->settingsGroup()['pages'] ?? [], true) ? $page : $this->subpage;
    }

    /** @return array<string, mixed> Notifications: the emails, each on or off */
    public function notificationsData(): array
    {
        return ['rows' => EmailPreferences::rows($this->account())];
    }

    /** Settings › Appearance → Try the new design (since 2.0.0-g): the same setting as PUT /api/account/ui. */
    public function tryNewDesign(): void
    {
        $user = $this->account();
        $flags = app(InterfaceFlags::class);
        if (! $flags->design($user)['can_try']) {
            return;
        }
        $flags->setDesign($user, 'v2');
        $this->reopenAppearance();
    }

    /** Settings › Appearance → Switch back to classic (since 2.0.0-a; 2.0.0-g: the design choice "classic"). */
    public function switchBackToClassic(): void
    {
        $user = $this->account();
        $flags = app(InterfaceFlags::class);
        if (! $flags->design($user)['can_switch_back']) {
            return;
        }
        $flags->setDesign($user, 'classic');
        $this->reopenAppearance();
    }

    /** 2.0.0-a's toggle, kept for older links: classic on or off. */
    public function toggleClassic(): void
    {
        $this->account()->ui_classic ? $this->tryNewDesign() : $this->switchBackToClassic();
    }

    /** The other design draws the whole page (its frame too): open Appearance again in it. */
    private function reopenAppearance(): void
    {
        SettingsContext::forget();
        $this->redirect(route('filament.app.auth.profile', ['subpage' => 'appearance']));
    }

    /** One category of emails on or off. */
    public function toggleEmail(string $category): void
    {
        if (! isset(EmailPreferences::CATEGORIES[$category])) {
            return;
        }
        EmailPreferences::set($this->account(), $category, ! EmailPreferences::wants($this->account(), $category));
        SettingsContext::forget();
    }

    /**
     * Settings › Storage (STO-C), in WhatsApp's order: how much is used and by what, the plan and Change plan, extra
     * storage (the add-ons running and coming, and Get more storage), Free up space, how long recordings are kept and the
     * Bin, and what the apps do when storage is full. The numbers are GET /api/v1/storage's: the person's own counter
     * against their plan + bonus + add-ons.
     *
     * @return array<string, mixed>
     */
    public function storageData(): array
    {
        $context = $this->context();
        $user = $context->user;
        $account = app(StorageAccount::class);
        $addons = app(StorageAddons::class);
        $used = $account->usedBytes($user->id);
        $limit = $account->totalBytes($user->id);
        $level = $account->level($used, $limit);
        $plan = $account->plan($user->id);
        $planBytes = $account->planBytes($user->id);
        $parts = app(StorageMeter::class)->count($user->id);
        $retention = app(PlanLimits::class)->retentionDays($context->workspaceId());
        $days = (int) $plan->full_device_days;

        return [
            'used' => $used,
            'limit' => $limit,
            'value' => StorageSettings::used($used, $limit),
            // The same words with each size in its own direction, so an Urdu line keeps "1.2 GB" whole and reads right to left.
            'valueHtml' => StorageSettings::usedHtml($used, $limit),
            'percent' => $limit !== null && $limit > 0 ? min(100, (int) floor($used * 100 / $limit)) : null,
            'tone' => match ($level) {
                'warning', 'urgent' => 'is-warning',
                'full' => 'is-danger',
                default => null,
            },
            'breakdown' => [
                ['label' => __('Audio'), 'bytes' => (int) $parts['audio']],
                ['label' => __('Screen moments'), 'bytes' => (int) $parts['screens']],
                ['label' => __('Files'), 'bytes' => (int) $parts['files']],
                ['label' => __('Trash'), 'bytes' => (int) $parts['trash']],
            ],
            'plan' => new HtmlString(e($plan->name).' · '.($planBytes === null ? e(__('Unlimited')) : '<bdi>'.e(Formats::size($planBytes)).'</bdi>')),
            'changePlan' => $context->flag('buyer') ? UpgradeFlow::chooseUrl() : null,
            'running' => $addons->running($user->id)->map(fn (UserAddon $addon): array => [
                'size' => '+'.Formats::size($addon->bytes),
                'until' => $addon->ends_at !== null ? __('Until :date', ['date' => UpgradeFlow::day($addon->ends_at, year: true)]) : __('No end date'),
            ])->all(),
            'upcoming' => $addons->upcoming($user->id)->map(fn (UserAddon $addon): array => [
                'size' => '+'.Formats::size($addon->bytes),
                'until' => $addon->ends_at !== null
                    ? __('From :from until :date', ['from' => UpgradeFlow::day($addon->starts_at, year: true), 'date' => UpgradeFlow::day($addon->ends_at, year: true)])
                    : __('From :from', ['from' => UpgradeFlow::day($addon->starts_at, year: true)]),
            ])->all(),
            'retention' => $retention !== null ? StorageSettings::days($retention) : __('Until you delete them'),
            'bin' => __(':hours hours', ['hours' => CaptureSession::binHours()]),
            'binUrl' => RecentlyDeleted::canAccess() ? RecentlyDeleted::getUrl(panel: 'app') : null,
            // Since STO-D: Get more storage (the add-ons, or the plans), with the storage request still open or the add-ons running.
            'more' => $this->moreStorage(),
            'canFreeUp' => $this->context()->flag('own_content'),
            'freeUpDays' => self::FREE_UP_DAYS,
            'choices' => ['old' => $this->freeUpOld, 'large' => $this->freeUpLarge, 'trash' => $this->freeUpTrash],
            'freeUp' => $this->freeUpPreview !== null ? $this->freeUpLines($this->freeUpPreview) : null,
            'freeUpDone' => $this->freeUpDone,
            // What the apps do with a new recording while storage is full: keep it for the plan's days, or not record.
            'whenFull' => $days > 0
                ? trans_choice("When storage is full, new recordings stay on your phone or computer for up to :count day and upload once there's space.|When storage is full, new recordings stay on your phone or computer for up to :count days and upload once there's space.", $days, ['count' => $days])
                : __("When storage is full, new calls aren't recorded until there's space."),
        ];
    }

    /** The "Older than" choices of Free up space, in days, as on the desktop and the phone. */
    public const FREE_UP_DAYS = [30, 60, 90, 180, 365];

    /** Free up space › the audio of transcribed recordings older than [$freeUpDays] days. */
    public bool $freeUpOld = true;

    public int $freeUpDays = FreeUp::DEFAULT_DAYS;

    /** Free up space › the audio of large imported files already transcribed. */
    public bool $freeUpLarge = false;

    /** Free up space › empty the Trash. */
    public bool $freeUpTrash = false;

    /** @var array{items: array<string, array{count: int, bytes: int, frees_now: bool, permanent: bool}>, total: array{count: int, bytes: int}}|null what the preview counted */
    public ?array $freeUpPreview = null;

    /** What the last Free up space did, in words. */
    public ?string $freeUpDone = null;

    public function updatedFreeUpOld(): void
    {
        $this->forgetFreeUp();
    }

    public function updatedFreeUpDays(): void
    {
        $this->forgetFreeUp();
    }

    public function updatedFreeUpLarge(): void
    {
        $this->forgetFreeUp();
    }

    public function updatedFreeUpTrash(): void
    {
        $this->forgetFreeUp();
    }

    /** A choice changed: the preview no longer says what would be freed, so Free waits for a new one. */
    private function forgetFreeUp(): void
    {
        $this->freeUpPreview = null;
        $this->freeUpDone = null;
    }

    /** Free up space › Check what can be freed: counts only, as POST /api/v1/storage/free-up with preview. */
    public function previewFreeUp(): void
    {
        $this->freeUpDone = null;
        if (! $this->mayFreeUp()) {
            return;
        }
        $this->freeUpPreview = app(FreeUp::class)->preview($this->account(), $this->freeUpOptions());
    }

    /** Free up space › Free: does what the preview counted (the same choices), then says what it freed. */
    public function applyFreeUp(): void
    {
        if ($this->freeUpPreview === null || ! $this->mayFreeUp()) {
            return;
        }
        $done = app(FreeUp::class)->apply($this->account(), $this->freeUpOptions());
        $now = 0;
        $later = 0;
        foreach ($done['items'] as $item) {
            $item['frees_now'] ? $now += $item['bytes'] : $later += $item['bytes'];
        }
        $this->freeUpPreview = null;
        $this->freeUpDone = match (true) {
            $now > 0 && $later === 0 => __(':size freed', ['size' => Formats::size($now)]),
            $now === 0 && $later > 0 => __('Audio moved to the Trash. :size comes back when the Trash is emptied.', ['size' => Formats::size($later)]),
            $now > 0 => __(':size freed. :more comes back when the Trash is emptied.', ['size' => Formats::size($now), 'more' => Formats::size($later)]),
            default => __('Nothing was freed'),
        };
        SettingsContext::forget();
    }

    /**
     * Whether the person may free up space in the workspace they work in: the API's ownContent (POST
     * /api/v1/storage/free-up), checked again on every call. A viewer gets the API's words as a notice and nothing is done.
     */
    private function mayFreeUp(): bool
    {
        try {
            app(Workspaces::class)->assertMay($this->account(), $this->context()->workspaceId(), 'ownContent');

            return true;
        } catch (ApiError $e) {
            $this->freeUpPreview = null;
            Notification::make()->title($e->getMessage())->url(NoticeTargets::forError($e))->danger()->send();

            return false;
        }
    }

    /** @return array{old_audio_days: int|null, large_imports: bool, large_min_mb: int|null, empty_trash: bool} */
    private function freeUpOptions(): array
    {
        return [
            'old_audio_days' => $this->freeUpOld ? (in_array($this->freeUpDays, self::FREE_UP_DAYS, true) ? $this->freeUpDays : FreeUp::DEFAULT_DAYS) : null,
            'large_imports' => $this->freeUpLarge,
            'large_min_mb' => null,
            'empty_trash' => $this->freeUpTrash,
        ];
    }

    /**
     * The preview, one line per choice ("3 items · 120 MB"), and the Free button's words.
     *
     * @param  array{items: array<string, array{count: int, bytes: int, frees_now: bool, permanent: bool}>, total: array{count: int, bytes: int}}  $preview
     * @return array{items: list<array{key: string, label: string, line: string}>, total: int, button: string|null}
     */
    private function freeUpLines(array $preview): array
    {
        $labels = [
            FreeUp::OLD_AUDIO => __('Delete old audio of transcribed recordings'),
            FreeUp::LARGE_IMPORTS => __("Delete audio of large imported files you've already transcribed"),
            FreeUp::EMPTY_TRASH => __('Empty Trash'),
        ];
        $items = [];
        foreach ($preview['items'] as $key => $item) {
            $items[] = ['key' => $key, 'label' => $labels[$key] ?? $key,
                'line' => trans_choice(':count item · :size|:count items · :size', $item['count'], ['count' => $item['count'], 'size' => Formats::size($item['bytes'])])];
        }
        $total = (int) $preview['total']['bytes'];

        return ['items' => $items, 'total' => $total, 'button' => $total > 0 ? __('Free :size', ['size' => Formats::size($total)]) : null];
    }

    /**
     * @return array{url: string, value: string|null} Settings › Storage › Get more storage, always: where the API's
     *                                                get_more_url goes (the add-ons, or the plans when the plan takes
     *                                                none), with the storage request still open
     */
    private function moreStorage(): array
    {
        $user = $this->account();
        $addons = app(StorageAddons::class);
        $open = $addons->allowed($user) ? $addons->openFor($user) : null;

        // The add-ons running and coming are their own rows above it (STO-C): the row says only a request still open.
        return [
            'url' => $addons->buyUrl($user),
            'value' => $open !== null ? UpgradeFlow::card($open)['tag'] : null,
        ];
    }

    /** @return array<string, mixed> Transcription key */
    public function keyData(): array
    {
        $key = app(TranscriptionKeys::class)->describe($this->account());
        $context = $this->context();

        return [
            'set' => (bool) $key['set'],
            'last4' => $key['last4'] ?? null,
            'platform' => ! $context->flag('free_or_key') || ($key['set'] && app(PlanLimits::class)->allows($context->workspaceId(), 'platform_transcription', $this->account()->id)),
        ];
    }

    /** Transcription key › Save: Groq is asked once whether it takes the key; errors stay under the box. */
    public function saveGroqKey(): void
    {
        $this->groqKeyError = null;
        $key = trim($this->groqKey);
        if (mb_strlen($key) < 20) {
            $this->groqKeyError = __('Paste the whole key. It starts with gsk_.');

            return;
        }
        try {
            app(TranscriptionKeys::class)->put($this->account(), TranscriptionKeys::PROVIDER, $key);
        } catch (ApiError $e) {
            $this->groqKeyError = $e->getStatusCode() >= 500 ? __("Couldn't reach Groq. Try again.") : __("That key didn't work. Check it on console.groq.com and paste it again.");

            return;
        }
        $this->groqKey = '';
        SettingsContext::forget();
        Notification::make()->title(__('Your Groq key is saved'))->body(__('New recordings are transcribed with it.'))->success()->send();
    }

    /** Transcription key › Remove key, confirmed. */
    public function removeKeyAction(): Action
    {
        return Action::make('removeKey')->label(__('Remove key'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)->modalHeading(__('Remove your Groq key?'))
            ->modalDescription(__("New recordings won't be transcribed until you add a key or upgrade."))
            ->modalSubmitActionLabel(__('Remove key'))
            ->action(function (): void {
                app(TranscriptionKeys::class)->forget($this->account());
                SettingsContext::forget();
                Notification::make()->title(__('Your Groq key is removed'))->success()->send();
            });
    }

    /** @return array<string, mixed> Help: the questions people ask, with their answers and the setting each opens */
    public function helpData(): array
    {
        $context = $this->context();
        $articles = [];
        foreach ($context->entries() as $entry) {
            if ($entry['kind'] !== 'help') {
                continue;
            }
            $target = SettingsRegistry::byId()[(string) $entry['target']] ?? null;
            $articles[] = ['id' => $entry['id'], 'question' => $entry['title'], 'answer' => $entry['answer'],
                'target' => $target !== null && $context->available($target) ? ['title' => $target['title'], 'url' => $context->url($target)] : null];
        }

        return ['articles' => $articles, 'apps' => GetTheApps::getUrl(panel: 'app')];
    }

    /**
     * The shortcuts of Help & shortcuts, by where they work.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function shortcuts(): array
    {
        $mac = str_contains((string) request()->userAgent(), 'Mac OS X');

        return [
            __('Everywhere') => [
                [$mac ? '⌘ K' : 'Ctrl K', __('Search recordings, transcripts, pages and settings')],
                ['/', __('Search the list on this page')],
                // With the three levels [ is the twin of ⌘\ (below); the sidebar it folded is the old one's.
                ...(ConsoleV2::frame() ? [] : [['[', __('Fold the sidebar to icons, and back')]]),
                ['?', __('Help & shortcuts')],
                ['Esc', __('Close a panel, a menu or a dialog')],
                // Since docs/PLAN_NAV_3_LEVELS.md section 0 (the new Library's frame): Back and Forward, as the apps have them.
                ...(ConsoleV2::library() ? [[$mac ? '⌘ [  ⌘ ]' : 'Ctrl [  Ctrl ]', __('Back and forward')]] : []),
                // Since docs/PLAN_NAV_3_LEVELS.md section 6: the rail's places, the panel's first nine and the panel itself.
                ...(ConsoleV2::frame() ? [
                    [$mac ? '⌘ 1…6' : 'Ctrl 1…6', __('Library, Projects, Live, Ask, Activity, Settings')],
                    [$mac ? '⌥ 1…9' : 'Alt 1…9', __('The panel\'s first nine (the Library\'s views, then My views)')],
                    // UX-02 (v21_panel_flyout): ⌃⌘S too, the Mac's own Show/Hide Sidebar.
                    [$mac ? (ConsoleV2::panelFlyout() ? '⌘ \\  ⌃⌘ S  [' : '⌘ \\  [') : 'Ctrl \\  [', __('Hide or show the panel')],
                    [$mac ? '⌘ ,' : 'Ctrl ,', __('Settings')],
                ] : []),
            ],
            __('In the Library') => [
                ['J  K', __('Next and previous recording')],
                ['Enter', __('Open it')],
                ['X', __('Select it')],
                ['Esc', __('Close the recording on the right, or clear the selection')],
                // Since v2.0 (ui_v2.library, parity plan 3): the selection's keys and mouse.
                ...(ConsoleV2::library() ? [
                    [$mac ? '⌘ A' : 'Ctrl A', __('Select every recording on the page')],
                    ['Shift click', __('Select a range')],
                    ['Delete', __('Delete the selection (Undo in the notice)')],
                    ['Right-click', __('The recording\'s menu, or the selection\'s')],
                    // Since 2.0.0-p (docs/PLAN_LIBRARY_FILTERS.md section 5): the filters, the search and the places.
                    ['F', __('Open or close the filters (while the Library has focus)')],
                    [$mac ? '⌘ F' : 'Ctrl F', __('Search titles, transcripts and projects in the Library')],
                    ...(ConsoleV2::frame() ? [] : [[$mac ? '⌘ 1…9  ⌥ 1…9' : 'Ctrl 1…9  Alt 1…9', __('Open the sidebar\'s first nine places')]]),
                ] : []),
            ],
            __('On a recording') => [
                ['Space', __('Play or pause')],
                ['←  →', __('Back or forward 5 seconds (Shift: 10)')],
            ],
        ];
    }
}
