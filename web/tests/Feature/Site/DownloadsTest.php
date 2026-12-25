<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Support\ApkCheck;
use App\Support\Formats;
use App\Support\UpdaterSignature;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * The public site (since v1.5, docs/API.md "Public pages and app downloads"): `echoledger:publish-release`, the
 * downloads page, the phone's android.json, the desktop updater's desktop.json, the files, the landing page.
 */

beforeEach(function (): void {
    Storage::fake('downloads');
    // These tests publish stand-in files; what the APK check refuses is in PublishReleaseApkCheckTest.
    app()->instance(ApkCheck::class, new class extends ApkCheck
    {
        /** @var array{code: int, name: string}|null the version the stand-in APK carries (publishRelease names it) */
        public ?array $carries = null;

        public function check(string $path): array
        {
            return [];
        }

        public function read(string $path): ?array
        {
            return $this->carries;
        }
    });
    // The same for updater signatures: what their check refuses is in PublishReleaseSignatureTest.
    app()->instance(UpdaterSignature::class, new class extends UpdaterSignature
    {
        public function check(string $path, string $signature, string $version): array
        {
            return [];
        }
    });
});

/** A build file holding [$contents], named build.<extension> in a folder of its own. */
function releaseFile(string $extension, string $contents = 'build bytes'): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-release-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $path = $dir.DIRECTORY_SEPARATOR.'build.'.$extension;
    file_put_contents($path, $contents);

    return $path;
}

/** The stand-in APKs carry version [$name], code [$code], as a real one does in its manifest. */
function apkCarries(int $code, string $name): void
{
    $check = app(ApkCheck::class);
    if (property_exists($check, 'carries')) {
        $check->carries = ['code' => $code, 'name' => $name];
    }
}

/** @param array<string, mixed> $options */
function publishRelease(string $file, array $options): void
{
    if (($options['--platform'] ?? null) === 'android') {
        apkCarries((int) $options['--code'], (string) $options['--app-version']);
    }
    expect(Artisan::call('echoledger:publish-release', ['file' => $file, ...$options]))->toBe(0, Artisan::output());
}

it('publishes a phone build with its size, SHA-256 and version code, and android.json offers it', function () {
    publishRelease(releaseFile('apk', 'apk-one'), ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 16, '--notes' => 'Faster uploads.']);

    $release = AppRelease::query()->sole();
    expect($release->file_name)->toBe('EchoLedger-1.5.0.apk')
        ->and($release->bytes)->toBe(7)
        ->and($release->sha256)->toBe(hash('sha256', 'apk-one'))
        ->and($release->code)->toBe(16);
    Storage::disk('downloads')->assertExists('android/EchoLedger-1.5.0.apk');

    $response = $this->getJson('/downloads/android.json')->assertOk()->assertExactJson([
        'version' => '1.5.0',
        'code' => 16,
        'url' => route('downloads.file', ['name' => 'EchoLedger-1.5.0.apk']),
        'sha256' => hash('sha256', 'apk-one'),
        'bytes' => 7,
        'min_sdk' => 29,
        'notes' => 'Faster uploads.',
        'published_at' => $release->published_at->toAtomString(),
    ]);
    expect((string) $response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300');
});

it('says not_found while no phone build is published', function () {
    $this->getJson('/downloads/android.json')->assertNotFound()->assertJson(['code' => 'not_found']);
});

it('offers the highest version code, and publishing the same version again replaces its file', function () {
    publishRelease(releaseFile('apk', 'first'), ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 16]);
    publishRelease(releaseFile('apk', 'second'), ['--platform' => 'android', '--app-version' => '1.5.1', '--code' => 17]);
    expect($this->getJson('/downloads/android.json')->json('code'))->toBe(17);

    publishRelease(releaseFile('apk', 'second, fixed'), ['--platform' => 'android', '--app-version' => '1.5.1', '--code' => 17]);
    expect(AppRelease::query()->count())->toBe(2)
        ->and(Storage::disk('downloads')->get('android/EchoLedger-1.5.1.apk'))->toBe('second, fixed')
        ->and($this->getJson('/downloads/android.json')->json('sha256'))->toBe(hash('sha256', 'second, fixed'));
});

