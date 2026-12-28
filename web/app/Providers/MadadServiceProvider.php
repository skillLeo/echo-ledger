<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\AccountGate;
use App\Http\Middleware\EnsureConsoleAccess;
use App\Http\Middleware\EnsureMadadOpen;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\EnsurePlatformAvailable;
use App\Http\Middleware\EnsureWorkspaceMember;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\MadadPublicPage;
use App\Http\Middleware\OwnWindow;
use App\Http\Middleware\RecordAppVersion;
use App\Http\Middleware\RefuseUnsavedCalls;
use App\Http\Middleware\TouchDevice;
use App\Http\Middleware\VerifyAssistRelay;
use App\Models\CaptureSession;
use App\Models\ClientAgreementLink;
use App\Models\ClientFile;
use App\Models\RequestUpload;
use App\Models\Transcript;
use App\Services\Madad\Agreed\AgreedDays;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\AgreementNotices;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Reading\ReadPapers;
use App\Services\Madad\Sending\WaitingPages;
use App\Services\Madad\Voice\ClaudeVoiceModel;
use App\Services\Madad\Voice\VoiceModel;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LogicException;

/**
 * The doors for the addresses Madad adds (docs/MADAD_API.md). Each card keeps its own file in routes/madad:
 * `<card>.api.php` for the apps, `<card>.web.php` for the signed-in web pages, `<card>.relay.php` for the relay and
 * `<card>.public.php` for a page opened by a link, without sign-in. The file's ending gives its addresses their place and
 * their locks, the ones today's addresses of that kind stand behind (routes/api.php, routes/web.php), so a card cannot
 * forget one. While the doors are shut (config madad.open) no file is read and none of the addresses exists.
 * tests/Feature/Madad/MadadRoutesTest.php checks every address behind them.
 */
final class MadadServiceProvider extends ServiceProvider
{
    /**
     * What each kind of file stands behind. An app address names its right itself (`abilities:…`), as each needs its own.
     *
     * @var array<string, array{prefix: string, as: string, middleware: list<string>, excluded_middleware?: list<string>}>
     */
    public const DOORS = [
        'api' => ['prefix' => 'api/madad', 'as' => 'api.madad.', 'middleware' => [EnsureMadadOpen::class, 'api', 'auth:sanctum', EnsureNotSuspended::class,
            TouchDevice::class, RecordAppVersion::class, EnsurePlatformAvailable::class, RefuseUnsavedCalls::class, 'throttle:device']],
        // Check and Send in a window of the app (AG-17): the door, for whoever has the address, and what is behind it, with the locks of the
        // web's door, where InWindow stands in place of its sign-in. Before 'web', as their names begin like its own.
        'door' => ['prefix' => 'madad/window', 'as' => 'madad.door.', 'middleware' => [EnsureMadadOpen::class, OwnWindow::class, 'web', 'throttle:console-media']],
        'window' => ['prefix' => 'madad/window', 'as' => 'madad.window.', 'middleware' => [EnsureMadadOpen::class, OwnWindow::class, 'web', InWindow::class,
            'verified:filament.app.auth.email-verification.prompt', EnsureWorkspaceMember::class, EnsureConsoleAccess::class, AccountGate::class, 'throttle:madad-window']],
        'web' => ['prefix' => 'madad', 'as' => 'madad.', 'middleware' => [EnsureMadadOpen::class, 'web', 'auth:web', AuthenticateSession::class,
            'verified:filament.app.auth.email-verification.prompt', EnsureWorkspaceMember::class, EnsureConsoleAccess::class, AccountGate::class, 'throttle:console-media']],
        // The limit first: a flood of bad signatures is turned away before any of them is worked out.
        'relay' => ['prefix' => 'api/internal/madad', 'as' => 'api.internal.madad.', 'middleware' => [EnsureMadadOpen::class, 'api', 'throttle:assist-relay', VerifyAssistRelay::class]],
        // Outside everything else, so a refusal of any kind gets its one page and its headers. No session and no cookie:
        // the link in the address is the only key, so there is nothing another site could make a browser send along.
        'public' => ['prefix' => 'm', 'as' => 'public.madad.', 'middleware' => [MadadPublicPage::class.':{card}', EnsureMadadOpen::class, 'web'],
            'excluded_middleware' => [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]],
    ];

    public function register(): void
    {
        $this->app->bind(FactModel::class, ClaudeFactModel::class);
        $this->app->bind(VoiceModel::class, ClaudeVoiceModel::class);
    }

    public function boot(): void
    {
        RateLimiter::for('madad-window', static fn (Request $request): Limit => Limit::perMinute(600)->by(InWindow::counts($request))); // as many as on the web
        Event::listen(ResponseReceived::class, [CompanyRoom::class, 'heard']); // the companies' "too many" also counts for calls
        // Calls and papers are read for facts once their words are there, or are other ones; each looks first whether Madad is open.
        Transcript::saved(ReadForFacts::wordsSaved(...));
        CaptureSession::updated(ReadForFacts::callChanged(...));
        CaptureSession::forceDeleted(ReadForFacts::callErased(...));
        ClientFile::saved(ReadPapers::saved(...));
        ClientFile::deleted(static fn (ClientFile $paper) => ReadPapers::gone($paper));
        // The last yes to a page after a call makes its PDF.
        ClientAgreementLink::updated(AgreedPapers::answered(...));
        RequestUpload::saved(ReadPapers::sent(...));
        // Every night each page after a call is read whole: a press or a version that somebody changed in the database is told to the admins.
        $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) => config('madad.open') !== true ? null
            : $schedule->call(static fn () => app(AgreementNotices::class)->broken(PageRows::broken()))->dailyAt('04:10')->name('madad-pages-are-whole')->withoutOverlapping(60));
        // Every hour: pages that went out and wait ask their owner, never the other person.
        $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) => config('madad.open') !== true ? null
            : $schedule->call(static fn () => app(WaitingPages::class)->ask())->hourlyAt(20)->name('madad-pages-that-wait')->withoutOverlapping(30));
        // Every hour: a day on a page that both sides said yes to is today, where its owner is. Only the owner is told.
        $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) => config('madad.open') !== true ? null
            : $schedule->call(static fn () => app(AgreedDays::class)->ring())->hourlyAt(25)->name('madad-agreed-days')->withoutOverlapping(30));
        // With the routes cached (php artisan route:cache) they are read from there, as the door was when it was made.
        if (config('madad.open') === true && ! $this->app->routesAreCached()) {
            self::load(base_path('routes/madad'));
        }
    }

    /** Reads every card's file in [$folder], each behind the locks of its kind. */
    public static function load(string $folder): void
    {
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            if (preg_match('/^([A-Z]{2}-\d{2}[a-z]?)\.('.implode('|', array_keys(self::DOORS)).')\.php$/', basename($file), $name) !== 1) {
                throw new LogicException(basename($file).' is not named <card>.<kind>.php, with one of the kinds '.implode(', ', array_keys(self::DOORS)).'.');
            }
            $door = self::DOORS[$name[2]];
            Route::group(['middleware' => str_replace('{card}', $name[1], $door['middleware'])] + $door, $file);
        }
    }
}
