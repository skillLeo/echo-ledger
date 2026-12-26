<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Spending;
use App\Services\SettingsRepository;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/papers_to_say_yes_to.php';
require_once __DIR__.'/Support/spending.php';

/*
| Papers that wait for a yes to their price (docs/MADAD_API.md, MM-03d): what each costs, the yes to that very sum, how far the
| reading is, and which could not be read. When a paper waits at all is in ReadPapersTest; who gets a 404 or a 403 at each
| address is in MadadRoutesTest. Invented firms and prices only.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    config(['madad.MM-03d.a_minute' => 300]);
    madadOpen(base_path('routes/madad'));
    $this->w = yesWorld();
    $this->w['device'] = Fx::device($this->w['user']);
});

/** @param  array<string, mixed>|null  $body  null: only look */
function yesAsk(array $w, ?array $body = null, ?object $device = null): TestResponse
{
    $api = test()->api(Fx::token($device ?? $w['device']));
    $uri = "/api/madad/projects/{$w['client']->id}/old-papers";

    return $body === null ? $api->getJson($uri) : $api->postJson($uri.'/read', $body);
}

function yesPaid(): int
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'client_paper_facts')->count();
}

it('names each paper that waits with its price, and reads it for a yes to that very sum and nothing less', function () {
    $long = yesPaper($this->w, 'Contract', 11);
    yesRun();
    yesAsk($this->w)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
        'papers' => [['paper_id' => $long->id, 'name' => 'Contract', 'pages' => 11, 'usd' => 0.51, 'again' => false]], 'price' => ['papers' => 1, 'pages' => 11, 'usd' => 0.51],
        'more' => 0, 'counting' => 0, 'waiting' => 0, 'done' => 0, 'waits_for' => null, 'look_again' => false, 'failed' => [], 'off' => null,
        'credits_left_usd' => yesAsk($this->w)->json('data.credits_left_usd'),
    ]]);

    yesAsk($this->w, ['paper_ids' => [$long->id], 'usd' => 0.50])->assertConflict()->assertJson(['code' => 'price_changed', 'price' => ['papers' => 1, 'pages' => 11, 'usd' => 0.51]]);
    foreach ([[], ['usd' => 1], ['paper_ids' => [], 'usd' => 1], ['paper_ids' => [$long->id]], ['paper_ids' => $long->id, 'usd' => 1], ['paper_ids' => [$long->id], 'usd' => -1], ['paper_ids' => ['x'], 'usd' => 1]] as $none) {
        yesAsk($this->w, $none)->assertUnprocessable();
    }
    yesRun();
    expect($this->model->asked)->toBe([])->and(yesPaid())->toBe(0);

    yesAsk($this->w, ['paper_ids' => [$long->id], 'usd' => 0.51])->assertStatus(202)->assertJson(['data' => ['papers' => [], 'waiting' => 1, 'done' => 0, 'look_again' => true]]);
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['papers' => [], 'waiting' => 0, 'done' => 1, 'look_again' => false]]);
    expect(paperFacts($long))->toHaveCount(1);
});

it('counts an old paper for nothing when somebody looks, and says when to look again', function () {
    $old = yesPaper($this->w, 'Old offer', 4, days: 30);
    yesAsk($this->w)->assertJson(['data' => ['papers' => [], 'counting' => 1, 'look_again' => true]]);
    // Whoever is faster than the counting has seen no price.
    yesAsk($this->w, ['paper_ids' => [$old->id], 'usd' => 99])->assertConflict()->assertJson(['code' => 'price_changed']);
    yesRun();
    expect($this->model->asked)->toBe([])->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
    yesAsk($this->w)->assertJson(['data' => ['papers' => [['name' => 'Old offer', 'pages' => 4, 'usd' => 0.18]], 'counting' => 0, 'look_again' => false]]);
});