it('refuses a wrong platform, version or file type, a missing file, and a signature on a phone build', function () {
    $apk = releaseFile('apk');
    $exe = releaseFile('exe');
    apkCarries(3, '1.5.0');
    $refused = [
        [$apk, ['--platform' => 'linux', '--app-version' => '1.5.0'], 'Unknown --platform'],
        [$apk, ['--platform' => 'android', '--app-version' => 'one'], 'must look like'],
        [$apk, ['--platform' => 'windows', '--app-version' => '1.5.0'], '.exe or .msi'],
        [$apk, ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 3, '--signature' => releaseFile('sig', 'abc')], 'no updater signature'],
        [$exe, ['--platform' => 'windows', '--app-version' => '1.5.0', '--updater-file' => releaseFile('app.tar.gz')], 'only for Mac'],
    ];
    foreach ($refused as [$file, $options, $words]) {
        expect(Artisan::call('echoledger:publish-release', ['file' => $file, ...$options]))->toBe(1)
            ->and(Artisan::output())->toContain($words);
    }
    expect(Artisan::call('echoledger:publish-release', ['file' => $apk.'.gone', '--platform' => 'android', '--app-version' => '1.5.0', '--code' => 1]))->toBe(1)
        ->and(AppRelease::query()->count())->toBe(0);
});

it('lists the newest signed desktop builds in the updater manifest and leaves unsigned ones out', function () {
    $this->getJson('/downloads/desktop.json')->assertNotFound()->assertJson(['code' => 'not_found']);

    publishRelease(releaseFile('exe', 'win 1.5.0'), ['--platform' => 'windows', '--app-version' => '1.5.0', '--signature' => releaseFile('sig', 'sig-win-150'), '--notes' => 'Screen moments.']);
    publishRelease(releaseFile('dmg', 'mac 1.5.0'), [
        '--platform' => 'macos-arm', '--app-version' => '1.5.0',
        '--updater-file' => releaseFile('app.tar.gz', 'mac app 1.5.0'), '--signature' => releaseFile('sig', 'sig-mac-150'),
    ]);
    publishRelease(releaseFile('exe', 'win 1.5.1 unsigned'), ['--platform' => 'windows', '--app-version' => '1.5.1']);

    $manifest = $this->getJson('/downloads/desktop.json')->assertOk()->json();
    expect($manifest['version'])->toBe('1.5.0')
        ->and($manifest['notes'])->toBe('Screen moments.')
        ->and(array_keys($manifest['platforms']))->toEqualCanonicalizing(['windows-x86_64', 'darwin-aarch64'])
        ->and($manifest['platforms']['windows-x86_64'])->toBe([
            'url' => route('downloads.file', ['name' => 'EchoLedger-1.5.0-setup.exe']), 'signature' => 'sig-win-150',
        ])
        ->and($manifest['platforms']['darwin-aarch64'])->toBe([
            'url' => route('downloads.file', ['name' => 'EchoLedger-1.5.0-mac-apple-silicon.app.tar.gz']), 'signature' => 'sig-mac-150',
        ]);
    $this->get($manifest['platforms']['darwin-aarch64']['url'])->assertOk()->assertHeader('Content-Type', 'application/gzip');

    // Once 1.5.1 is signed it is the update, with only the platforms signed for it.
    publishRelease(releaseFile('exe', 'win 1.5.1'), ['--platform' => 'windows', '--app-version' => '1.5.1', '--signature' => releaseFile('sig', 'sig-win-151')]);
    $manifest = $this->getJson('/downloads/desktop.json')->json();
    expect($manifest['version'])->toBe('1.5.1')->and(array_keys($manifest['platforms']))->toBe(['windows-x86_64']);
});

