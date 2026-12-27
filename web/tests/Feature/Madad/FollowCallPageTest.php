<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Http\Controllers\Madad\FollowCallController;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\MadadCall;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The web page that follows a running call (MC-13): for the person whose call it is alone, it only reads, and neither the
| page, its title nor its address says a word of the call. MadadRoutesTest calls both addresses as everybody else.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    madadFlag('md_window', true);
    $this->device = Fx::device();
    $this->person = $this->device->user;
    callChecksFor($this->device);
    $this->call = Fx::session($this->person, $this->device, ['status' => SessionStatus::Recording, 'ended_at' => null, 'workspace_id' => $this->device->workspace_id, 'title' => 'SECRETTITLE']);
    $this->address = '/madad/calls/'.$this->call->id;
    $this->actingAs($this->person, 'web');
});

/** What the page hands to its script. */
function followData(string $html): array
{
    expect(preg_match('/id="madad-call" data-page="([^"]*)"/', $html, $m))->toBe(1);

    // The call's page fills its place: without a height here it would be as low as its first two lines.
    expect($html)->toContain('html, body, #madad-call { block-size: 100%; }');
    // Its Urdu words are drawn in the website's own face: the script's look names it and brings no file for it.
    expect(preg_match('#@font-face \{ font-family: "EL Nastaliq"; src: url\("[^"]*/(fonts/[^"]+)"\)#', $html, $face))->toBe(1)
        ->and(base_path('public/'.$face[1]))->toBeFile();

    return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
}

it('opens for the call\'s own person, with no word of the call, no ticket and no copy in the browser', function (): void {
    $before = MadadCall::acrossPeople()->count();
    $answer = $this->get($this->address)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDontSee('SECRETTITLE')->assertDontSee('eyJ');
    $html = (string) $answer->getContent();

    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($html)->toMatch('#<title>Your call · [^<]+</title>#')
        ->and(followData($html))->toMatchArray(['call' => $this->call->id, 'ticket' => $this->address.'/ticket', 'lang' => 'en', 'file' => null])
        ->and(followData($html)['links']['recording'])->toEndWith('/'.$this->call->id)
        ->and(MadadCall::acrossPeople()->count())->toBe($before);
});

it('may reach the relay and nothing else outside the website; every other page may not', function (): void {
    $connect = function (string $address): string {
        expect(preg_match('/connect-src ([^;]*);/', (string) $this->get($address)->headers->get('Content-Security-Policy'), $m))->toBe(1);

        return $m[1];
    };
    $policy = (string) $this->get($this->address)->headers->get('Content-Security-Policy');
    expect($connect($this->address))->toBe("'self' https://relay.example.com")->and($connect('/'))->toBe("'self'")
        // Its scripts are this site's or carry the page's own mark, as on every page outside the console.
        ->and($policy)->toContain("script-src 'self' 'nonce-")->not->toContain('unsafe-eval')->toContain("frame-ancestors 'none'");

    app(SettingsRepository::class)->set('relay.url', '');
    expect($connect($this->address))->toBe("'self'");
});

it('loads its script and look from the folder of the deploy, each with its hash, and says so when they are not there', function (): void {
    $public = sys_get_temp_dir().'/call-page-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($public.'/call-page');
    $this->withVite();
    app()->usePublicPath($public);
    // A console page that a test before this one drew would leave Livewire's own script in this page too.
    Livewire::flushState();
    try {
        $this->get($this->address)->assertOk()->assertSee('This page is not ready yet.')->assertDontSee('<script', false);

        $script = ['file' => 'assets/site-1.js', 'src' => FollowCallController::SCRIPT, 'isEntry' => true, 'css' => ['assets/site-2.css'], 'integrity' => 'sha384-AAA'];
        $look = ['file' => 'assets/site-2.css', 'src' => 'src/madad/web/site.css', 'integrity' => 'sha384-BBB'];
        File::put($public.'/call-page/manifest.json', (string) json_encode([FollowCallController::SCRIPT => $script, 'src/madad/web/site.css' => $look]));
        $answer = $this->get($this->address)->assertOk()->assertSee('Opening your call…')->assertDontSee('not ready yet');
        $html = (string) $answer->getContent();
        expect(preg_match('#<script type="module"[^>]*>#', $html, $tag))->toBe(1)
            ->and($tag[0])->toContain('/call-page/assets/site-1.js"')->toContain('integrity="sha384-AAA"')
            ->and(preg_match('#<link rel="stylesheet"[^>]*>#', $html, $tag))->toBe(1)
            ->and($tag[0])->toContain('/call-page/assets/site-2.css"')->toContain('integrity="sha384-BBB"')
            ->and((string) $answer->headers->get('Content-Security-Policy'))->toContain("script-src 'self' 'nonce-");
    } finally {
        File::deleteDirectory($public);
    }
});

