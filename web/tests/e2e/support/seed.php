<?php

declare(strict_types=1);

/*
 * Test data for the end-to-end suite (local only).
 *
 *   php tests/e2e/support/seed.php fresh <project> <project> …
 *
 * Refuses to run unless the app points at the local e2e SQLite file. "fresh" rebuilds that database and seeds the
 * super admin with the demo library. Then it turns on the switches customers have at launch, and gives every Playwright
 * project its own Pro customer (with the demo library) and Free customer, plus customers that one journey each changes:
 * "guard" for security (two-step sign-in, sign out everywhere), "buyer" for plans (it ends on Pro), "styler" for
 * appearance and "sweep" for the sweep that opens every page, menu and dialog (both Pro, with the demo library), and
 * "uploader" for upload (Pro, without it) and "librarian" for the Library, which deletes and restores recordings (Pro,
 * with it). So projects and journeys running side by side never change each other's data. "ownAdmin" is a super admin that
 * only the sign-in journey uses, for its wrong authenticator code. The addresses go to tests/e2e/.state/accounts.json.
 */

use App\Models\Plan;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\RecordingIngestor;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\Workspaces;
use Database\Seeders\ConsoleTourSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
if (! app()->environment('local') || config('database.default') !== 'sqlite' || realpath($database) !== realpath($root.'/database/e2e.sqlite')) {
    fwrite(STDERR, "seed.php runs only on the local e2e database (database/e2e.sqlite, APP_ENV=local)\n");
    exit(1);
}

$args = array_slice($argv, 1);
// Signed-in tests ask for their codes from 127.0.0.1, which soon meets the limit on codes per network an hour: the
// suite forgets where its earlier codes came from before it asks for another (the limit itself has its own test).
if (($args[0] ?? null) === 'forget-code-ips') {
    DB::table('email_codes')->whereNotNull('ip')->update(['ip' => null]);
    exit(0);
}
// A test that adds a passkey starts from none on its account: a kept database (E2E_KEEP_DATA=1) still has the keys
// earlier runs added, and a longer list moves the page in its picture.
if (($args[0] ?? null) === 'forget-passkeys') {
    DB::table('passkeys')->whereIn('user_id', User::query()->where('email', (string) ($args[1] ?? ''))->pluck('id'))->delete();
    exit(0);
}
if (($args[0] ?? null) === 'fresh') {
    array_shift($args);
    Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true]);
    Artisan::call('db:seed', ['--class' => ConsoleTourSeeder::class, '--force' => true]);
}
$projects = $args === [] ? ['local'] : $args;
// Readers no longer wait for the writer (kept in the file).
DB::statement('PRAGMA journal_mode=WAL');

// The switches as customers have them at launch: the new console, admin and website, and Call Assistant with its card,
// prep, names and tiers. E2E_SCREEN_HELP=1 adds screen help (off at launch) for the extra pass; E2E_ROW_MENU=1 adds the
// Library's row menu (row_menu_v2, off at launch) for its pass of known-bugs. E2E_MADAD=1, which also opens Madad's door
// (playwright.config.ts), adds its People & projects for the sweep.
$flags = app(InterfaceFlags::class);
$launch = [...InterfaceFlags::CONSOLE, 'ui_v2.admin', 'ui_v2.website', InterfaceFlags::LIVE_ASSIST, 'ca_card_v2', 'ca_prep_v2', InterfaceFlags::CA_NAMES, InterfaceFlags::CA_TIERS];
if (getenv('E2E_SCREEN_HELP') === '1') {
    $launch[] = InterfaceFlags::CA_SCREEN_HELP;
}
if (getenv('E2E_ROW_MENU') === '1') {
    $launch[] = InterfaceFlags::ROW_MENU_V2;
}
if (getenv('E2E_MADAD') === '1') {
    $launch[] = InterfaceFlags::MD_PEOPLE;
}
foreach (array_unique($launch) as $flag) {
    $flags->set($flag, true, 0, [], [], 'everyone');
}

// Cloudflare's published Turnstile test keys: the widget always passes (developers.cloudflare.com/turnstile/troubleshooting/testing).
app(CredentialVault::class)->put('turnstile', 'site_key', '1x00000000000000000000AA');
app(CredentialVault::class)->put('turnstile', 'secret_key', '1x0000000000000000000000000000000AA');

// Sign-up open to anyone, as at launch.
app(SettingsRepository::class)->set('signup.mode', 'anyone');
// Every project signs up from 127.0.0.1: room for all of them (the server's default is 5 a day per network).
app(SettingsRepository::class)->set('signup.per_ip_day', 1000);

$password = 'e2e-customer-pass-123';
$adminPassword = 'e2e-owner-pass-123';
$adminTotp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
$plans = Plan::query()->pluck('id', 'name');
$owner = User::query()->where('is_super_admin', true)->firstOrFail();
// The admin panel asks every admin for a second step. A new hash would end the sessions the suite has signed in, so the
// password is set only when it differs.
if ($owner->getAppAuthenticationSecret() !== $adminTotp) {
    $owner->saveAppAuthenticationSecret($adminTotp);
}
if (! Hash::check($adminPassword, $owner->password)) {
    $owner->forceFill(['password' => $adminPassword])->save();
}