it('lists the desktop builds on the name the updater asked on, an older name too', function () {
    config(['echoledger.other_urls' => ['https://second.test']]);
    publishRelease(releaseFile('exe', 'win 1.5.0'), ['--platform' => 'windows', '--app-version' => '1.5.0', '--signature' => releaseFile('sig', 'sig-win-150')]);

    foreach (['https://second.test', 'https://echoledger.test'] as $name) {
        $url = $this->getJson("{$name}/downloads/desktop.json")->assertOk()->json('platforms.windows-x86_64.url');
        expect($url)->toBe("{$name}/downloads/files/EchoLedger-1.5.0-setup.exe");
        $this->get($url)->assertOk();
    }
});

it('serves a build as a resumable attachment, and nothing else', function () {
    publishRelease(releaseFile('apk', 'abcdefghij'), ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 16]);

    $response = $this->get('/downloads/files/EchoLedger-1.5.0.apk')->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('EchoLedger-1.5.0.apk')
        ->and(file_get_contents($response->baseResponse->getFile()->getPathname()))->toBe('abcdefghij');

    $this->get('/downloads/files/EchoLedger-1.5.0.apk', ['Range' => 'bytes=2-4'])
        ->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 2-4/10');

    $this->get('/downloads/files/EchoLedger-9.9.9.apk')->assertNotFound();
    $this->get('/downloads/files/..%2F..%2F.env')->assertNotFound();
    $this->get('/downloads/files/.env')->assertNotFound();
});

it('says what works where, also before any build is published', function () {
    $this->get('/downloads')->assertOk()
        ->assertSee('What works where')
        ->assertSee('macOS 14.4')
        ->assertSee('only your voice in app calls')
        ->assertSee('Windows 10:')
        ->assertSee('Samsung Galaxy S25 Ultra');
});

it('shows the newest build of each app with its SHA-256, and the older ones folded away', function () {
    $this->get('/downloads')->assertOk()->assertSee('No builds are published yet.');

    publishRelease(releaseFile('apk', 'old phone'), ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 16]);
    publishRelease(releaseFile('apk', 'new phone'), ['--platform' => 'android', '--app-version' => '1.5.1', '--code' => 17, '--notes' => 'Projects <b>and</b> sharing.']);
    publishRelease(releaseFile('exe', 'windows'), ['--platform' => 'windows', '--app-version' => '1.5.1']);

    $this->get('/downloads')->assertOk()
        ->assertSee('Android phone')
        ->assertSee('Version 1.5.1')
        ->assertSee(hash('sha256', 'new phone'))
        ->assertSee('Windows')
        ->assertSee('Older versions')
        ->assertSee('EchoLedger-1.5.0.apk')
        ->assertSee('Projects &lt;b&gt;and&lt;/b&gt; sharing.', false)
        ->assertSee('noindex, nofollow', false);
});

it('shows the landing page to everyone, hidden from search engines until the launch', function () {
    $this->get('/')->assertOk()
        ->assertSee('Your calls and meetings, written down word for word.')
        ->assertSee('noindex, nofollow', false)
        ->assertDontSee('Get the apps');

    publishRelease(releaseFile('apk'), ['--platform' => 'android', '--app-version' => '1.5.0', '--code' => 16]);
    config(['echoledger.site_indexable' => true]);
    $this->get('/')->assertOk()->assertSee('Get the apps')->assertSee('index, follow', false);
});

it('throttles the public site per address', function () {
    config(['echoledger.site_requests_per_minute' => 3]);
    foreach (range(1, 3) as $ignored) {
        $this->getJson('/downloads/android.json')->assertNotFound();
    }
    $this->getJson('/downloads/android.json')->assertTooManyRequests();
});

it('starts queue workers from the scheduler on shared hosting only', function () {
    Artisan::call('schedule:list');
    $worker = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:work'));

    expect($worker)->not->toBeNull()->and($worker->filtersPass(app()))->toBeTrue();
    config(['queue.via_scheduler' => false]);
    expect($worker->filtersPass(app()))->toBeFalse();
});

