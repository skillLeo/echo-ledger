<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\AppAuthentication;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\EmailVerificationPrompt;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Support\CommandPalette;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\InitialsAvatarProvider;
use App\Filament\Support\LocalInterFontProvider;
use App\Filament\Support\NavFrame;
use App\Filament\Support\Palette;
use App\Filament\Support\SharedTabs;
use App\Filament\Support\Shell;
use App\Http\Middleware\AccountGate;
use App\Http\Middleware\ConsoleLanguage;
use App\Http\Middleware\EnsureAppAvailable;
use App\Http\Middleware\EnsureWorkspaceMember;
use App\Http\Middleware\NoReferrerOnInvites;
use App\Http\Middleware\VisitorLanguage;
use App\Livewire\ActivityBell;
use App\Livewire\Shell\Sidebar;
use App\Livewire\Shell\Topbar;
use App\Models\User;
use App\Services\BrowserNotifications;
use App\Services\Staff\StaffAccess;
use App\Support\AssistName;
use App\Support\Brand;
use App\Support\BrowserTimezone;
use App\Support\Labels\LabelsV2;
use Closure;
use Filament\Actions\Action;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\View\TablesIconAlias;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

class AppPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // Filament's own table buttons and its empty table: outlined at rest, like everything else (docs/DESIGN_SYSTEM.md).
        FilamentIcon::register([
            TablesIconAlias::ACTIONS_FILTER => Heroicon::OutlinedFunnel,
            TablesIconAlias::ACTIONS_COLUMN_MANAGER => Heroicon::OutlinedViewColumns,
            TablesIconAlias::EMPTY_STATE => Heroicon::OutlinedRectangleStack,
        ]);

        // The app shell's top bar, script and Help & shortcuts in both panels (since v1.6, P4). Registered here, once
        // per application, rather than per panel: Filament boots only the first panel a process serves.
        $shell = fn (Closure $view): Closure => fn (): View|string => in_array(Filament::getCurrentPanel()?->getId(), ['app', 'admin'], true) && auth()->check() ? $view() : '';
        FilamentView::registerRenderHook(PanelsRenderHook::CONTENT_BEFORE, $shell(fn (): View => view('filament.shell.topbar-slot')));
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, $shell(fn (): View => view('filament.shell.head')));
        // Since v1.6.1: the notices' behaviour (toasts, banners), on every page of both panels, the sign-in pages too.
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): View|string => in_array(Filament::getCurrentPanel()?->getId(), ['app', 'admin'], true) ? view('filament.shell.notices') : '');
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, $shell(fn (): View => view('filament.shell.help')));
        // A person with no time zone yet: their browser's, sent once from the customer console (BrowserTimezone).
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, fn (): string => Filament::getCurrentPanel()?->getId() === 'app' ? BrowserTimezone::script(auth('web')->user()) : '');
        // Since v2.0: the design values (tokens/) and the new frame's script, only while a v2.0 part is on for the
        // person; nothing at all otherwise, so the classic console stays as it was.
        // The admin panel takes the same values under ui_v2.admin (admin.css: no markup change, the page's HTML stays as it is).
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): View|string => match (true) {
            ConsoleV2::any() => view('filament.v2.head', ['sheet' => 'console']),
            ConsoleV2::admin() => view('filament.v2.head', ['sheet' => 'admin']),
            default => '',
        });
        // The page pattern (P4.4): the section above the title and a one-line subtitle, where a page has neither.
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_HEADING_BEFORE, fn (): View|HtmlString|string => self::pageHeader('crumbs'));
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_HEADING_AFTER, fn (): View|HtmlString|string => self::pageHeader('subtitle'));
        // Shared as one place (UX-05): With me · By me, and under By me its kinds (My links · Request links · Sent to people).
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, fn (): View|string => ConsoleV2::frame() ? view('filament.v2.shared-tabs', ['page' => Livewire::current()]) : '',
            scopes: SharedTabs::pages());
        // Setup & health's tabs (Devices · Get the apps; one of Settings' groups since DES-07) on the devices list, the
        // open one from the page drawn, so a Livewire update keeps it (Settings › Devices and Get the apps draw their own).
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, fn (): View|string => ConsoleV2::frame()
            ? view('filament.v2.setup-tabs', ['tabs' => NavFrame::setupTabs(Livewire::current()), 'steps' => NavFrame::setupOpenSteps()]) : '',
            scopes: [ListDevices::class]);
        // Signing out (any way: the menu, Settings, an ended session) lands here: this browser forgets where each place
        // was left (resources/js/frame-core.cjs allMemory), so nothing of it shows to the next person.
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): View|string => auth()->check() ? '' : view('filament.v2.forget-places'));
        // Signed out (since v2.1): the sign-in and sign-up pages' language picker, and the Urdu face for a visitor
        // reading them in Urdu (VisitorLanguage).
        FilamentView::registerRenderHook(PanelsRenderHook::SIMPLE_LAYOUT_END, fn (): View => view('filament.visitor.language-picker'), scopes: [Login::class, Register::class]);
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): View|string => ! auth()->check() && app()->isLocale('ur') && Filament::getCurrentPanel()?->getId() === 'app' ? view('filament.visitor.urdu-face') : '');
        self::echoOnlyWhenBroadcasting();
    }

    /**
     * Filament's Laravel Echo client (echo.js, about 90 KB) serves only broadcast notifications. With broadcasting off
     * ('log' or 'null') the bell polls instead, so no page of either panel loads it; a real driver brings it back.
     */
    public static function echoOnlyWhenBroadcasting(): void
    {
        $off = in_array(config('broadcasting.default'), [null, '', 'log', 'null'], true);
        foreach (FilamentAsset::getScripts(['filament/filament']) as $script) {
            if ($script->getId() === 'echo') {
                $script->loadedOnRequest($off);
            }
        }
    }

    /** The trail or the subtitle the app's page draws no copy of itself (the page being rendered decides). */
    private static function pageHeader(string $part): View|HtmlString|string
    {
        $page = Livewire::current();
        if (Filament::getCurrentPanel()?->getId() !== 'app' || ! $page instanceof Page) {
            return '';
        }
        // Since v2.0: a page under the new Library has a back link above its title; the new frame's pages carry their
        // own title only, as in the apps.
        $back = method_exists($page, 'v2BackLink') ? $page->v2BackLink() : null;
        if (is_array($back)) {
            return $part === 'crumbs' ? view('filament.v2.back-link', $back) : '';
        }
        if (ConsoleV2::shell()) {
            // Since the parity work the new frame shows the section above the title too (Library › Search), in the
            // console's language; a page still carries no subtitle of its own there.
            if ($part !== 'crumbs' || $page->getBreadcrumbs() !== []) {
                return '';
            }
            $crumbs = Shell::crumbs($page::class, (string) $page->getTitle());

            return count($crumbs) > 1 ? view('filament.v2.crumbs', ['crumbs' => $crumbs]) : '';
        }
        if ($part === 'crumbs') {
            return $page->getBreadcrumbs() === [] ? view('filament.shell.page-crumbs', ['crumbs' => Shell::crumbs($page::class, (string) $page->getTitle())]) : '';
        }
        $subtitle = blank($page->getSubheading()) ? Shell::subtitle($page::class) : null;

        return $subtitle !== null ? new HtmlString('<p class="fi-header-subheading el-subtitle">'.e($subtitle).'</p>') : '';
    }

    /**
     * A render hook of this panel only: Filament registers hooks for the whole process, so where the admin panel was
     * served too (tests, queued renders) the app's sidebar, bottom bar and notices stay out of it.
     *
     * @param  Closure(): View  $view
     * @return Closure(): (View|string)
     */
    public static function here(Closure $view): Closure
    {
        return fn (): View|string => Filament::getCurrentPanel()?->getId() === 'app' ? $view() : '';
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('app')
            ->brandName(fn (): string => Brand::name())
            // The brand mark (since v1.5, docs/design/brand) next to the name, and as the tab's icon.
            ->brandLogo(fn (): View => view('filament.brand'))
            ->brandLogoHeight('1.5rem')
            ->favicon(asset('favicon.svg'))
            ->login(Login::class)
            // Sign-up (since v1.5): the page exists, but answers 404 until Settings → "Who can sign up" opens it.
            ->registration(Register::class)
            ->passwordReset(RequestPasswordReset::class)
            // The activity centre (B18): the bell shows transcript, upload, device and budget notifications.
            // Since v1.6 (P6) its number counts only what needs you, "99+" above 99 since 2.0.0-r (App\Livewire\ActivityBell).
            ->databaseNotifications(livewireComponent: ActivityBell::class)
            ->databaseNotificationsPolling('30s')
            // Passkeys (B16) and Google (since v1.5) are under the sign-in form itself (Login::content, since v1.6.2).
            // Since v1.5: the Terms and the Privacy Policy under every page and the sign-in page (both layouts have this hook).
            ->renderHook(PanelsRenderHook::FOOTER, self::here(fn (): View => view('filament.legal-links')))
            // Since v1.5: members and viewers while the console is closed to them are pointed to the apps.
            ->renderHook(PanelsRenderHook::PAGE_START, self::here(fn (): View => view('filament.use-the-apps')))
            // Since v1.6 (P2.7): the platform's announcement for everyone.
            ->renderHook(PanelsRenderHook::PAGE_START, self::here(fn (): View => view('filament.announcement')))
            // PARITY: the person's storage, as the apps show it: a banner over every page from the warning level, and once a
            // day while full the "Storage full" sheet.
            ->renderHook(PanelsRenderHook::PAGE_START, self::here(fn (): View|string => auth()->check() ? view('filament.storage-banner') : ''))
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View|string => auth()->check() ? view('filament.storage-full-sheet') : ''))
            // Since v1.6 (P4): the app shell, the desktop app's frame. The sidebar (brand, Find a page, Home · Library ·
            // Projects · Activity · Shared · Upload, then Help, Account, Collapse) and, beside it, the top bar (the
            // workspace, search and commands, +, the bell, help, the avatar menu). Its script runs before Alpine.
            ->topbar(false)
            ->sidebarLivewireComponent(Sidebar::class)
            ->topbarLivewireComponent(Topbar::class)
            // C6: a quiet notice while the browser is offline.
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View => view('filament.offline-banner')))
            // PARITY 95: while the person has browser notifications on, the script that asks for new items and shows them.
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View|string => ($user = auth()->user()) instanceof User && BrowserNotifications::settings($user)['on']
                ? view('filament.browser-notify') : ''))
            // PR-H09: the account menu's Send feedback window, once on the page, wherever the new account menu is drawn.
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View|string => (ConsoleV2::shell() || ConsoleV2::frame()) && auth()->check()
                ? view('filament.v2.send-feedback') : ''))
            // labels_v2: the label editor and Delete's question, opened from the sidebar, Settings › Labels and a row's menu.
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View|string => auth()->check() && LabelsV2::on() ? view('filament.v2.label-windows') : ''))
            ->profile(EditProfile::class, isSimple: false)
            // The avatar menu: the top bar draws its own (filament.shell.user-menu, since v1.7: who you are, Upgrade or
            // Plan & usage, Settings, the theme, the admin panel for staff, Sign out); these items are Filament's copy.
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->label('Settings')->icon(Heroicon::OutlinedCog6Tooth),
                Action::make('planAndUsage')->label('Plan & usage')->icon(Heroicon::OutlinedCreditCard)
                    ->url(fn (): string => EditProfile::settingsUrl('plan')),
                Action::make('workspace')->label('Workspace')->icon(Heroicon::OutlinedUserGroup)
                    ->visible(fn (): bool => WorkspaceSettings::canAccess())
                    ->url(fn (): string => WorkspaceSettings::getUrl(panel: 'app')),
                Action::make('adminPanel')->label('Admin panel')->icon(Heroicon::OutlinedShieldCheck)
                    ->visible(fn (): bool => StaffAccess::isStaff())
                    ->url(fn (): string => Filament::getPanel('admin')->getUrl() ?? '/app'),
                'logout' => fn (Action $action): Action => $action->label('Sign out'),
            ])
            // Confirming one's email: required since v1.5 Phase 4 (an unconfirmed account sees only "Confirm your
            // email", and the apps' sign-in answers 403 email_not_verified); people-only share links need it too.
            ->emailVerification(EmailVerificationPrompt::class, isRequired: true)
            // A new address takes effect once the link sent to it is opened: nobody takes an address they do not read.
            ->emailChangeVerification()
            // Optional TOTP 2FA with one-time recovery codes: offered in the profile, not forced at login. Since the
            // launch check only a code of about now (30 seconds either side), not Filament's 4 minutes either side, so a
            // guess has 3 right answers, not 17 (the apps' sign-in uses this provider too, TwoFactorCodes).
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable()->brandName(Brand::name())->codeWindow(1),
            ], isRequired: false)
            ->revealablePasswords(true)
            ->defaultThemeMode(ThemeMode::System)
            // The phone's design (docs/DESIGN_SYSTEM.md): slate, Inter, its radii and spacing, and since launch (2.3) the
            // brand's teal as the accent (tokens/); built by Vite.
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors([
                'primary' => Palette::ACCENT,
                'gray' => Palette::SLATE,
                'danger' => Palette::RED,
                'warning' => Palette::AMBER,
                'success' => Palette::GREEN,
                'info' => Palette::TEAL,
            ])
            // Narrow screens get the phone's bottom bar; the sidebar stays one tap away behind the menu button.
            ->renderHook(PanelsRenderHook::BODY_END, self::here(fn (): View => view(ConsoleV2::shell() ? 'filament.v2.bottom-nav' : 'filament.bottom-nav')))
            // Self-hosted font and initials avatars: the console asks no third-party host for anything.
            ->font('Inter', provider: LocalInterFontProvider::class)
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // Ctrl / Cmd + K: pages, recordings (title and transcript) and projects.
            ->globalSearch(CommandPalette::class)
            ->globalSearchKeyBindings(['mod+k'])
            ->globalSearchFieldSuffix(fn (): string => Shell::paletteKeys())
            // 240 px by default, 200–320 by dragging its edge, a 64 px rail when folded: the person's own (P4.1).
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth(fn (): string => Shell::sidebarWidth())
            ->collapsedSidebarWidth(Shell::RAIL_WIDTH.'px')
            // The everyday pages sit ungrouped at the top, like the phone's tabs; the rest below.
            ->navigationGroups([
                // Since v1.9 (L8): for the people the live_assist flag is on for; its name as ca_names says for them.
                NavigationGroup::make(fn (): string => AssistName::key('Call Assistant')),
                NavigationGroup::make('More'),
                NavigationGroup::make('System'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // Since v1.8 P6.3: the sign-up page with an invitation sends no referrer.
                NoReferrerOnInvites::class,
            ])
            // Since v2.1: signed out, the visitor's language (picked on the sign-in page, else the browser's); also for
            // the sign-in form's own requests. Signed in, ConsoleLanguage decides.
            ->middleware([VisitorLanguage::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                // B20: the current workspace is checked on every page and Livewire request.
                EnsureWorkspaceMember::class,
                // Since v1.5: an account being deleted reaches only "Keep my account".
                AccountGate::class,
                // Since v1.6 (P2.7): during maintenance customers see the pause page.
                EnsureAppAvailable::class,
                // Since v2.0 (ui_v2.shell): the console's language, English unless the person chose Urdu.
                ConsoleLanguage::class,
            ], isPersistent: true);
    }
}
