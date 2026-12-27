<?php

namespace Tests;

use App\Http\Middleware\EnsureFreshStaffSignIn;
use App\Services\Accounts\WebProof;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

abstract class TestCase extends BaseTestCase
{
    /**
     * Whether Password::defaults()' leaked-password check asks Have I Been Pwned (faked with Http::fake()) in this test.
     * Off: every password passes it, and no test reaches the real service.
     */
    protected bool $checksLeakedPasswords = false;

    /**
     * Whether signing someone in (actingAs) also counts as their "Confirm it's you" in this browser (WebProof), for tests
     * of what an admin window does once the proof is given; asking for it has its own tests (AdminProofTest).
     */
    protected bool $provesOnSignIn = false;

    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);
        // Noted as a sign-in made now, as a real one is (EnsureFreshStaffSignIn::signedIn): the admin panel opens on it.
        session()->put(EnsureFreshStaffSignIn::SESSION, ['user' => $user->getAuthIdentifier(), 'at' => now()->getTimestamp()]);
        if ($this->provesOnSignIn) {
            WebProof::remember();
        }

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Papers ship switched off (config/madad.php, MX-20): their tests read them, and ReadPapersTest says how it ships.
        config(['madad.MX-20.papers' => true]);

        // Code under test may set a time limit (RequestSubmissionZip: 600 s). On the command line there is none, and a limit
        // that stays would count for every test after it in this process, until the run dies in an innocent one.
        set_time_limit(0);

        $this->app->extend(UncompromisedVerifier::class, fn (UncompromisedVerifier $verifier): UncompromisedVerifier => $this->checksLeakedPasswords ? $verifier : new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return true;
            }
        });

        // Console pages link the Vite-built theme (C3); tests never need the built assets.
        $this->withoutVite();
        // What a test deletes is noted in a list of its own (DeletionList), never in this checkout's storage folder.
        config(['echoledger.deletions.path' => sys_get_temp_dir().'/el-deletions-'.getmypid()]);
        $this->forgetDeletions();
        // A test that runs as production goes through TrustHosts, which sets this on Symfony's Request for the whole
        // process: the next test in the same worker must not inherit it.
        Request::setTrustedHosts([]);
        // A flags-on run (TEST_FLAGS_ON=ca_ for every Call Assistant flag): each test starts with every interface flag
        // whose name begins so on for everyone, as when the owner turns them all on; a test may still set one itself.
        $prefix = (string) getenv('TEST_FLAGS_ON');
        if ($prefix !== '' && Schema::hasTable('interface_flags')) {
            foreach (InterfaceFlags::names() as $flag) {
                if (str_starts_with($flag, $prefix)) {
                    app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
                }
            }
        }
    }

    protected function tearDown(): void
    {
        $this->forgetDeletions();

        parent::tearDown();
    }

    private function forgetDeletions(): void
    {
        $folder = sys_get_temp_dir().'/el-deletions-'.getmypid();
        if (is_dir($folder)) {
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    /**
     * Each request serves one panel, as in production (since v1.6 the app at /app and the admin panel at /admin): the
     * panel a request made current does not stay current for the rest of the test.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, string>  $cookies
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $server
     * @return TestResponse<Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $panel = Filament::getCurrentPanel();
        $this->app->forgetInstance(NavigationManager::class);
        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            Filament::setCurrentPanel($panel);
            $this->app->forgetInstance(NavigationManager::class);
        }
    }
}
