<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\MadadCall;
use App\Services\LibraryOrganiser;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Which saved agreement is the one of a call (docs/MADAD_API.md, "MM-12b"). Whose call it is and the flag are tried for
| every address together in MadadRoutesTest. Invented people and words only.
*/

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once dirname(__DIR__).'/Facts/Support/fact_world.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-01-05 08:20:00', 'UTC'));
    madadOpen(base_path('routes/madad'));
    $this->device = Fx::device();
    callChecksFor($this->device);
    $this->w = factsWorld($this->device->user, ['workspace_id' => $this->device->workspace_id]);
    $this->call = $this->w['session'];
    $this->ask = fn (?CaptureSession $call = null): TestResponse => $this->api($this->device->createToken('app', ['library:read'])->plainTextToken)
        ->getJson('/api/madad/calls/'.($call ?? $this->call)->id.'/agreement');
    /** An agreement that [$call] made at [$at] today, in [$file]. */
    $this->agreed = fn (string $at, array $more = [], ?CaptureSession $call = null, ?Client $file = null): ClientAgreement => factsAgreement(
        ['client' => $file ?? $this->w['client'], 'session' => $call ?? $this->call],
        ['lines' => ['call' => ($call ?? $this->call)->id, 'at' => "2027-01-05T{$at}:00.000000Z", 'points' => [['call' => ($call ?? $this->call)->id]]], ...$more],
    );
    /** The file chosen for the call, as its ticket has it. */
    $this->choose = fn (Client $file) => MadadCall::query()->create(['capture_session_id' => $this->call->id, 'workspace_id' => $this->device->workspace_id,
        'user_id' => $this->device->user_id, 'tickets' => 1, 'rights' => ['agreed'], 'client_id' => $file->id, 'file_version' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()]);
});

it('tells the id, the version and the languages of the newest agreement of the call, and nothing that stands in it', function (): void {
    ($this->ask)()->assertNotFound();

    $first = ($this->agreed)('08:01');
    $second = ($this->agreed)('08:05', ['version' => 2, 'root_id' => $first->id, 'previous_id' => $first->id]);
    // A later call changed the deal. That version is the other call's.
    $later = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'client_id' => $this->w['client']->id, 'workspace_id' => $this->device->workspace_id]);
    $third = ($this->agreed)('08:10', ['version' => 3, 'root_id' => $first->id, 'previous_id' => $second->id], $later);

    ($this->ask)()->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['data' => ['agreement' => $second->id, 'version' => 2, 'langs' => array_keys(factsShown()), 'agreed_at' => '2027-01-05T08:05:00.000000Z', 'taken_back' => false]]);
    ($this->ask)($later)->assertOk()->assertJsonPath('data.agreement', $third->id)->assertJsonPath('data.version', 3);
});

it('says that it was taken back, until both sides say yes again', function (): void {
    $first = ($this->agreed)('08:01');
    ProjectFacts::of($this->w['client']->id, (int) $this->device->workspace_id, (int) $this->device->user_id)->takeBack($first->id);
    ($this->ask)()->assertOk()->assertJsonPath('data', ['agreement' => $first->id, 'version' => 1, 'langs' => array_keys(factsShown()), 'agreed_at' => '2027-01-05T08:01:00.000000Z', 'taken_back' => true]);

    $again = ($this->agreed)('08:05');
    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $again->id)->assertJsonPath('data.taken_back', false);
});

it('names the one that stands when one yes changed two agreements and the other one was taken back', function (): void {
    [$website, $logo] = [($this->agreed)('08:01'), ($this->agreed)('08:01', ['version' => 4])];
    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $logo->id);
    ProjectFacts::of($this->w['client']->id, (int) $this->device->workspace_id, (int) $this->device->user_id)->takeBack($logo->id);
    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $website->id)->assertJsonPath('data.taken_back', false);
});

it('finds it in the file that was chosen for the call while the call is not filed yet', function (): void {
    ($this->choose)($this->w['client']);
    $this->call->forceFill(['client_id' => null])->saveQuietly();
    $deal = ($this->agreed)('08:01', ['capture_session_id' => null]);

    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $deal->id);
    // Filed where it belongs.
    $this->call->forceFill(['client_id' => $this->w['client']->id])->saveQuietly();
    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $deal->id);
});

it('finds none once the call was moved away, and says so when it is back', function (?string $to): void {
    ($this->choose)($this->w['client']);
    $deal = ($this->agreed)('08:01');
    $other = $to === null ? null : Fx::client($this->device->user, $to);
    app(LibraryOrganiser::class)->update($this->call->fresh(), ['client_id' => $other?->id]);
    expect($deal->fresh()->withdrawn_at)->not->toBeNull();
    ($this->ask)()->assertNotFound();

    app(LibraryOrganiser::class)->update($this->call->fresh(), ['client_id' => $this->w['client']->id]);
    ($this->ask)()->assertOk()->assertJsonPath('data.agreement', $deal->id)->assertJsonPath('data.taken_back', true);
})->with(['to another project' => 'Another of mine', 'out of its project' => null]);

it('finds none for a recording in the Trash, a project that is gone and a text that is not the one it was made with', function (Closure $change): void {
    ($this->choose)($this->w['client']);
    $deal = ($this->agreed)('08:01');
    ($this->ask)()->assertOk();
    $change($this->call, $this->w['client'], $deal);
    ($this->ask)()->assertNotFound();
})->with([
    'the recording is in the Trash' => fn (CaptureSession $call) => $call->delete(),
    'the project is gone' => fn (CaptureSession $call, Client $file) => $file->delete(),
    'another text' => fn (CaptureSession $call, Client $file, ClientAgreement $deal) => DB::table('client_agreements')->where('id', $deal->id)->update(['text' => Crypt::encryptString(ClientAgreement::exactText(1, factsShown('9,000')))]),
]);