it('says how to get started in three steps (since v1.5, Phase 1C)', function () {
    $html = $this->get('/downloads')->assertOk()->getContent();

    expect($html)->toContain('How to get started')->toContain('Download and install')->toContain('Sign in')->toContain('Run the Ready check')
        ->and(substr_count((string) preg_replace('/.*How to get started(.*?)<\/ol>.*/s', '$1', $html), '<li'))->toBe(3);
});

/*
 * QA-H04: the check after a release, `echoledger:check-downloads`. Its requests to this server's own address are
 * answered by the app itself here, as visitors and the apps would get them.
 */
function downloadsCheckOverApp(): void
{
    Http::fake(function (HttpRequest $request) {
        $response = test()->call($request->method(), (string) parse_url($request->url(), PHP_URL_PATH));
        $body = $request->method() === 'HEAD' ? '' : (string) $response->baseResponse->getContent();

        return Http::response($body, $response->baseResponse->getStatusCode(), ['Content-Type' => (string) $response->headers->get('Content-Type')]);
    });
}

/** Every platform's build of [$version], each desktop one signed, as a release publishes them. */
function publishEveryBuild(string $version, int $code): void
{
    publishRelease(releaseFile('apk', "apk {$version}"), ['--platform' => 'android', '--app-version' => $version, '--code' => $code]);
    publishRelease(releaseFile('exe', "win {$version}"), ['--platform' => 'windows', '--app-version' => $version, '--signature' => releaseFile('sig', "sig-win-{$version}")]);
    foreach (['macos-arm', 'macos-intel'] as $platform) {
        publishRelease(releaseFile('dmg', "{$platform} {$version}"), ['--platform' => $platform, '--app-version' => $version,
            '--updater-file' => releaseFile('app.tar.gz', "{$platform} app {$version}"), '--signature' => releaseFile('sig', "sig-{$platform}-{$version}")]);
    }
}