/** A customer; with the demo library the seeders (which fill the super admin's) run with the flag moved from every admin to them. */
$customer = function (string $email, string $name, string $plan, string $language, bool $library) use ($password, $plans): array {
    $user = User::query()->firstOrNew(['email' => $email]);
    $user->name = $name;
    if (! $user->exists || ! Hash::check($password, $user->password)) {
        $user->password = $password;
    }
    $user->email_verified_at ??= now();
    $user->consent_seen_at ??= now();
    $prefs = is_array($user->console_preferences) ? $user->console_preferences : [];
    $prefs['shell']['app_language'] = $language;
    $user->console_preferences = $prefs;
    $user->save();
    if (! $user->workspaces()->exists()) {
        app(Workspaces::class)->createFor($user);
    }
    $user->workspaces()->first()?->forceFill(['plan_id' => $plans[$plan]])->save();
    // Every customer starts on the design customers get at launch (a test may have switched back to classic).
    if ($user->ui_design !== null || $user->ui_classic) {
        app(InterfaceFlags::class)->setDesign($user, null);
    }

    if ($library) {
        $admins = User::query()->where('is_super_admin', true)->get();
        $admins->each(fn (User $admin): bool => $admin->forceFill(['is_super_admin' => false])->save());
        $user->forceFill(['is_super_admin' => true])->save();
        try {
            app(DemoSeeder::class)->run(app(RecordingIngestor::class));
            app(ConsoleTourSeeder::class)->run();
        } finally {
            $user->forceFill(['is_super_admin' => false])->save();
            $admins->each(fn (User $admin): bool => $admin->forceFill(['is_super_admin' => true])->save());
        }
    }

    return ['email' => $user->email, 'password' => $password, 'name' => $user->name, 'id' => $user->id];
};

$names = [
    ['Sara Ahmed', 'Hina Malik', 'Zara Iqbal', 'Omar Sheikh', 'Nadia Qureshi', 'Kamran Butt', 'Imran Shah', 'Tariq Hussain'],
    ['Ali Raza', 'Bilal Khan', 'Usman Tariq', 'Ayesha Noor', 'Sana Mirza', 'Fahad Javed', 'Maryam Aziz', 'Rabia Anwar'],
];
$accounts = ['admin' => ['email' => $owner->email, 'password' => $adminPassword, 'totp' => $adminTotp, 'name' => $owner->name, 'id' => $owner->id], 'flags' => array_values(array_unique($launch)), 'projects' => []];
foreach ($projects as $project) {
    $language = str_contains($project, '-ur') ? 'ur' : 'en';
    [$proName, $freeName, $guardName, $buyerName, $stylerName, $sweepName, $uploaderName, $librarianName] = $names[$language === 'ur' ? 1 : 0];
    $slug = preg_replace('/[^a-z0-9]+/', '.', strtolower($project));
    $accounts['projects'][$project] = [
        'language' => $language,
        'pro' => $customer("pro.{$slug}@e2e.test", $proName, 'Pro', $language, true),
        'free' => $customer("free.{$slug}@e2e.test", $freeName, 'Free', $language, false),
        'guard' => $customer("guard.{$slug}@e2e.test", $guardName, 'Free', $language, false),
        'buyer' => $customer("buyer.{$slug}@e2e.test", $buyerName, 'Free', $language, false),
        'styler' => $customer("styler.{$slug}@e2e.test", $stylerName, 'Pro', $language, true),
        'sweep' => $customer("sweep.{$slug}@e2e.test", $sweepName, 'Pro', $language, true),
        'uploader' => $customer("uploader.{$slug}@e2e.test", $uploaderName, 'Pro', $language, false),
        'librarian' => $customer("librarian.{$slug}@e2e.test", $librarianName, 'Pro', $language, true),
    ];
    // The security journey turns two-step sign-in on: start each run with it off.
    $guard = User::query()->where('email', "guard.{$slug}@e2e.test")->firstOrFail();
    if (filled($guard->getAppAuthenticationSecret())) {
        $guard->saveAppAuthenticationSecret(null);
        $guard->saveAppAuthenticationRecoveryCodes(null);
    }
    // The plans journey asks for Pro and Business: one that stopped part way leaves its request open, and each request
    // counts against the day's five (StorageAddons::REQUESTS_A_DAY). Start with no requests and the count at nought.
    foreach (['buyer', 'pro'] as $who) {
        $id = $accounts['projects'][$project][$who]['id'];
        if ($who === 'buyer') {
            $requests = DB::table('upgrade_requests')->where('user_id', $id)->pluck('id');
            DB::table('promo_code_uses')->whereIn('upgrade_request_id', $requests)->delete();
            DB::table('upgrade_request_proofs')->whereIn('upgrade_request_id', $requests)->delete();
            DB::table('upgrade_requests')->whereIn('id', $requests)->delete();
        }
        RateLimiter::clear(StorageAddons::requestLimiterKey($id));
    }
}
// Five wrong codes in 15 minutes lock an account (SignInGuard), and the sign-in journey types one in every project: each
// has an admin of its own for it, with a secret of its own.
foreach ($projects as $project) {
    $slug = preg_replace('/[^a-z0-9]+/', '.', strtolower($project));
    $own = $customer("admin.{$slug}@e2e.test", 'Asma Rauf', 'Free', $accounts['projects'][$project]['language'], false);
    // Base32, as authenticator apps take it: A to Z and 2 to 7.
    $own['totp'] = strtr(strtoupper(substr(hash('sha256', $own['email']), 0, 32)), '0189', 'GHIJ');
    $admin = User::query()->findOrFail($own['id']);
    $admin->forceFill(['is_super_admin' => true])->save();
    if ($admin->getAppAuthenticationSecret() !== $own['totp']) {
        $admin->saveAppAuthenticationSecret($own['totp']);
    }
    $accounts['projects'][$project]['ownAdmin'] = $own;
}

@mkdir(dirname(__DIR__).'/.state', 0755, true);
file_put_contents(dirname(__DIR__).'/.state/accounts.json', json_encode($accounts, JSON_PRETTY_PRINT));
echo 'seeded '.count($projects)." projects\n";
