<?php

declare(strict_types=1);

use App\Services\Backup\Backups;
use App\Services\Backup\DatabaseDumper;
use App\Services\Deletions\ClosedAfterRestore;
use App\Services\Deletions\DeletionList;
use App\Services\Deletions\RestoredCopy;
use App\Services\SettingsRepository;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Deletions\Support\SiteBackup;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A database that came out of a backup carries a mark, and while it is there the site is closed for everyone, whatever
| else is wrong. The running site never has it, so nothing about the list can close it.
*/

beforeEach(fn () => Fx::fakeRecordingsDisk());
afterEach(fn () => Fx::cleanupDisks());

describe('the mark', function () {
    it('is the first and the last thing in a dump of MySQL', function () {
        [$head, $tail] = RestoredCopy::sql(1_800_000_600, '1767225600 1782864000', 'el_');

        expect($head)->toContain('DROP TABLE IF EXISTS `el_restored_copy`;')->toContain('CREATE TABLE `el_restored_copy`')
            ->toContain("(1800000000, '1767225600 1782864000');\n")->not->toContain('`complete`) VALUES')
            ->and($tail)->toBe("\nUPDATE `el_restored_copy` SET `complete` = 1;\nCOMMIT;\n")
            ->and(RestoredCopy::sql(600, "1'); drop table users; --")[0])->toContain('(0, NULL);');
    });

    it('is in a copy of an SQLite database, and not in the database itself', function () {
        $folder = sys_get_temp_dir().'/el-mark-'.bin2hex(random_bytes(6));
        mkdir($folder, 0700);
        try {
            $live = $folder.'/live.sqlite';
            touch($live);
            config(['database.connections.live' => ['driver' => 'sqlite', 'database' => $live, 'prefix' => '', 'foreign_key_constraints' => true], 'echoledger.backup.connection' => 'live']);
            Schema::connection('live')->create('things', fn ($table) => $table->id());
            $this->freezeSecond();

            app(DatabaseDumper::class)->dump($folder.'/copy.gz');
            file_put_contents($folder.'/copy.sqlite', gzdecode((string) file_get_contents($folder.'/copy.gz')));
            config(['database.connections.copy' => ['driver' => 'sqlite', 'database' => $folder.'/copy.sqlite', 'prefix' => '']]);

            $mark = RestoredCopy::find('copy');
            expect($mark?->madeAt)->toBe(now()->getTimestamp() - RestoredCopy::MARGIN_SECONDS)->and($mark?->complete)->toBeTrue()
                ->and(Schema::connection('copy')->hasTable('things'))->toBeTrue()
                ->and(RestoredCopy::find('live'))->toBeNull();
        } finally {
            DB::purge('live');
            DB::purge('copy');
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    });

    it('knows an import that broke off by its missing end', function () {
        SiteBackup::make()->restore(complete: false);
        expect(RestoredCopy::find()?->complete)->toBeFalse()->and(SiteBackup::closed())->toBeTrue();
    });
});

describe('while it is there', function () {
    it('answers 503 to everyone, before anyone is signed in', function () {
        $staff = Fx::superAdmin();
        $device = Fx::device($staff);
        $token = Fx::token($device);
        SiteBackup::make()->restore();

        foreach (['/', '/app', '/app/login', '/privacy', '/no-such-page', '/healthz'] as $page) {
            $this->get($page)->assertStatus(503)->assertHeader('Retry-After', '300');
        }
        foreach (['no token' => [], 'its token' => ['Authorization' => 'Bearer '.$token], 'a wrong token' => ['Authorization' => 'Bearer 1|wrong']] as $headers) {
            // A 401 would sign the app out, a 404 could make it drop what it holds.
            $this->getJson('/api/config', $headers)->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
            $this->getJson('/api/sessions/01JZZZZZZZZZZZZZZZZZZZZZZZ', $headers)->assertStatus(503);
            $this->getJson('/api/no-such-route', $headers)->assertStatus(503);
            $this->postJson('/api/auth/password', ['email' => $staff->email, 'password' => 'password'], $headers)->assertStatus(503);
        }
        $this->actingAs($staff, 'web')->get('/admin')->assertStatus(503);
    });

    it('lets nobody past it with the secret of `artisan down`', function () {
        SiteBackup::down(['secret' => 'let-me-in', 'status' => 503]);
        $this->get('/let-me-in')->assertRedirect();

        SiteBackup::make()->restore();
        $this->get('/let-me-in')->assertStatus(503);
    });

    it('is not opened by `artisan up`, which names the command that does', function () {
        SiteBackup::make()->restore();

        expect(Artisan::call('up'))->toBe(1)
            // Its message is broken into lines.
            ->and(preg_replace('/\s+/', ' ', Artisan::output()))->toContain('php artisan echoledger:after-restore')
            ->and(SiteBackup::closed())->toBeTrue();
    });

    it('makes no new backup, whose own mark would say too early that it is whole', function () {
        config(['echoledger.backup.local_path' => sys_get_temp_dir().'/el-none-'.getmypid(), 'echoledger.backup.status_file' => sys_get_temp_dir().'/el-none-'.getmypid().'.json',
            'echoledger.backup.disk' => null, 'echoledger.backup.s3.bucket' => null]);
        SiteBackup::make()->restore();

        $report = app(Backups::class)->run();
        @unlink((string) config('echoledger.backup.status_file'));
        expect($report['ok'])->toBeFalse()->and(implode(' ', $report['errors']))->toContain('echoledger:after-restore');
    });
});

describe('the running site', function () {
    it('stays open whatever happens to the list', function (Closure $damage) {
        DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');
        $damage((string) config('echoledger.deletions.path'));

        expect(app()->isDownForMaintenance())->toBeFalse();
        $this->get('/privacy')->assertOk();
    })->with([
        'it is gone' => [function (string $folder): void {
            array_map(unlink(...), glob($folder.'/*') ?: []);
        }],
        'it cannot be read' => [function (string $folder): void {
            array_map(fn (string $file): bool => chmod($file, 0), glob($folder.'/*') ?: []);
        }],
        'it is damaged' => [function (string $folder): void {
            array_map(fn (string $file): int|false => file_put_contents($file, "\0\0 not a list"), glob($folder.'/*') ?: []);
        }],
        'its bucket is not there' => [function (): void {
            config(['echoledger.backup.disk' => 'no-such-disk']);
        }],
    ]);

    it('asks the database nothing more for it on a request', function (string $method, string $uri) {
        $this->freezeTime(); // a new second writes when the token was last used
        $person = Fx::user();
        $token = Fx::token(Fx::device($person));
        $queries = function () use ($method, $uri, $token): array {
            app()->forgetScopedInstances();
            app('auth')->forgetGuards();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->json($method, $uri, [], str_starts_with($uri, '/api') ? ['Authorization' => 'Bearer '.$token] : [])->assertSuccessful();
            DB::disableQueryLog();

            return DB::getQueryLog();
        };
        $queries(); // what is only made once is made
        $with = $queries();
        $door = app(MaintenanceMode::class);
        app()->instance(MaintenanceMode::class, (new ReflectionProperty(ClosedAfterRestore::class, 'mode'))->getValue($door));
        $without = $queries();
        app()->instance(MaintenanceMode::class, $door);

        // The same questions, whichever comes first: the door only asks for the settings a little earlier.
        expect(collect($with)->pluck('query')->sort()->values()->all())->toBe(collect($without)->pluck('query')->sort()->values()->all())
            ->and(count(array_filter($with, fn (array $query): bool => in_array(RestoredCopy::TABLE, $query['bindings'], true))))->toBe(1);
    })->with([
        'the config an app asks for' => ['GET', '/api/config'],
        'an app\'s library' => ['GET', '/api/library'],
        'a page of the website' => ['GET', '/privacy'],
    ]);

    it('reads it with the settings, in one query', function () {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(SettingsRepository::class)->restoredCopy())->toBeFalse();
        app(SettingsRepository::class)->all();
        DB::disableQueryLog();

        expect(DB::getQueryLog())->toHaveCount(2); // which tables there are, and the settings
    });
});

it('stays closed on every route there is', function () {
    SiteBackup::make()->restore();
    $open = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => in_array('GET', $route->methods(), true) && ! str_contains($route->uri(), '{'))
        ->reject(fn ($route): bool => $this->get('/'.ltrim($route->uri(), '/'))->getStatusCode() === 503)->map->uri()->values()->all();

    // Laravel's own sign of life, which stays open at `artisan down` too and says nothing else.
    expect($open)->toBe(['up']);
});