it('names the project chosen for the call, or the recording\'s own, never somebody else\'s', function (): void {
    $project = fn (string $name, $person, int $workspace): Client => Client::query()->create(['name' => $name, 'user_id' => $person->id, 'workspace_id' => $workspace]);
    $own = $project('Harbor Foods', $this->person, $this->device->workspace_id);
    $chosen = $project('Chosen in the call', $this->person, $this->device->workspace_id);
    $file = fn (): ?array => followData((string) $this->get($this->address)->assertOk()->getContent())['file'];

    $this->call->forceFill(['client_id' => $own->id])->save();
    expect($file())->toBe(['name' => 'Harbor Foods']);
    $row = MadadCall::query()->create(['capture_session_id' => $this->call->id, 'workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id,
        'tickets' => 1, 'rights' => [], 'client_id' => $chosen->id, 'file_version' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()]);
    expect($file())->toBe(['name' => 'Chosen in the call']);
    $stranger = Fx::user();
    DB::table('clients')->where('id', $chosen->id)->update(['user_id' => $stranger->id]);
    expect($row->refresh()->client_id)->toBe($chosen->id)->and($file())->toBeNull();
});

it('gives a ticket that can only read this call, for the relay\'s reading address, and writes nothing', function (): void {
    $answer = $this->postJson($this->address.'/ticket')->assertOk();
    $claims = callClaims($answer->json('token'));

    expect($answer->json())->toHaveKeys(['url', 'token', 'expires_at'])->toHaveCount(3)
        ->and($answer->json('url'))->toBe('https://relay.example.com/v1/call/view')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($claims)->toMatchArray(['aud' => 'madad-view', 'role' => 'viewer', 'rights' => [], 'sid' => $this->call->id, 'sub' => (string) $this->person->id])
        ->and($claims['exp'] - $claims['iat'])->toBe(900)->and($claims)->not->toHaveKeys(['cents', 'file_id', 'langs'])
        ->and(MadadCall::acrossPeople()->count())->toBe(0);
    // An address that is only opened gives none, so a link or a picture on another site gets nothing.
    $this->get($this->address.'/ticket')->assertStatus(405);
});

it('leads to the recording once the call is over, and gives no ticket then', function (array $over): void {
    CaptureSession::query()->withoutGlobalScopes()->whereKey($this->call->id)->toBase()->update($over);

    expect((string) $this->get($this->address)->assertRedirect()->headers->get('Location'))->toEndWith('/sessions/'.$this->call->id);
    $this->postJson($this->address.'/ticket')->assertConflict()->assertJsonPath('code', 'session_not_recording');
})->with([
    'finished' => [fn (): array => ['status' => SessionStatus::Completed->value]],
    'ended, its sound not here yet' => [fn (): array => ['ended_at' => now()]],
    'left open for hours' => [fn (): array => ['created_at' => now()->subHours(4)->subMinute()]],
]);

