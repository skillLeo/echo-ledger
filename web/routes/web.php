<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Http\Controllers\AccountPageController;
use App\Http\Controllers\AdminAiExportController;
use App\Http\Controllers\AdminExportController;
use App\Http\Controllers\AdminMediaController;
use App\Http\Controllers\AdminPackController;
use App\Http\Controllers\AdminSubmissionZipController;
use App\Http\Controllers\AiExportDownloadController;
use App\Http\Controllers\AppLinksController;
use App\Http\Controllers\Auth\DeviceSignInController;
use App\Http\Controllers\Auth\EmailRestoreController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\JoinController;
use App\Http\Controllers\BrowserNotificationsController;
use App\Http\Controllers\BrowserTimezoneController;
use App\Http\Controllers\CardCheckoutController;
use App\Http\Controllers\CheckFileController;
use App\Http\Controllers\ConsoleUploadController;
use App\Http\Controllers\DownloadsController;
use App\Http\Controllers\LegacyConsoleRedirect;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\NoticeOpenController;
use App\Http\Controllers\PasskeyLoginController;
use App\Http\Controllers\PaymentProofMediaController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\RequestLinkPageController;
use App\Http\Controllers\ScreenMediaController;
use App\Http\Controllers\ServerHealthController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\StudentEmailController;
use App\Http\Controllers\WorkspaceSwitchController;
use App\Http\Middleware\AccountGate;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureConsoleAccess;
use App\Http\Middleware\EnsureWorkspaceMember;
use App\Http\Middleware\LimitRequestSends;
use App\Http\Middleware\NoReferrerOnInvites;
use App\Http\Middleware\VisitorLanguage;
use App\Services\Passkeys;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Console routes outside Filament's pages check what the panel's own pages check (since v1.5): a session the password
// change has ended, a confirmed email, the current workspace, and an account being deleted reaching only "Keep my account".
$consoleVerified = 'verified:filament.app.auth.email-verification.prompt';
$console = ['auth:web', AuthenticateSession::class, $consoleVerified, EnsureWorkspaceMember::class, EnsureConsoleAccess::class, AccountGate::class];

// The public site (since v1.5): the landing page, the downloads page, the legal pages and the apps' update manifests (docs/API.md
// "Public pages and app downloads"). Nothing here shows anyone's data; throttled per IP.
Route::middleware('throttle:site')->group(function (): void {
    // Since v2.1 the site's pages, in the visitor's language (English or Urdu, VisitorLanguage): Home and Downloads,
    // Pricing (for every visitor unless echoledger.site.pricing is off; the new design has its own), Refund, Contact,
    // About and Security; since PR-H01 the Interview coach.
    Route::middleware(VisitorLanguage::class)->group(function (): void {
        Route::get('/', [SiteController::class, 'home'])->name('site.home');
        Route::get('/downloads', [DownloadsController::class, 'page'])->name('downloads');
        Route::get('/pricing', [SiteController::class, 'pricing'])->name('site.pricing');
        // Since PR-H01: Live Assist, the interview and meeting coach.
        Route::get('/interview-coach', [SiteController::class, 'interviewCoach'])->name('site.interview-coach');
        Route::get('/refund', [SiteController::class, 'refund'])->name('site.refund');
        Route::get('/contact', [SiteController::class, 'contact'])->name('site.contact');
        Route::get('/about', [SiteController::class, 'about'])->name('site.about');
        Route::get('/security', [SiteController::class, 'security'])->name('site.security');
    });
    Route::permanentRedirect('/refund-policy', '/refund')->name('site.refund-policy');
    // QA-H06/H14: the addresses people try for help reach Contact; the sitemap, robots.txt and security.txt (RFC 9116).
    Route::permanentRedirect('/support', '/contact')->name('site.support');
    Route::permanentRedirect('/help', '/contact')->name('site.help');
    Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('site.sitemap');
    Route::get('/robots.txt', [SiteController::class, 'robots'])->name('site.robots');
    Route::get('/.well-known/security.txt', [SiteController::class, 'securityTxt'])->name('site.security-txt');
    // The legal pages (drafts for review), linked from the site, the console and the apps.
    Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
    // Since v1.6: the sign-up page's short address (docs/API.md "Sign-up and sign-in with an email code").
    Route::get('/sign-up', [SiteController::class, 'signUp'])->name('sign-up');
    Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
    Route::get('/downloads/android.json', [DownloadsController::class, 'android'])->name('downloads.android');
    Route::get('/downloads/desktop.json', [DownloadsController::class, 'desktop'])->name('downloads.desktop');
    Route::get('/downloads/files/{name}', [DownloadsController::class, 'file'])
        ->where('name', '[A-Za-z0-9][A-Za-z0-9._-]{0,119}')
        ->name('downloads.file');
});

