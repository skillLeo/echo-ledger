<?php

declare(strict_types=1);

use App\Http\Controllers\Connector\ApproveController;
use App\Http\Controllers\Connector\AuthorizeController;
use App\Http\Controllers\Connector\ConfirmController;
use App\Http\Controllers\Connector\RegisterController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\RequireMcpAudience;
use App\Http\Middleware\VisitorLanguage;
use App\Mcp\Servers\EchoLedgerServer;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Laravel\Passport\Http\Middleware\CheckToken;

/*
| The Claude and ChatGPT connector (since v1.5, docs/API.md "Claude and ChatGPT connector"). Discovery and dynamic
| client registration through laravel/mcp's routes; of Passport's routes only the authorization-code flow and the token
| route (Passport's own loader is off, App\Providers\ConnectorServiceProvider); the MCP server behind a person's token.
| The consent routes carry the console's session check: a session it has ended (the password changed since) gets the
| sign-in here too, not a consent page that would leave a connection behind. They read in the person's account language
| (AccountLanguage), and signed out in the visitor's (VisitorLanguage, which leaves a signed-in person alone).
*/

Route::middleware('throttle:oauth-discovery')->group(fn () => Mcp::oauthRoutes(registration: false));
Route::post('/oauth/register', RegisterController::class)->middleware('throttle:oauth-register')->name('mcp.oauth.register');

Route::get('/oauth/authorize', [AuthorizeController::class, 'authorize'])
    ->middleware(['web', AuthenticateSession::class, 'throttle:oauth-consent', VisitorLanguage::class, AccountLanguage::class])->name('passport.authorizations.authorize');
Route::middleware(['web', 'auth:web', AuthenticateSession::class, 'throttle:oauth-consent', VisitorLanguage::class, AccountLanguage::class])->group(function (): void {
    // Since the QA-H03 follow-up: Allow needs "Confirm it's you" from the last 10 minutes (ConfirmController).
    Route::post('/oauth/authorize', [ApproveController::class, 'approve'])->name('passport.authorizations.approve');
    Route::post('/oauth/authorize/confirm', ConfirmController::class)->name('connector.confirm');
    Route::post('/oauth/authorize/code', [ConfirmController::class, 'sendCode'])->name('connector.code');
    Route::delete('/oauth/authorize', [DenyAuthorizationController::class, 'deny'])->name('passport.authorizations.deny');
});
Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])->middleware('throttle:oauth-token')->name('passport.token');

Mcp::web('/mcp', EchoLedgerServer::class)
    ->middleware(['auth:api', CheckToken::using(Registrar::OAUTH_SCOPE), RequireMcpAudience::class, 'throttle:mcp'])
    ->name('mcp');
