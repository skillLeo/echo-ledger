<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\Notice;
use App\Http\Middleware\EnsureFreshStaffSignIn;
use App\Http\Middleware\ThrottleCountFirst;
use App\Http\Requests\BlockEmailChangeRequest;
use App\Http\Requests\ConfirmEmailChangeRequest;
use App\Mail\SecurityChangeMail;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientKeyterm;
use App\Models\Credential;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\ProviderDeletion;
use App\Models\Recording;
use App\Models\Screen;
use App\Models\Setting;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Accounts\AccountSessions;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\ErasedPeople;
use App\Services\Accounts\KnownBrowsers;
use App\Services\Accounts\LeakedPasswordCheck;
use App\Services\ActionBadge;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistAskAi;
use App\Services\Assist\AssistPrepAi;
use App\Services\Assist\AssistReportAi;
use App\Services\Assist\ClaudeAssistAskAi;
use App\Services\Assist\ClaudeAssistPrepAi;
use App\Services\Assist\ClaudeAssistReportAi;
use App\Services\Assist\Http\Ai\LiveModels;
use App\Services\Assist\Http\Ai\ModelGateway;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\AuditLog;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ClientAi\LineFinder;
use App\Services\CredentialVault;
use App\Services\Deletions\ClosedAfterRestore;
use App\Services\Deletions\DeletedKinds;
use App\Services\Deletions\RestoredAccounts;
use App\Services\Deletions\Silence;
use App\Services\Documents\DocumentReader;
use App\Services\Documents\PdfTool;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\PromoCodes;
use App\Services\Health\ErrorAlerts;
use App\Services\Health\ReservedFileStore;
use App\Services\Health\ServerHealth;
use App\Services\Health\Uptime;
use App\Services\Health\WatchedSmtpTransport;
use App\Services\InterfaceFlags;
use App\Services\Library\LibraryFacets;
use App\Services\MailSettings;
use App\Services\Passkeys;
use App\Services\RecordingCipher;
use App\Services\Screens\ClaudeScreenDescriber;
use App\Services\Screens\ScreenDescriber;
use App\Services\SettingsRepository;
use App\Services\Storage\ObjectStorageDisk;
use App\Services\Storage\S3Adapter;
use App\Services\Storage\StorageBanners;
use App\Services\Storage\StorageMeter;
use App\Services\Titles\ClaudeTitleWriter;
use App\Services\Titles\TitleWriter;
use App\Services\TranscriptionSpeed;
use App\Services\Usage\AiClient;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\TranscriptConverter;
use App\Services\Workspaces\Workspaces;
use App\Stt\SttManager;
use App\Support\Brand;
use App\Support\EmailAddress;
use App\Support\FailedJobs;
use App\Support\IpNetwork;
use App\Support\ReservedAddress;
use App\Support\ServerNames;
use App\Support\Translation\IsolatingTranslator;
use BladeUI\Icons\Factory as IconFactory;
use Filament\Actions\Action;
use Filament\Auth\Http\Requests\BlockEmailChangeVerificationRequest;
use Filament\Auth\Http\Requests\EmailChangeVerificationRequest;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use League\Flysystem\Filesystem;
use Livewire\Livewire;
use RuntimeException;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /** Seconds the leaked-password check waits for Have I Been Pwned before it lets the password through. */
    public const PASSWORD_LEAK_TIMEOUT = 3;

    public function register(): void
    {
        // No error remembers what its functions were given (a title, a transcript): its trace goes into the log and `failed_jobs`.
        ini_set('zend.exception_ignore_args', '1');
        $this->app->extend('queue.failer', static fn (FailedJobProviderInterface $failer): FailedJobProviderInterface => $failer instanceof DatabaseUuidFailedJobProvider
            ? new FailedJobs(app('db'), (string) config('queue.failed.database'), (string) config('queue.failed.table')) : $failer);
        // Every route's `throttle` counts a request before it compares, so a burst gets 429 from the request past the limit on.
        $this->app->bind(ThrottleRequests::class, ThrottleCountFirst::class);
        // Since v1.9 (L0) the product's name has one place (config/echoledger.php `brand`): what reads `app.name` (Laravel
        // and its packages) reads it too. Cookie and cache names come from APP_NAME in the .env file and do not change.
        config(['app.name' => Brand::name()]);
        // Since 2.0 (B8): in Urdu and Arabic every :replacement of a translated line is a Unicode isolate, so names and
        // numbers inside right-to-left sentences keep their direction (IsolatingTranslator). Other languages unchanged.
        $this->app->extend('translator', fn (Translator $translator): IsolatingTranslator => IsolatingTranslator::from($translator));
        // Since v1.6.1 every toast is a Notice: a target to open, Dismiss, the timer bar, swipe (docs/DESIGN_SYSTEM.md
        // "Notices"). Filament makes its notifications through the container, so every Notification::make() is one.
        $this->app->bind(FilamentNotification::class, Notice::class);
        // Since 2.0.0-l: "Block" in the notice of an email change also ends a change asked for in an app (EmailChange).
        $this->app->bind(BlockEmailChangeVerificationRequest::class, BlockEmailChangeRequest::class);
        // The leaked-password check (Password::defaults() below) waits at most PASSWORD_LEAK_TIMEOUT seconds, then lets the
        // password through: a slow or missing answer never stops someone setting one. Laravel's own waits 30 seconds and
        // reports the failure with a trace; LeakedPasswordCheck logs one line without it.
        $this->app->extend(UncompromisedVerifier::class, fn (): LeakedPasswordCheck => new LeakedPasswordCheck($this->app->make(HttpFactory::class), self::PASSWORD_LEAK_TIMEOUT));
        // Since the security review of 2.0.0-l: a change confirmed by the console's link tells the old address too.
        $this->app->bind(EmailChangeVerificationRequest::class, ConfirmEmailChangeRequest::class);
        // PIN-01: the console's own pin as an icon by name (`el-pin`), for what takes only a name (an empty table's
        // icon, a place). The same path as <x-el.v2.icon name="pin"> (PinGlyphsTest keeps them one).
        // Once: the factory may be resolved again (a test booting the app anew), and a second "el" set is refused.
        $this->callAfterResolving(IconFactory::class, function (IconFactory $icons): void {
            if (! array_key_exists('el', $icons->all())) {
                $icons->add('el', ['path' => resource_path('svg/el'), 'prefix' => 'el']);
            }
        });
        // Scoped = fresh per request and per queued job (no stale settings/secrets across jobs).
        $this->app->scoped(SettingsRepository::class);
        // Since launch: a database that came out of a backup keeps the site closed, as `artisan down` does, until what was
        // deleted since was deleted in it too (echoledger:after-restore).
        $this->app->extend(MaintenanceMode::class, static fn (MaintenanceMode $mode): ClosedAfterRestore => new ClosedAfterRestore($mode));
        $this->app->scoped(CredentialVault::class);
        // Settings → Email (since v1.5): the stored SMTP server replaces the .env one once the mailer is made, and
        // before each queued email, so a long-running worker sends with the latest save.
        $this->app->singleton(MailSettings::class);
        $this->app->afterResolving('mail.manager', function (mixed $manager): void {
            if ($manager instanceof MailManager) {
                // Every mail of the site says how it ended (MailWatch: a red line in Admin while the site cannot send mail).
                WatchedSmtpTransport::useIn($manager);
                $this->app->make(MailSettings::class)->apply($manager);
            }
        });
        // Whatever is asked of the AI company ends at a limit, so nobody gets a client of its package but from there.
        AiClient::only($this->app);
        // "Show as" views come from the Claude API; tests swap in a fake.
        $this->app->bind(TranscriptConverter::class, ClaudeTranscriptConverter::class);
        // Client workspaces (v1.4) ask Claude through one interface; tests swap in a fake.
        $this->app->bind(ClientAi::class, ClaudeClientAi::class);
        $this->app->bind(LineFinder::class, ClaudeClientAi::class);
        $this->app->bind(AssistReportAi::class, ClaudeAssistReportAi::class);
        // Get ready (V23-14): its model calls, and the shared document reader reads PDFs and photos through them.
        $this->app->bind(AssistPrepAi::class, ClaudeAssistPrepAi::class);
        $this->app->bind(DocumentReader::class, fn ($app) => $app->make(AssistPrepAi::class));
        $this->app->bind(AssistAskAi::class, ClaudeAssistAskAi::class);
        // Live Assist's HTTP mode (1.9.0-q): its models, and the prompt pack its requests are made from.
        $this->app->bind(ModelGateway::class, LiveModels::class);
        $this->app->singleton(PromptBuilder::class, fn (): PromptBuilder => PromptBuilder::shipped());
        // Screen moments (v1.5) are read by Claude Haiku through one interface; tests swap in a fake.
        $this->app->bind(ScreenDescriber::class, ClaudeScreenDescriber::class);
        $this->app->bind(TitleWriter::class, ClaudeTitleWriter::class);
        // Caches each member's role for one request (C9: no query per table row).
        $this->app->scoped(Workspaces::class);
        $this->app->scoped(SttManager::class);
        $this->app->scoped(InterfaceFlags::class);
        $this->app->scoped(TranscriptionSpeed::class);
        $this->app->bind(RecordingCipher::class, fn (): RecordingCipher => RecordingCipher::fromConfig());
    }

    /**
     * Every link this server makes starts with one of its names (ServerNames): the one a request came to, or APP_URL for
     * any other Host and outside a request. Local and tests keep the request's address: a phone on the desk reaches a
     * laptop by its IP.
     */
    public static function useAppUrl(Application $app): void
    {
        if (! $app->environment('local') && ! $app->runningUnitTests()) {
            ServerNames::useRoot(ServerNames::current());
        }
    }

    public function boot(): void
    {
        self::useAppUrl($this->app);

        // The alarms' own file (config/cache.php `alerts`).
        Cache::extend('reserved-file', fn ($app, array $config) => Cache::repository(new ReservedFileStore($config['path'])));

        // One plan read per request while it is handled (a page asks about many features; forget() after a plan
        // change reaches it), one bell number (the bell and Activity's menu item) and one storage banner (the banner
        // and the "Storage full" sheet); outside a request (a queued job, a command) each use reads afresh.
        Event::listen(RouteMatched::class, function (): void {
            $this->app->instance(Entitlements::class, $this->app->build(Entitlements::class)->forRequest());
            $this->app->instance(ActionBadge::class, (new ActionBadge)->forRequest());
            $this->app->instance(StorageBanners::class, (new StorageBanners)->forRequest());
        });
        Event::listen(RequestHandled::class, function (): void {
            $this->app->forgetInstance(Entitlements::class);
            $this->app->forgetInstance(ActionBadge::class);
            $this->app->forgetInstance(StorageBanners::class);
        });
        // A notification made, read or removed within the request changes the bell's number, and so does a recording
        // that starts or stops waiting for the person's choice. Many changed in one query say so themselves.
        DatabaseNotification::saved(ActionBadge::changed(...));
        DatabaseNotification::deleted(ActionBadge::changed(...));
        CaptureSession::saved(ActionBadge::changed(...));
        CaptureSession::deleted(ActionBadge::changed(...));

        // The interface flags (since 2.0.0-a), decided with Pennant.
        InterfaceFlags::define();

        // A device's token stops working once the device is Expired (90 days without a call, as the devices list says),
        // not only at its own end (device_token_days); such tokens are removed every day (routes/console.php).
        Sanctum::authenticateAccessTokensUsing(static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
            && (! $token->tokenable instanceof Device || $token->tokenable->status() !== Device::EXPIRED));

        // `php artisan about` says whether this PHP has what the server needs (W-INC-1124; echoledger:health in full).
        AboutCommand::add('Server health', static function (): array {
            $result = app(ServerHealth::class)->check();

            return [
                'PHP extensions' => $result['missing'] === [] ? 'all loaded' : 'missing: '.implode(', ', $result['missing']),
                'Recordings cipher' => $result['cipher'] === null ? 'works' : 'fails: '.$result['cipher'],
                'PDF reader (qpdf)' => app(PdfTool::class)->version() ?? 'not found (Get ready refuses PDFs)',
            ];
        });

        // Pages and emails write the product's name as @brand (since v1.9, L0), read when they are shown.
        Blade::directive('brand', static fn (): string => '<?php echo e(\App\Support\Brand::name()); ?>');

        // RECORDINGS_DRIVER=s3 (config/filesystems.php). Laravel's own s3 driver needs the AWS SDK, which is not installed.
        Storage::extend('s3-compatible', function ($app, array $config): ObjectStorageDisk {
            foreach (['key', 'secret', 'region', 'bucket'] as $name) {
                if (trim((string) ($config[$name] ?? '')) === '') {
                    throw new RuntimeException('RECORDINGS_S3_'.strtoupper($name).' is not set.');
                }
            }
            $adapter = new S3Adapter($config['bucket'], $config['region'], $config['key'], $config['secret'], $config['endpoint'] ?? null, (bool) ($config['path_style'] ?? false));

            return new ObjectStorageDisk(new Filesystem($adapter), $adapter, $config);
        });

        // C9: outside production a relation loaded lazily on a model from a list of several (an N+1 query) throws,
        // so every test that renders a list catches a missing eager load. Production only loads lazily.
        Model::preventLazyLoading(! $this->app->isProduction());

        // docs/API.md returns single resources unwrapped ({"id": …}); Laravel would otherwise wrap them in {"data": …}.
        JsonResource::withoutWrapping();

        // A client's documents may be up to 20 MB on the console too, and a prep's files as large as PrepLimits takes
        // them (the page words a larger one as the prep does); Livewire's own uploads stop at 12 MB.
        $kilobytes = max(ClientWorkspace::MAX_FILE_BYTES / 1024, (int) config('assist_prep.file_mb', 20) * 1024, (int) config('assist_prep.photo_mb', 10) * 1024);
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.$kilobytes]]);

        // The security centre's audit log (B16).
        AuditLog::listen();
        // Since launch: what is deleted, ended or taken back is noted outside the database too, for after a restore from a
        // backup; while that is done again (echoledger:after-restore) nobody is written to, and no email goes to an address
        // that an account had before (RestoredAccounts).
        DeletedKinds::listen();
        Silence::listen();
        RestoredAccounts::listen();
        // The activity centre (B18).
        ActivityFeed::listen();
        // Since STO-B: every person's storage counter follows each upload and delete.
        StorageMeter::listen();
        // Since 2.0.0-p: the Library's filter counts are read again once a recording of the person changes.
        LibraryFacets::listen();
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            // Filament's mails for changing an email are queued notifications.
            if (in_array($event->job->payload()['data']['commandName'] ?? null, [SendQueuedMailable::class, SendQueuedNotifications::class], true)) {
                app(MailSettings::class)->apply();
            }
        });
        // An email's links point to the main name, whichever name the person used when it was asked for.
        Event::listen(MessageSending::class, fn (MessageSending $event) => ServerNames::mailOnMain($event->message));
        // Our test accounts have addresses that no mail server takes (example.com, .test): nothing is sent there.
        ReservedAddress::listen();
        // Since the deploy preflight: each queue's worker marks itself alive as it waits for jobs (Uptime::workerBeat).
        // Void and never throwing: the worker pauses when a Looping listener answers false, and stops on an error.
        Event::listen(Looping::class, static function (Looping $event): void {
            try {
                Uptime::workerBeat($event->queue);
            } catch (Throwable) {
                // A beat that could not be written (the cache down) is simply missing; the preflight says so.
            }
        });
        // A deploy's optimize:clear empties the cache, the beats with it: they are kept across the clear, so /healthz and
        // the preflight do not say the scheduler or a worker stopped until its next beat (Uptime::holdBeats).
        Event::listen('cache:clearing', static fn () => Uptime::holdBeats());
        Event::listen('cache:cleared', static fn () => Uptime::putBackBeats());
        // The ids of an erased account's last jobs too, for the days they still have (ErasedPeople::holdWaited).
        Event::listen('cache:clearing', static fn () => ErasedPeople::holdWaited());
        Event::listen('cache:cleared', static fn () => ErasedPeople::putBackWaited());
        // Since QA-H10: a queued job that failed for good is told off the server too (ErrorAlerts), one time: the error of each
        // of its tries is the job's own, so it is no second problem.
        Event::listen(JobFailed::class, fn (JobFailed $event) => ErrorAlerts::failedJob($event->job->resolveName(), $event->exception));
        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => ErrorAlerts::jobError($event->exception));
        // Since v1.5: a console sign-in from a browser the account has not used before emails the account.
        Event::listen(Login::class, [KnownBrowsers::class, 'handle']);
        // When and how this session signed in: the admin panel opens on a recent sign-in only.
        Event::listen(Login::class, [EnsureFreshStaffSignIn::class, 'signedIn']);
        // Since the security review of 2.0.0-l: signing in again after "Put my address back" ends its lock at 24 hours.
        Event::listen(Login::class, fn (Login $event) => $event->user instanceof User ? EmailChange::resetCompleted($event->user) : null);
        // "Forgot password?" is how someone takes an account back (Filament's reset page fires this): whoever else was in
        // it is out, on browsers, devices and connected apps. Changing the password on the profile keeps the rest.
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                // Since QA-H03 its passkeys and its Google link go too, staff's as well (each stands in for the password),
                // and the account holder gets an email that names them.
                $removed = app(Passkeys::class)->removeAll($event->user);
                // Google too: an intruder may have linked their own Google account. Linking it again asks for proof.
                $googleUnlinked = $event->user->google_id !== null;
                if ($googleUnlinked) {
                    $event->user->forceFill(['google_id' => null])->save();
                    app(AuditLog::class)->record('google_unlinked', $event->user->id, $event->user, 'Google unlinked with the password reset');
                }
                app(AccountSessions::class)->signOutEverywhere($event->user);
                // Since the security review of 2.0.0-l: the reset after "Put my address back" ends its lock (at 24 hours).
                EmailChange::resetCompleted($event->user);
                Mail::to($event->user->email)->locale($event->user->preferredLocale())->queue(new SecurityChangeMail(SecurityChangeMail::PASSWORD_RESET, '',
                    EditProfile::settingsUrl('security'), removedPasskeys: $removed, googleUnlinked: $googleUnlinked));
            }
        });
        // The account emails carry text people typed (a note, a title, a workspace or device name): with secured
        // encoding a "[link](…)" in it stays text, so nobody can put their own link in an email this server signs.
        Markdown::withSecuredEncoding();

        // A dialog's main button says what it does: the action's own name ("Invite", "Move to project"), never
        // Filament's generic "Submit" or "Confirm". An action that names its button keeps that name.
        Action::configureUsing(static function (Action $action): void {
            $action->modalSubmitActionLabel(static fn (Action $action): ?string => rtrim((string) $action->getLabel(), ' ….') ?: null);
        });

        // A table's row actions have a column heading a screen reader says ("Actions", in the console's language;
        // W-229, axe empty-table-header): the word is visually hidden, and theme.css keeps the column as narrow as
        // the empty heading Filament draws without it (.el-actions-heading), so nothing moves on screen.
        // A table's filter button shows its active-filter count as a badge (none while it is 0, see the theme), and its
        // accessible name carries that number, so voice control finds it by what it shows (WCAG 2.5.3). A table that
        // sets its own button keeps it.
        Table::configureUsing(static function (Table $table): void {
            $table->recordActionsColumnLabel(static fn (): Htmlable => new HtmlString('<span class="el-actions-heading">'.e(__('Actions')).'</span>'))
                ->filtersTriggerAction(static fn (Action $action, Table $table): Action => $action
                    ->extraAttributes(static fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                    ->label(static fn (): string => __('Filters, :count active', ['count' => $table->getActiveFiltersCount()])));
        });

        // Times are stored in UTC and shown in the signed-in person's zone, else the site's (read lazily: no query at boot).
        FilamentTimezone::set(fn (): string => app(SettingsRepository::class)->consoleTimezone());

        // Console passwords: 12 characters with letters and numbers, and not one known from a data leak (Settings, the
        // reset page and the apps' PUT /api/account/password all validate with Password::default();
        // `echoledger:make-admin` keeps its 12-character minimum). The leak check sends only the first 5 characters of
        // the password's SHA-1 hash to Have I Been Pwned (k-anonymity) and compares the rest here.
        Password::defaults(static fn (): Password => Password::min(12)->letters()->numbers()->uncompromised());

        // Short, stable morph names: tokens and Livewire payloads never carry PHP class names.
        Relation::enforceMorphMap([
            'user' => User::class,
            'device' => Device::class,
            'device_pairing_code' => DevicePairingCode::class,
            'client' => Client::class,
            'client_keyterm' => ClientKeyterm::class,
            'capture_session' => CaptureSession::class,
            'recording' => Recording::class,
            'transcript' => Transcript::class,
            'setting' => Setting::class,
            'credential' => Credential::class,
            'webhook_event' => WebhookEvent::class,
            'usage_ledger_entry' => UsageLedgerEntry::class,
            'provider_deletion' => ProviderDeletion::class,
            'screen' => Screen::class,
        ]);

        // Since launch (SW-21): the console's own downloads, per person. Audio and screen pictures are many small
        // requests (a recording page loads every thumbnail, a player asks in ranges); a transcript export builds a file;
        // a meeting pack builds a ZIP or a print page with every screen. "For AI" has its own start limit (AiExports).
        RateLimiter::for('console-media', fn (Request $request) => Limit::perMinute(600)->by('console-media:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('console-export', fn (Request $request) => Limit::perMinute(30)->by('console-export:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('console-pack', fn (Request $request) => Limit::perMinute(10)->by('console-pack:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Since QA-H10: an outside uptime monitor asks every minute or five; 30 a minute per address is plenty.
        RateLimiter::for('healthz', fn (Request $request) => Limit::perMinute(30)->by('healthz:'.$request->ip()));
        RateLimiter::for('device', fn (Request $request) => Limit::perMinute(240)->by('device:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Since 2.0.0-r (BE-03): Retry all asks every device of the person; 6 a minute per device is plenty.
        RateLimiter::for('retry-all', fn (Request $request) => Limit::perMinute(6)->by('retry-all:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Since v1.9 (L1): the Live Assist relay reports every suggestion; a busy relay sends a few a second.
        RateLimiter::for('assist-relay', fn (Request $request) => Limit::perMinute(3000)->by('assist-relay:'.$request->ip()));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(600)->by('upload:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('stt-token', fn (Request $request) => Limit::perMinute(30)->by('stt:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // ADM-01: a device reports a refused live session once per attempt; past 12 a minute for one device, or 24 for one
        // account however many devices it signs in, its reports are dropped (429).
        RateLimiter::for('stt-refusals', function (Request $request): array {
            $device = $request->user();

            return [
                Limit::perMinute(12)->by('stt-refusals:'.($device?->getAuthIdentifier() ?? $request->ip())),
                Limit::perMinute(24)->by('stt-refusals-account:'.($device instanceof Device ? $device->user_id : $request->ip())),
            ];
        });
        // Since v1.8 (contract 1.8.0-e): "Transcribe" on one audio-only recording, 30 a minute per device.
        RateLimiter::for('transcribe', fn (Request $request) => Limit::perMinute(30)->by('transcribe:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // A device check is sent by hand; ten an hour is plenty for one device.
        // Since v1.8 P6.3: invitations and invite links from the apps, per person, as the console's 20 an hour.
        RateLimiter::for('invites', fn (Request $request) => Limit::perHour(20)->by('invites:'.(($u = $request->user()) instanceof Device ? 'u'.$u->user_id : ($u?->getAuthIdentifier() ?? $request->ip()))));
        RateLimiter::for('device-report', fn (Request $request) => Limit::perHour(10)->by('device-report:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('share-check', fn (Request $request) => Limit::perHour(30)->by('share-check:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Since v1.8: one report per call a device saw but did not record; sixty an hour is far more than a day of calls.
        RateLimiter::for('missed-recording', fn (Request $request) => Limit::perHour(60)->by('missed-recording:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by('search:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Ask costs money on every question: at most 20 a minute for a device.
        // Per person, whichever of their devices asks (each answer is a model call on their allowance).
        // Since v2.0 the console's Ask page counts in the same bucket: a signed-in person is 'u' and their id too.
        RateLimiter::for('ask', fn (Request $request) => Limit::perMinute(20)->by('ask:'.(($u = $request->user()) instanceof Device ? 'u'.$u->user_id
            : ($u instanceof User ? 'u'.$u->id : $request->ip()))));
        // Get ready (V23-14): building and correcting, and adding files and voice notes, per person on all their devices.
        foreach (['build', 'upload'] as $kind) {
            RateLimiter::for('assist-prep-'.$kind, fn (Request $request) => Limit::perMinute((int) config('assist_prep.per_minute.'.$kind, 10))
                ->by('assist-prep-'.$kind.':'.(($u = $request->user()) instanceof Device ? 'u'.$u->user_id : $request->ip())));
        }
        // Show on my phone (V23-33): a phone token per person, on all their devices; enough for a phone that asks every
        // few seconds while it waits for the computer's session.
        RateLimiter::for('assist-companion', fn (Request $request) => Limit::perMinute((int) config('assist.companion_per_minute', 30))
            ->by('assist-companion:'.(($u = $request->user()) instanceof Device ? 'u'.$u->user_id : $request->ip())));
        // Send to a teammate: 30 sends an hour per person, whichever of their devices sends (an email goes to each address).
        RateLimiter::for('send', function (Request $request) {
            $device = $request->user();

            return Limit::perHour(30)->by('send:'.($device instanceof Device ? $device->user_id : $request->ip()));
        });
        RateLimiter::for('share', fn (Request $request) => Limit::perMinute(120)->by('share:'.$request->ip()));
        // A share link's password: 10 tries a minute per network (an IPv6 address by its /64; the link's 30 wrong ones an
        // hour from every address together: PublicShareController). The link's token is kept hashed in the counter's name.
        RateLimiter::for('share-password', fn (Request $request) => Limit::perMinute(10)->by('share-pw:'.IpNetwork::of((string) $request->ip()).'|'.hash('sha256', (string) $request->route('token'))));
        // Request links (v1.5): no account, so every upload call is counted per network (an IPv4 address, or an IPv6
        // address's /64: IpNetwork), chunks of a few MB each.
        // Their answer has a code like the API's (since 2.0.0-cc): the page tells it from the link's other refusals.
        $requestTooMany = fn (Request $request, array $headers) => response()->json(['message' => 'Too Many Attempts.', 'code' => 'rate_limited'], 429, $headers);
        RateLimiter::for('request-upload', fn (Request $request) => Limit::perMinute(300)->by('request:'.IpNetwork::of((string) $request->ip()))->response($requestTooMany));
        RateLimiter::for('pairing', fn (Request $request) => Limit::perMinute(5)->by('pair:'.$request->ip()));
        RateLimiter::for('passkey', fn (Request $request) => Limit::perMinute(20)->by('passkey:'.$request->ip()));
        // Signing in with an account (since v1.5, docs/API.md): the password route answers its own code when throttled,
        // as it does after 5 failures for one email; the browser sign-in's code exchange and its approval page.
        // The sign-in limits count a network: an IPv4 address as it is, an IPv6 address by its /64 (IpNetwork).
        $network = fn (Request $request): string => IpNetwork::of((string) $request->ip());
        RateLimiter::for('auth-password', fn (Request $request) => Limit::perMinute(5)->by('auth-pw:'.$network($request))
            ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Too many sign-in attempts. Try again later.', 'code' => 'too_many_attempts'], 429, $headers)));
        RateLimiter::for('auth-token', fn (Request $request) => Limit::perMinute(10)->by('auth-token:'.$request->ip()));
        // Since v1.6: the email-code sign-in. Asking about an address: 10 a minute per IP address and 5 per address, so
        // probing many addresses is slow; the codes have their own limits per address and IP address (EmailCodes).
        $email = fn (Request $request): string => hash('sha256', EmailAddress::normalize((string) $request->input('email')));
        RateLimiter::for('auth-start', fn (Request $request) => [
            Limit::perMinute(10)->by('auth-start:'.$network($request)),
            Limit::perMinute(5)->by('auth-start-email:'.$email($request)),
        ]);
        RateLimiter::for('auth-code', fn (Request $request) => Limit::perMinute(10)->by('auth-code:'.$network($request)));
        RateLimiter::for('auth-code-verify', fn (Request $request) => [
            Limit::perMinute(10)->by('auth-verify:'.$network($request)),
            Limit::perMinute(10)->by('auth-verify-email:'.$email($request)),
        ]);
        // Since v1.6: a person's own transcription key, checked with Groq each time: 10 an hour per person.
        RateLimiter::for('transcription-key', function (Request $request) {
            $device = $request->user();

            return Limit::perHour(10)->by('transcription-key:'.($device instanceof Device ? $device->user_id : $request->ip()));
        });
        // Since v1.6: upgrade requests, 5 a day per person (whichever device asks).
        // Promo codes (v1.6.2): against guessing, 10 a minute per person and 30 an hour per network.
        RateLimiter::for('promo-check', function (Request $request) {
            $device = $request->user();

            return [
                Limit::perMinute(PromoCodes::PER_MINUTE)->by('promo-check:user:'.($device instanceof Device ? $device->user_id : $request->ip())),
                Limit::perHour(PromoCodes::PER_HOUR_PER_IP)->by('promo-check:ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('upgrade-request', function (Request $request) {
            $device = $request->user();

            return Limit::perDay(5)->by('upgrade-request:'.($device instanceof Device ? $device->user_id : $request->ip()));
        });
        // Since v1.7: payment receipts, "paid" and cancel together, 20 an hour and 60 a day per person.
        RateLimiter::for('upgrade-payment', function (Request $request) {
            $device = $request->user();
            $who = $device instanceof Device ? (string) $device->user_id : $request->ip();

            return [
                Limit::perHour(20)->by('upgrade-payment:hour:'.$who),
                Limit::perDay(60)->by('upgrade-payment:day:'.$who),
            ];
        });
        RateLimiter::for('auth-sign-up', fn (Request $request) => Limit::perMinute(10)->by('auth-sign-up:'.$network($request)));
        RateLimiter::for('device-sign-in', fn (Request $request) => Limit::perMinute(30)->by('device-sign-in:'.$request->ip()));
        // The public account pages (since v1.5): /account/delete and the export download.
        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(30)->by('account:'.$request->ip()));
        // PARITY 95: each console tab asks every 30 seconds while browser notifications are on; per person, a few tabs' worth.
        RateLimiter::for('browser-notify', fn (Request $request) => Limit::perMinute(20)->by('browser-notify:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Every console and admin action is a POST to Livewire's update route: counted per person when signed in, per
        // network for guests (the sign-in pages), so a script cannot run actions at will (echoledger.livewire_*).
        RateLimiter::for('livewire', fn (Request $request) => ($id = $request->user()?->getAuthIdentifier()) !== null
            ? Limit::perMinute((int) config('echoledger.livewire_updates_per_minute', 600))->by('livewire:user:'.$id)
            : Limit::perMinute((int) config('echoledger.livewire_guest_updates_per_minute', 300))->by('livewire:network:'.IpNetwork::of((string) $request->ip())));
        Livewire::setUpdateRoute(fn (array $handle, string $path) => Route::post($path, $handle)->middleware(['web', 'throttle:livewire']));
        // Since 2.0.0-l (docs/API.md "Account and security from the apps"): per person, whichever of their devices asks.
        $person = fn (Request $request): string => ($u = $request->user()) instanceof Device ? 'u'.$u->user_id : (string) ($u?->getAuthIdentifier() ?? $request->ip());
        foreach (['account-name' => 10, 'account-avatar' => 10, 'account-email' => 3, 'account-email-code' => 5, 'account-password' => 5,
            'account-two-factor' => 10, 'account-passkeys' => 10, 'account-proof-code' => 5] as $name => $perHour) {
            RateLimiter::for($name, fn (Request $request) => Limit::perHour($perHour)->by($name.':'.$person($request)));
        }
        // PR-H08: ratings and reports of AI answers, per person, whichever of their devices sends them.
        // The console's Ask page counts in the same bucket: a signed-in person is 'u' and their id too.
        RateLimiter::for('ai-feedback', fn (Request $request) => Limit::perMinute(30)->by('ai-feedback:'.(($u = $request->user()) instanceof Device ? 'u'.$u->user_id
            : ($u instanceof User ? 'u'.$u->id : $request->ip()))));
        // Since 2.0.0-w (B5): changes to a person's call rules, from all their devices together.
        RateLimiter::for('call-rules', fn (Request $request) => Limit::perMinute(60)->by('call-rules:'.$person($request)));
        // Since 2.0.0-cg: changes to a person's sidebar, from all their devices together.
        RateLimiter::for('sidebar', fn (Request $request) => Limit::perMinute(60)->by('sidebar:'.$person($request)));
        // Sign in with Google (since v1.5): the redirect, Google's answer and the "confirm it is you" step.
        RateLimiter::for('google', fn (Request $request) => Limit::perMinute(20)->by('google:'.$request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(300)->by('hook:'.$request->ip()));
        // The public site (since v1.5): the landing and downloads pages, the apps' update manifests and sign-in options.
        // One network can be many people (mobile carriers and offices share an address), so the pages have room for them
        // all; an app's file is large, so files keep 60 a minute, counted apart from the pages.
        RateLimiter::for('site', fn (Request $request) => $request->routeIs('downloads.file')
            ? Limit::perMinute(60)->by('site-files:'.IpNetwork::of((string) $request->ip()))
            : Limit::perMinute((int) config('echoledger.site_requests_per_minute', 300))->by('site:'.IpNetwork::of((string) $request->ip())));
    }
}
