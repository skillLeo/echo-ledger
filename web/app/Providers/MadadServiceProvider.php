<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\AccountGate;
use App\Http\Middleware\EnsureConsoleAccess;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\EnsurePlatformAvailable;
use App\Http\Middleware\EnsureWorkspaceMember;
use App\Http\Middleware\RecordAppVersion;
use App\Http\Middleware\TouchDevice;
use App\Http\Middleware\VerifyAssistRelay;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * The one door for the addresses Madad adds (docs/MADAD_API.md). Each card keeps its own file in routes/madad:
 * `<card>.api.php` for the apps, `<card>.web.php` for the signed-in web pages, `<card>.relay.php` for the relay. The
 * file's ending gives its addresses their place and their locks, the ones today's addresses of that kind stand behind
 * (routes/api.php, routes/web.php), so a card cannot forget one. The door is shut (config madad.open): no file is read
 * and none of the addresses exists. tests/Feature/Madad/MadadRoutesTest.php checks every address behind it.
 */
final class MadadServiceProvider extends ServiceProvider
{
    /**
     * What each kind of file stands behind. An app address names its right itself (`abilities:…`), as each needs its own.
     *
     * @var array<string, array{prefix: string, as: string, middleware: list<string>}>
     */
    public const DOORS = [
        'api' => ['prefix' => 'api/madad', 'as' => 'api.madad.', 'middleware' => ['api', 'auth:sanctum', EnsureNotSuspended::class, TouchDevice::class,
            RecordAppVersion::class, EnsurePlatformAvailable::class, 'throttle:device']],
        'web' => ['prefix' => 'madad', 'as' => 'madad.', 'middleware' => ['web', 'auth:web', AuthenticateSession::class,
            'verified:filament.app.auth.email-verification.prompt', EnsureWorkspaceMember::class, EnsureConsoleAccess::class, AccountGate::class, 'throttle:console-media']],
        // The limit first: a flood of bad signatures is turned away before any of them is worked out.
        'relay' => ['prefix' => 'api/internal/madad', 'as' => 'api.internal.madad.', 'middleware' => ['api', 'throttle:assist-relay', VerifyAssistRelay::class]],
    ];

    public function boot(): void
    {
        // With the routes cached (php artisan route:cache) they are read from there, as the door was when it was made.
        if (config('madad.open') === true && ! $this->app->routesAreCached()) {
            self::load(base_path('routes/madad'));
        }
    }

    /** Reads every card's file in [$folder], each behind the locks of its kind. */
    public static function load(string $folder): void
    {
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            if (preg_match('/^[A-Z]{2}-\d{2}[a-z]?\.('.implode('|', array_keys(self::DOORS)).')\.php$/', basename($file), $name) !== 1) {
                throw new LogicException(basename($file).' is not named <card>.api.php, <card>.web.php or <card>.relay.php.');
            }
            Route::group(self::DOORS[$name[1]], $file);
        }
    }
}