// W-INC-1124: the web PHP's own check for deploy/check-php.sh, ok or not (ServerHealthController). Throttled per IP.
Route::get('/health/php', ServerHealthController::class)->middleware('throttle:site')->name('health.php');

// Since v1.6 (P2.1) the app lives at /app and /admin is the staff panel: the app's old addresses under /admin go to the
// same page under /app (LegacyConsoleRedirect; a good signed link is signed again for its new address).
Route::get('/admin/{path}', LegacyConsoleRedirect::class)
    ->where('path', '('.implode('|', LegacyConsoleRedirect::PATHS).')(/.*)?')
    ->middleware('throttle:site')->name('legacy.console');

// Settings (since v1.7) took over the account page and the security centre: their old addresses go to the same place
// there, for good (301), a ?tab= of the old account page to its new page.
Route::get('/app/profile', function (Request $request) {
    $pages = ['profile' => 'profile', 'sign-in' => 'security', 'devices' => 'devices', 'notifications' => 'notifications', 'preferences' => 'appearance',
        'plan' => 'plan', 'key' => 'transcription-key', 'privacy' => 'privacy'];

    return redirect(EditProfile::settingsUrl($pages[(string) $request->query('tab')] ?? null), 301);
})->middleware('throttle:site')->name('legacy.profile');
Route::get('/app/security', fn () => redirect(EditProfile::settingsUrl('security'), 301))->middleware('throttle:site')->name('legacy.security');
// Since 2.0.0-l: the stable link the desktop app opens to add a passkey, wherever Settings keeps them (the console's
// sign-in page comes first when the browser is not signed in, then the page itself).
Route::get('/app/settings/security/passkeys', fn () => redirect(EditProfile::settingsUrl('security', 'security.passkeys')))
    ->middleware('throttle:site')->name('app.passkeys');