it('reads only the papers they said yes to', function () {
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['price' => ['papers' => 2, 'pages' => 23, 'usd' => 1.05]]]);
    yesAsk($this->w, ['paper_ids' => [$two->id], 'usd' => 0.54])->assertStatus(202)->assertJson(['data' => ['papers' => [['name' => 'One']], 'waiting' => 1]]);
    yesRun();
    expect(paperState($two)['state'])->toBe('read')->and(paperState($one))->toBe(['state' => 'waiting', 'reason' => 'long']);
});

it('does not take the yes to one sum for another paper that came while they looked', function () {
    $one = yesPaper($this->w, 'One', 11);
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['price' => ['usd' => 0.51]]]);
    $new = yesPaper($this->w, 'New', 11);
    yesRun();
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202)->assertJson(['data' => ['papers' => [['name' => 'New']]]]);
    yesRun();
    expect(paperState($new))->toBe(['state' => 'waiting', 'reason' => 'long']);
});

it('reads once and pays once when two devices say yes', function () {
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    $other = Fx::device($this->w['user']);
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202);
    // The other one still shows both, and says yes to both.
    yesAsk($this->w, ['paper_ids' => [$one->id, $two->id, $two->id], 'usd' => 1.05], $other)->assertStatus(202)->assertJson(['data' => ['waiting' => 2, 'papers' => []]]);
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202);
    yesRun();
    $paid = yesPaid();
    // And once more when all is read: the answer was lost on the way.
    yesAsk($this->w, ['paper_ids' => [$one->id, $two->id], 'usd' => 1.05], $other)->assertStatus(202)->assertJson(['data' => ['done' => 2, 'waiting' => 0]]);
    yesRun();
    expect(yesPaid())->toBe($paid)->and($this->model->asked)->toHaveCount($paid)->and(paperFacts($one))->toHaveCount(1)->and(paperFacts($two))->toHaveCount(1);
});

it('reads nothing for a yes to a paper that went between the price and the yes', function (Closure $went) {
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    $went($this->w, ClientFile::query()->findOrFail($one->id));
    yesAsk($this->w, ['paper_ids' => [$one->id, $two->id], 'usd' => 1.05])->assertNotFound();
    yesRun();
    expect($this->model->asked)->toBe([]);
    yesAsk($this->w)->assertJson(['data' => ['papers' => [['name' => 'Two']], 'price' => ['usd' => 0.54]]]);
})->with([
    'deleted' => [fn (array $w, ClientFile $paper) => app(ClientWorkspace::class)->deleteFile($paper)],
    'in another project' => [fn (array $w, ClientFile $paper) => $paper->forceFill(['client_id' => Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id])->id])->save()],
]);

it('says so when Madad\'s own month does not hold it, without a sum, and reads nothing', function () {
    spendPlan($this->w['user'], (int) $this->w['client']->workspace_id, 'pro');
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    spendBooked($this->w, 'client_call_facts', 1000 - 52);
    yesAsk($this->w, ['paper_ids' => [$one->id, $two->id], 'usd' => 1.05])->assertForbidden()->assertJson(['code' => 'ai_budget_reached', 'message' => Spending::TOO_MUCH]);
    yesRun();
    expect($this->model->asked)->toBe([])->and(Spending::TOO_MUCH)->not->toMatch('/[0-9$]/');
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202)->assertJson(['data' => ['waiting' => 1]]);
});

it('says so when the credits do not pay it, and reads nothing', function () {
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.52);
    [$one, $two] = [yesPaper($this->w, 'One', 11), yesPaper($this->w, 'Two', 12)];
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['credits_left_usd' => 0.52, 'price' => ['usd' => 1.05], 'off' => null]]);
    yesAsk($this->w, ['paper_ids' => [$one->id, $two->id], 'usd' => 1.05])->assertConflict()->assertJson(['code' => 'not_enough_credits', 'message' => 'You have $0.52 of AI credits left this month. That is not enough for this.']);
    yesRun();
    expect($this->model->asked)->toBe([]);
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202)->assertJson(['data' => ['waiting' => 1]]);
});