it('is found at the top of the Library while the call runs, by its own person alone', function (): void {
    $library = function (): ?string {
        app('auth')->forgetGuards();
        $this->actingAs($this->person->refresh(), 'web');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        if (preg_match('#<div[^>]*data-follow-call.*?</div>#s', $html, $line) !== 1) {
            return null;
        }
        expect($line[0])->toContain('A call is running now.')->toContain('Follow the call here')->not->toContain('SECRETTITLE')
            ->and(preg_match('#href="([^"]*)"#', $line[0], $m))->toBe(1);

        return $m[1];
    };
    // A recording that never asked for captions is no call one can follow, and a newer one does not hide the call that is.
    expect($library())->toBeNull();
    $row = MadadCall::query()->create(['capture_session_id' => $this->call->id, 'workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id, 'tickets' => 1, 'rights' => ['captions'], 'held_cents' => 10]);
    expect($library())->toBe($this->address);
    $room = Fx::session($this->person, $this->device, ['status' => SessionStatus::Recording, 'ended_at' => null, 'workspace_id' => $this->device->workspace_id, 'created_at' => now()->addSecond()]);
    expect($library())->toBe($this->address);
    $room->forceDelete();

    // Over, or the page not open for this person: no word of it.
    $this->call->forceFill(['ended_at' => now()])->save();
    expect($library())->toBeNull();
    $this->call->forceFill(['ended_at' => null, 'created_at' => now()->subHours(4)->subMinute()])->save();
    expect($library())->toBeNull();
    $this->call->forceFill(['created_at' => now()])->save();
    madadFlag('md_window', false);
    expect($library())->toBeNull();
    madadFlag('md_window', true);
    config(['madad.open' => false]);
    expect($library())->toBeNull();
    config(['madad.open' => true]);
    expect($library())->toBe($this->address);

    // Somebody else's call in the same workspace, and an own one in another workspace.
    $mate = Fx::user();
    app(Workspaces::class)->addMember($this->person->currentWorkspace()->firstOrFail(), $mate, WorkspaceRole::Admin);
    $this->call->forceFill(['user_id' => $mate->id])->save();
    $row->forceFill(['user_id' => $mate->id])->save();
    expect($library())->toBeNull();
    $second = app(Workspaces::class)->createFor($this->person, 'Second');
    $this->call->forceFill(['user_id' => $this->person->id, 'workspace_id' => $second->id])->save();
    $row->forceFill(['user_id' => $this->person->id, 'workspace_id' => $second->id])->save();
    expect($library())->toBeNull();
});

it('is an unknown address for everybody else: an admin of the workspace, staff, the person in another workspace', function (): void {
    $unknown = '/madad/calls/'.str()->ulid();
    $workspace = $this->person->currentWorkspace()->firstOrFail();
    $mate = Fx::user();
    app(Workspaces::class)->addMember($workspace, $mate, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($mate, $workspace);
    $second = app(Workspaces::class)->createFor($this->person, 'Second');
    app(Workspaces::class)->switchTo($this->person->refresh(), $second);

    foreach ([$mate->refresh(), Fx::superAdmin(), $this->person->refresh()] as $person) {
        $this->actingAs($person, 'web');
        foreach ([$this->address, $unknown] as $address) {
            $this->get($address)->assertNotFound()->assertDontSee('SECRETTITLE');
            $this->postJson($address.'/ticket')->assertNotFound()->assertJsonPath('code', 'session_not_found')->assertJsonMissingPath('token');
        }
        app('auth')->forgetGuards();
    }
});

it('needs a person who is signed in, and the switch', function (): void {
    madadFlag('md_window', false);
    $this->get($this->address)->assertNotFound();
    $this->postJson($this->address.'/ticket')->assertNotFound();
    madadFlag('md_window', true);
    auth('web')->logout();
    app('auth')->forgetGuards();
    $this->get($this->address)->assertRedirect();
    $this->postJson($this->address.'/ticket')->assertUnauthorized();
    // An app's own token opens no page.
    $this->withToken(Fx::token($this->device))->postJson($this->address.'/ticket')->assertUnauthorized();
});

it('says why there is no ticket, and stops a page that asks again and again', function (): void {
    config(['madad.MC-13.tickets_per_minute' => 3]);
    app(SettingsRepository::class)->set('relay.url', '');
    $this->postJson($this->address.'/ticket')->assertStatus(503)->assertJsonPath('code', 'provider_not_configured');
    app(SettingsRepository::class)->set('relay.url', 'relay.example.com');
    callChecksFor($this->device, []);
    $this->postJson($this->address.'/ticket')->assertForbidden()->assertJsonPath('code', 'turned_off');
    $this->postJson($this->address.'/ticket');
    $this->postJson($this->address.'/ticket')->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate_limited');
});

it('speaks Urdu from right to left, and writes nothing of the call into the log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $said) use (&$logged): void {
        $logged[] = $said->message.json_encode($said->context);
    });
    $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $html = (string) $this->actingAs($this->person->refresh(), 'web')->get($this->address)->assertOk()->getContent();
    $this->postJson($this->address.'/ticket')->assertOk();

    expect($html)->toContain('<html lang="ur" dir="rtl">')->toContain('<title>آپ کی کال')->and(followData($html)['lang'])->toBe('ur')
        ->and(implode("\n", $logged))->not->toContain('SECRETTITLE')->not->toContain('eyJ');
});