// Android App Links (v1.5): the phone app opens this server's /s/, /p/ and /r/ links itself when it is installed.
Route::get('/.well-known/assetlinks.json', AppLinksController::class)->name('app-links');
// WebAuthn related origins: the names whose pages may use this server's passkeys, asked of the relying party's host
// when a page on another name signs in with one (Passkeys::origins()).
Route::get('/.well-known/webauthn', fn () => response()->json(['origins' => Passkeys::origins()], 200,
    ['Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES))->name('passkey-origins');

// Decrypted playback for the admin transcript player (HTTP Range supported).
Route::get('/admin-media/recordings/{recording}', AdminMediaController::class)
    ->middleware([...$console, 'throttle:console-media'])
    ->name('admin.recordings.stream');

// Screen moments (v1.5): a picture or thumbnail from the signed link the API hands out (30 minutes, no token), and on
// the console for the workspace's own recordings. The signed link is fetched by apps that keep no cookies, so like the
// API's signed audio it runs without the web group: no session is started or saved and no cookie is set.
Route::get('/screen-media/{screen}/{variant}', [ScreenMediaController::class, 'signed'])
    ->whereUlid('screen')->whereIn('variant', ['image', 'thumb'])
    ->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:uploads'])->name('screens.media');
Route::get('/admin-media/screens/{screen}/{variant}', [ScreenMediaController::class, 'console'])
    ->whereUlid('screen')->whereIn('variant', ['image', 'thumb'])
    ->middleware([...$console, 'throttle:console-media'])->name('admin.screens.media');

// Payment receipts (since v1.7): the person's own, on the console; anyone else's id is 404 (PaymentProofMediaController).
Route::get('/account-media/payment-proofs/{proof}/{variant}', PaymentProofMediaController::class)
    ->whereUlid('proof')->whereIn('variant', ['thumb', 'full'])
    ->middleware([...$console, 'throttle:account'])->name('account.payment-proofs');

// Card payments (behind the card_payments flag): Pay by card on the person's own plan request goes to Freemius's checkout;
// anyone else's request, and every one while the flag is off for them, is 404 (CardCheckoutController).
Route::post('/app/settings/plan/requests/{request}/card', CardCheckoutController::class)
    ->whereUlid('request')->middleware([...$console, 'throttle:account'])->name('upgrade.card-checkout');

// Console exports of a transcript (download; `html` opens for printing to PDF).
Route::get('/admin-export/transcripts/{transcript}/{format}', AdminExportController::class)
    ->middleware([...$console, 'throttle:console-export'])
    ->name('admin.transcripts.export');

// Export → Meeting pack (v1.5): the transcript with its screens; `html` opens with a Print button, `zip` downloads.
Route::get('/admin-export/sessions/{session}/pack/{format}', AdminPackController::class)
    ->whereUlid('session')->whereIn('format', ['html', 'zip'])
    ->middleware([...$console, 'throttle:console-pack'])
    ->name('admin.sessions.pack');

// Download → For AI, with screens (since 2.1, AIX-01): the transcript and its screens as a ZIP or a PDF for AI tools.
Route::get('/admin-export/sessions/{session}/ai/{format}', AdminAiExportController::class)
    ->whereUlid('session')->whereIn('format', ['zip', 'pdf'])
    ->middleware($console)
    ->name('admin.sessions.ai-export');

// Download all on a request link's submission (since 2.0.0-cc): its message and originals, for the link's maker while
// request_messages is on; one ZIP at a time for each person (AdminSubmissionZipController). Why there is none is said in the
// account's language.
Route::get('/admin-export/submissions/{submission}/zip', AdminSubmissionZipController::class)
    ->whereUlid('submission')->middleware([...$console, AccountLanguage::class, 'throttle:console-export'])
    ->name('admin.submissions.zip');

// Library → Upload: the browser's chunked, resumable uploads (the devices' chunk path, behind the console session). Its
// answers are said on the page, so in the account's language: AccountLanguage, as ConsoleLanguage answers only in the panel.
Route::middleware(['auth:web', AuthenticateSession::class, $consoleVerified, EnsureWorkspaceMember::class, EnsureConsoleAccess::class.':full', AccountGate::class, AccountLanguage::class, 'throttle:uploads'])
    ->prefix('/admin-upload/recordings')->name('admin.uploads.')->group(function (): void {
        Route::post('/', [ConsoleUploadController::class, 'store'])->name('store');
        Route::get('/{recording}', [ConsoleUploadController::class, 'show'])->name('show');
        Route::post('/{recording}/chunks/{index}', [ConsoleUploadController::class, 'chunk'])->whereNumber('index')->name('chunk');
        Route::post('/{recording}/complete', [ConsoleUploadController::class, 'complete'])->name('complete');
        Route::delete('/{recording}', [ConsoleUploadController::class, 'destroy'])->name('destroy');
    });

// Share links (view-only): the token is the only key, so every route is throttled per IP. A people-only link goes by who
// is signed in, so a session the password change has ended counts for nobody here either. The pages read in the
// visitor's language (VisitorLanguage), or a signed-in person's own (AccountLanguage), as the request page does.
Route::middleware([AuthenticateSession::class, 'throttle:share', VisitorLanguage::class, AccountLanguage::class])->group(function (): void {
    Route::get('/s/{token}', [PublicShareController::class, 'show'])->name('share.show');
    Route::post('/s/{token}', [PublicShareController::class, 'unlock'])->middleware('throttle:share-password')->name('share.unlock');
    Route::get('/s/{token}/audio', [PublicShareController::class, 'audio'])->name('share.audio');
    Route::get('/s/{token}/download', [PublicShareController::class, 'download'])->name('share.download');
    // A project's link (v1.5): its recordings, each opening as /s/ would.
    Route::get('/p/{token}', [PublicShareController::class, 'project'])->name('share.project');
    Route::post('/p/{token}', [PublicShareController::class, 'unlockProject'])->middleware('throttle:share-password')->name('share.project.unlock');
    Route::get('/p/{token}/{session}', [PublicShareController::class, 'projectSession'])->whereUlid('session')->name('share.project.session');
    Route::get('/p/{token}/{session}/audio', [PublicShareController::class, 'projectAudio'])->whereUlid('session')->name('share.project.audio');
    Route::get('/p/{token}/{session}/download', [PublicShareController::class, 'projectDownload'])->whereUlid('session')->name('share.project.download');
});

// Whether a PDF of an agreed page is the original (docs/MADAD_API.md, AG-10). Its address stands in every such PDF. Nobody signs
// in and nothing is kept, so it has no session and no cookie; 404 while the pages after a call are on for nobody.
Route::middleware('throttle:share')->withoutMiddleware('web')->group(function (): void {
    Route::get('/check', [CheckFileController::class, 'show'])->name('papers.check');
    Route::post('/check', [CheckFileController::class, 'check'])->name('papers.check.file');
});

// Request links (v1.5): a public page where anyone with the link sends files (no account), chunked like Upload. The page
// reads in the visitor's language (VisitorLanguage), or a signed-in person's own (AccountLanguage), as sign-in does.
Route::get('/r/{token}', [RequestLinkPageController::class, 'show'])->middleware(['throttle:share', VisitorLanguage::class, AccountLanguage::class])->name('request.show');
// Since 2.0.0-cc a message page's send token, after the anti-bot check.
Route::post('/r/{token}/sends', [RequestLinkPageController::class, 'send'])->middleware(['throttle:request-upload', LimitRequestSends::class.':start'])->name('request.sends');
// Counted apart from the starts (LimitRequestSends); 100 a day per link besides (RequestSubmissions).
Route::post('/r/{token}/submissions', [RequestLinkPageController::class, 'submit'])
    ->middleware(['throttle:request-upload', LimitRequestSends::class.':send'])->name('request.submissions');
Route::middleware('throttle:request-upload')->prefix('/r/{token}/files')->name('request.files.')->group(function (): void {
    Route::post('/', [RequestLinkPageController::class, 'store'])->name('store');
    Route::post('/{upload}/chunks/{index}', [RequestLinkPageController::class, 'chunk'])->whereNumber('index')->name('chunk');
    Route::post('/{upload}/complete', [RequestLinkPageController::class, 'complete'])->name('complete');
});

// Sign in with Google (v1.5): Socialite's redirect and callback, then "confirm it is you" when Google's address matches
// an account not linked yet, or the account has two-step sign-in. Throttled per IP. A session the password change has
// ended links nothing and confirms nothing here.
Route::middleware([AuthenticateSession::class, VisitorLanguage::class, AccountLanguage::class, 'throttle:google'])->prefix('/auth/google')->name('auth.google.')->group(function (): void {
    Route::get('/redirect', [GoogleController::class, 'redirect'])->name('redirect');
    Route::get('/callback', [GoogleController::class, 'callback'])->name('callback');
    Route::get('/confirm', [GoogleController::class, 'confirmForm'])->name('confirm');
    Route::post('/confirm', [GoogleController::class, 'confirm'])->name('confirm.store');
    // A new address: "I am 18 or older", then its account is made.
    Route::get('/adult', [GoogleController::class, 'adultForm'])->name('adult');
    Route::post('/adult', [GoogleController::class, 'adult'])->name('adult.store');
});

// Your account (v1.5): /account/delete without the app (Google Play links to it), and the "Export my data" link.
// Workspace invitations (v1.5): a signed link for one address, 7 days, once.
Route::middleware([AuthenticateSession::class, VisitorLanguage::class, AccountLanguage::class, 'signed', 'throttle:account', NoReferrerOnInvites::class])->group(function (): void {
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    // Since the pre-launch audit through AccountGate: a suspended account, or one being deleted, joins nothing.
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->middleware(['auth:web', AccountGate::class])->name('invitations.accept');
});

// Invite links (v1.8 P6.3): "Join Acme on EchoLedger"; the token is the secret, so no signature.
Route::middleware([AuthenticateSession::class, VisitorLanguage::class, AccountLanguage::class, 'throttle:account', NoReferrerOnInvites::class])->group(function (): void {
    Route::get('/join/{token}', [JoinController::class, 'show'])->name('join.show');
    // From here on the link is in the session, encrypted (App\Services\Accounts\JoinSession): no token in an address.
    Route::get('/join', [JoinController::class, 'resume'])->name('join.resume');
    Route::post('/join', [JoinController::class, 'accept'])->middleware(['auth:web', AccountGate::class])->name('join.accept');
});

// A notification of the bell opened (since v1.6.1): marked read, then where it is about. Only the person's own.
Route::get('/notices/{notification}/open', NoticeOpenController::class)
    ->middleware(['auth:web', AuthenticateSession::class, $consoleVerified, EnsureWorkspaceMember::class, AccountGate::class, 'throttle:account'])->name('notices.open');

// The console page's check for browser notifications (PARITY 95): the person's own items, while they have them on.
Route::get('/notices/browser', BrowserNotificationsController::class)
    ->middleware(['auth:web', AuthenticateSession::class, $consoleVerified, EnsureWorkspaceMember::class, AccountGate::class, AccountLanguage::class, 'throttle:browser-notify'])->name('notices.browser');

// The browser's time zone, sent once by a console page while the person has none (BrowserTimezone).
Route::post('/account/timezone', BrowserTimezoneController::class)
    ->middleware(['auth:web', AuthenticateSession::class, 'throttle:account'])->name('account.timezone');

// The console's workspace switcher (v1.5): only a workspace the person belongs to.
Route::post('/admin-workspaces/{workspace}/switch', WorkspaceSwitchController::class)->whereNumber('workspace')
    ->middleware(['auth:web', AuthenticateSession::class, $consoleVerified, EnsureWorkspaceMember::class, AccountGate::class, 'throttle:account'])->name('admin.workspaces.switch');

Route::middleware([AuthenticateSession::class, 'throttle:account'])->group(function (): void {
    Route::get('/account/delete', [AccountPageController::class, 'deletePage'])->middleware([VisitorLanguage::class, AccountLanguage::class])->name('account.delete');
    Route::post('/account/delete', [AccountPageController::class, 'delete'])->middleware(['auth:web', AccountGate::class, AccountLanguage::class])->name('account.delete.store');
    // "Email me a code", for an account with no password and no two-step: only its button sends one, never the page.
    Route::post('/account/delete/code', [AccountPageController::class, 'sendCode'])->middleware(['auth:web', AccountGate::class, AccountLanguage::class])->name('account.delete.code');
});
// Since the security review of 2.0.0-l: the old address's "Put my address back" after an email change; signed, 7 days,
// no sign-in (whoever changed the address may hold the account). The link shows a page; its button does it.
Route::middleware(['signed', 'throttle:account', VisitorLanguage::class, AccountLanguage::class])->group(function (): void {
    Route::get('/account/email/restore/{user}', [EmailRestoreController::class, 'show'])->whereNumber('user')->name('account.email.restore');
    Route::post('/account/email/restore/{user}', [EmailRestoreController::class, 'restore'])->whereNumber('user')->name('account.email.restore.store');
});
// Since PR-H06: the student offer's link from the university inbox; signed, 24 hours, for the account that asked,
// signed in. The link shows a page; its button confirms the address (StudentEmailController).
Route::middleware([AuthenticateSession::class, 'signed', 'throttle:account'])->group(function (): void {
    Route::get('/student/confirm/{user}', [StudentEmailController::class, 'show'])->whereNumber('user')->name('student.confirm');
    Route::post('/student/confirm/{user}', [StudentEmailController::class, 'confirm'])->whereNumber('user')->name('student.confirm.store');
});
// Signed for its 24 hours and fetched without a session, as the apps download it too.
Route::get('/account/export/{export}/download', [AccountPageController::class, 'download'])
    ->whereUlid('export')->withoutMiddleware('web')->middleware(['signed', 'throttle:account'])->name('account.export.download');
// For AI, with screens (since 2.1, AIX-01): a large recording's export, made on the queue, by its signed 24-hour link.
Route::get('/ai-exports/{export}/download', AiExportDownloadController::class)
    ->whereUlid('export')->withoutMiddleware('web')->middleware(['signed', 'throttle:account'])->name('ai-exports.download');

// The apps' browser sign-in (v1.5, docs/API.md "Signing in with an account"): PKCE S256, the approval page behind the
// console's sign-in, then the app's echoledger://signed-in link with a one-time code. With the console's session check:
// a session it has ended (the password changed since) gets the sign-in here too. In the reader's language.
Route::middleware([AuthenticateSession::class, 'throttle:device-sign-in', VisitorLanguage::class, AccountLanguage::class])->group(function (): void {
    Route::get('/device/sign-in', [DeviceSignInController::class, 'show'])->name('device.sign-in');
    Route::post('/device/sign-in', [DeviceSignInController::class, 'approve'])->middleware('auth:web')->name('device.sign-in.approve');
});

// Passkey sign-in on the console login page (B16): a challenge, then the signed answer. Throttled per IP. Since v2.1
// its answers read in the visitor's language, as the sign-in page does (VisitorLanguage).
Route::middleware(['guest:web', 'throttle:passkey', VisitorLanguage::class])->group(function (): void {
    Route::post('/passkeys/login/options', [PasskeyLoginController::class, 'options'])->name('passkeys.login.options');
    Route::post('/passkeys/login', [PasskeyLoginController::class, 'login'])->name('passkeys.login');
});