it('says what a paper waits for when the credits ended after the yes', function () {
    $one = yesPaper($this->w, 'One', 11);
    yesRun();
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.1);
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['papers' => [], 'waiting' => 1, 'waits_for' => 'credits', 'look_again' => false]]);
});

it('offers one that could not be read once more, with its price, and names those that nobody can read', function () {
    $one = yesPaper($this->w, 'One', 11);
    yesRun();
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202);
    $this->model->during = static fn () => throw new NotRead('refused');
    yesRun();
    $locked = yesPaper($this->w, 'Locked', 1);
    $strange = yesPaper($this->w, 'Strange', 1);
    foreach ([[$locked, 'password'], [$strange, 'broken']] as [$paper, $why]) {
        ClientFactSource::query()->where('client_file_id', $paper->id)->update(['state' => 'failed', 'reason' => $why, 'pages' => null]);
    }
    $now = yesAsk($this->w)->assertJson(['data' => ['papers' => [['name' => 'One', 'usd' => 0.51, 'again' => true]]]])->json('data.failed');
    expect(collect($now)->pluck('why', 'name')->all())->toEqual(['Locked' => 'password', 'Strange' => 'not_readable']);

    $this->model->during = null;
    yesAsk($this->w, ['paper_ids' => [$one->id], 'usd' => 0.51])->assertStatus(202);
    yesRun();
    expect(paperState($one)['state'])->toBe('read');
});

it('shows a list somebody sees the end of, and says how many follow', function () {
    config(['madad.MM-03d.most_papers' => 2]);
    $papers = array_map(function (int $n): ClientFile {
        $this->travel(1)->seconds();

        return yesPaper($this->w, "Paper $n", 11);
    }, [1, 2, 3]);
    yesRun();
    yesAsk($this->w)->assertJson(['data' => ['papers' => [['name' => 'Paper 3'], ['name' => 'Paper 2']], 'price' => ['papers' => 2, 'usd' => 1.02], 'more' => 1]]);
    yesAsk($this->w, ['paper_ids' => array_column($papers, 'id'), 'usd' => 1.53])->assertUnprocessable();
});

it('reads nothing while the notes are off, without a key, or while the reading is switched off', function (Closure $off, int $status, string $code) {
    $long = yesPaper($this->w, 'Contract', 11);
    yesRun();
    $off($this->w);
    yesAsk($this->w)->assertOk()->assertJson(['data' => ['papers' => [['name' => 'Contract']], 'off' => ['code' => $code]]]);
    yesAsk($this->w, ['paper_ids' => [$long->id], 'usd' => 0.51])->assertStatus($status)->assertJson(['code' => $code]);
    yesRun();
    expect($this->model->asked)->toBe([])->and(paperState($long))->toBe(['state' => 'waiting', 'reason' => 'long']);
})->with([
    'the file' => [fn (array $w) => $w['client']->update(['ai_notes' => false]), 409, 'ai_notes_off'],
    'no key' => [fn (array $w) => app(CredentialVault::class)->put('anthropic', 'api_key', ''), 409, 'ai_unavailable'],
    'no model' => [fn (array $w) => app()->offsetUnset(FactModel::class), 409, 'ai_unavailable'],
    'the switch of the papers' => [fn () => config(['madad.MX-20.papers' => false]), 409, 'ai_unavailable'],
    'the switch of the reading' => [fn (array $w) => app(AiSteps::class)->set(Paying::STEP, false, 60_000, 5, 50, (int) $w['user']->id), 409, 'ai_unavailable'],
    'no credits' => [fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.0), 403, 'ai_budget_reached'],
]);

it('counts and asks nothing once Madad is shut for the person', function (Closure $gone) {
    yesPaper($this->w, 'Old offer', 4, days: 30);
    $gone($this->w);
    yesAsk($this->w)->assertNotFound();
    yesRun();
    expect(ClientFactSource::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'the project' => [fn (array $w) => $w['client']->delete()],
    'the door' => [fn () => config(['madad.open' => false])],
    'the switch' => [fn () => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off')],
]);