describe('the check after a release (QA-H04)', function () {
    beforeEach(fn () => downloadsCheckOverApp());

    it('says what is missing on a server with no builds, and exits 1', function () {
        $this->artisan('echoledger:check-downloads')
            ->expectsOutputToContain('MISSING  Android phone: no build published (php artisan echoledger:publish-release <file> --platform=android …).')
            ->expectsOutputToContain('MISSING  Windows: no build published')
            ->expectsOutputToContain('MISSING  Mac (Apple silicon): no build published')
            ->expectsOutputToContain('MISSING  Mac (Intel): no build published')
            ->expectsOutputToContain('MISSING  Desktop updater (desktop.json): no signed desktop build, so it answers 404 and installed apps never update')
            ->expectsOutputToContain('OK       The downloads page: answers, with no build to link yet.')
            ->expectsOutputToContain('MISSING  The update manifests: none to offer yet')
            ->expectsOutputToContain('MISSING  The files: none published yet.')
            ->expectsOutputToContain('Not ready: publish what is missing')
            ->assertExitCode(1);
    });

    it('passes once every platform\'s newest build is published, signed and downloads as visitors get it', function () {
        publishEveryBuild('2.1.0', 38);
        publishEveryBuild('2.2.0', 39);

        $this->artisan('echoledger:check-downloads --app-version=v2.2.0')
            ->expectsOutputToContain('OK       Android phone: 2.2.0 (code 39), EchoLedger-2.2.0.apk, '.Formats::size(9).'.')
            ->expectsOutputToContain('OK       Windows: 2.2.0, EchoLedger-2.2.0-setup.exe, '.Formats::size(9).'.')
            ->expectsOutputToContain('OK       Mac (Apple silicon): 2.2.0, EchoLedger-2.2.0-mac-apple-silicon.dmg')
            ->expectsOutputToContain('OK       Mac (Intel): 2.2.0, EchoLedger-2.2.0-mac-intel.dmg')
            ->expectsOutputToContain('OK       Desktop updater (desktop.json): offers 2.2.0 to Windows, Mac (Apple silicon) and Mac (Intel).')
            ->expectsOutputToContain('OK       The downloads page: links the newest build of each platform.')
            ->expectsOutputToContain('OK       The update manifests: desktop.json 2.2.0 and android.json 2.2.0.')
            // Four builds and the two Macs' updater archives (Windows updates with its installer).
            ->expectsOutputToContain('OK       The files: all 6 published download.')
            ->expectsOutputToContain('Ready: every build is published and offered.')
            ->doesntExpectOutputToContain('MISSING')
            ->assertExitCode(0);
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'HEAD' && str_ends_with($r->url(), '/downloads/files/EchoLedger-2.2.0-mac-intel.app.tar.gz'));
    });

    it('fails while a platform or the updater is not on the release just published', function () {
        publishEveryBuild('2.2.0', 39);
        publishRelease(releaseFile('exe', 'win 2.3.0'), ['--platform' => 'windows', '--app-version' => '2.3.0', '--signature' => releaseFile('sig', 'sig-win-230')]);

        $this->artisan('echoledger:check-downloads --app-version=2.3.0')
            ->expectsOutputToContain('MISSING  Android phone: the newest build is 2.2.0, not 2.3.0.')
            ->expectsOutputToContain('OK       Windows: 2.3.0, EchoLedger-2.3.0-setup.exe')
            ->expectsOutputToContain('MISSING  Mac (Intel): the newest build is 2.2.0, not 2.3.0.')
            ->expectsOutputToContain('MISSING  Desktop updater (desktop.json): offers 2.3.0, but not to Mac (Apple silicon) and Mac (Intel): publish 2.3.0 there with --signature.')
            ->assertExitCode(1);
    });

    it('names an unsigned newer desktop build, a file gone from the folder, and a file that does not download', function () {
        publishEveryBuild('2.2.0', 39);
        publishRelease(releaseFile('exe', 'win 2.3.0 unsigned'), ['--platform' => 'windows', '--app-version' => '2.3.0']);
        Storage::disk('downloads')->delete('macos-intel/EchoLedger-2.2.0-mac-intel.dmg');

        $this->artisan('echoledger:check-downloads')
            ->expectsOutputToContain('MISSING  Desktop updater (desktop.json): offers 2.2.0, but the newest Windows has no signature: publish it with --signature.')
            ->expectsOutputToContain('MISSING  Mac (Intel): 2.2.0 is listed, but EchoLedger-2.2.0-mac-intel.dmg is not in the downloads folder: publish it again.')
            ->expectsOutputToContain('MISSING  The files: EchoLedger-2.2.0-mac-intel.dmg (404) did not download.')
            ->assertExitCode(1);
    });

    it('says when this server cannot reach its own address', function () {
        publishEveryBuild('2.2.0', 39);
        Http::fake(['*' => Http::failedConnection()]);

        $this->artisan('echoledger:check-downloads')
            ->expectsOutputToContain('MISSING  The downloads page: could not be reached from this server at '.route('downloads').': open it in a browser to check.')
            ->expectsOutputToContain('OK       Desktop updater (desktop.json): offers 2.2.0')
            ->assertExitCode(1);
    });
});

it('says what the page is for until the first build, and how to check a file once there is one, in both designs', function () {
    $lead = function (): string {
        preg_match('~data-downloads-lead>(.*?)</p>~s', (string) $this->get('/downloads')->assertOk()->getContent(), $m);

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1] ?? '')));
    };
    $intro = 'Get '.\App\Support\Brand::name().' for Android, Windows and Mac.';

    foreach ([false, true] as $v2) {
        app(\App\Services\InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], [], $v2 ? 'everyone' : 'off');
        AppRelease::query()->delete();
        // Before the first build: no SHA-256 to check yet.
        expect($lead())->toBe($intro);

        publishRelease(releaseFile('apk', 'phone '.($v2 ? 'new' : 'classic')), ['--platform' => 'android', '--app-version' => '1.5.'.($v2 ? '2' : '1'), '--code' => $v2 ? 18 : 17]);
        expect($lead())->toStartWith('Download a build, then check it: the SHA-256 of the file you got must match the one below.')
            ->toContain('shasum -a 256')->not->toContain($intro);
    }
});
