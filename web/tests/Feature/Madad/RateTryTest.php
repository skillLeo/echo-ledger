<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\CallChecksPage;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\CallNumbers;
use App\Services\Madad\CheckSwitches;
use App\Services\Madad\TryNumbers;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| "Good answer" and "Correct it" under a tried sentence (docs/MADAD_API.md, MM-15d): a count for the week, and nothing else.
| Who may press them at all is in routes/MM-15d.php.
*/

require_once __DIR__.'/Support/madad_routes.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-17 09:00:00', 'UTC')); // a Wednesday
    madadOpen(base_path('routes/madad'));
    madadFlag('md_people', true);
    $this->device = Fx::device();
});

function ratedTry(Device $device, array $body, ?Client $file = null): TestResponse
{
    $file ??= Client::factory()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id]);

    return test()->api(Fx::token($device))->postJson("/api/madad/projects/{$file->id}/try/rating", $body);
}

/** @return list<list<int|string>> week, check, good, wrong */
function triedCounts(): array
{
    return DB::table('madad_try_numbers')->orderBy('week')->orderBy('check')->get()
        ->map(fn (stdClass $row): array => [(string) $row->week, (int) $row->check, (int) $row->good, (int) $row->wrong])->all();
}

it('counts a good answer and a corrected one for the week and the check, and silence as check 0', function (): void {
    foreach ([['check' => 1, 'good' => true], ['check' => 1, 'good' => false], ['check' => 0, 'good' => true]] as $said) {
        ratedTry($this->device, $said)->assertNoContent();
    }
    ratedTry(Fx::device(), ['check' => 1, 'good' => true])->assertNoContent();

    expect(triedCounts())->toBe([['2027-03-15', 0, 1, 0], ['2027-03-15', 1, 2, 1]]);
});

it('counts the same word of one person about a check once a day, in whichever project and on whichever device', function (): void {
    ratedTry($this->device, ['check' => 4, 'good' => false])->assertNoContent();
    ratedTry($this->device, ['check' => 4, 'good' => false])->assertNoContent();
    ratedTry(Fx::device($this->device->user), ['check' => 4, 'good' => false])->assertNoContent();
    expect(triedCounts())->toBe([['2027-03-15', 4, 0, 1]]);

    $this->travel(25)->hours();
    ratedTry($this->device, ['check' => 4, 'good' => false])->assertNoContent();
    expect(triedCounts())->toBe([['2027-03-15', 4, 0, 2]]);
});

it('keeps no word of what is sent beside the two fields, in no table and no log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.json_encode($log->context);
    });
    ratedTry($this->device, ['check' => 1, 'good' => false, 'text' => 'QAMARSECRET', 'answer' => ['card' => 'QAMARSECRET']])->assertNoContent();
    $refused = ratedTry($this->device, ['check' => 'QAMARSECRET', 'good' => 'QAMARSECRET'])->assertStatus(422);
    $everything = implode("\n", array_map(fn (array $t): string => (string) json_encode(DB::table($t['name'])->get()), Schema::getTables(Schema::getCurrentSchemaListing())));

    expect($everything.implode("\n", $logged).$refused->getContent())->not->toContain('QAMARSECRET')
        ->and(Schema::getColumnListing('madad_try_numbers'))->toBe(['id', 'week', 'check', 'good', 'wrong'])->and(Schema::getForeignKeys('madad_try_numbers'))->toBe([]);
});

it('takes only a check there is, and a yes or a no', function (array $body): void {
    ratedTry($this->device, $body)->assertStatus(422);
    expect(triedCounts())->toBe([]);
})->with([
    'no check' => [['good' => true]], 'no such check' => [['check' => 10, 'good' => true]], 'below zero' => [['check' => -1, 'good' => true]],
    'nothing said' => [['check' => 1]], 'a word for a yes' => [['check' => 1, 'good' => 'maybe']],
]);

it('is only for a project of the person', function (): void {
    $other = Fx::device();
    $theirs = Client::factory()->create(['user_id' => $other->user_id, 'workspace_id' => $other->workspace_id]);
    ratedTry($this->device, ['check' => 1, 'good' => true], $theirs)->assertNotFound();
    expect(triedCounts())->toBe([]);
});

it('stands beside the checks for the super admin, and switches none of them off', function (): void {
    $week = CallNumbers::week(now());
    DB::table('madad_try_numbers')->insert([['week' => $week, 'check' => 4, 'good' => 3, 'wrong' => 900], ['week' => $week, 'check' => 0, 'good' => 12, 'wrong' => 5],
        ['week' => CallNumbers::week(now()->subWeeks(8)), 'check' => 4, 'good' => 70, 'wrong' => 70]]);
    config(['madad.MX-43.found' => []]); // here only what the tries themselves can switch off
    app(CheckSwitches::class)->look();
    expect(app(CheckSwitches::class)->offFor(Fx::user()))->toBe([])->and(TryNumbers::since($week))->toEqual([4 => ['good' => 3, 'wrong' => 900], 0 => ['good' => 12, 'wrong' => 5]]);

    Filament::setCurrentPanel('admin');
    Livewire::actingAs(Fx::user(['is_super_admin' => true]))->test(CallChecksPage::class)->assertOk()
        ->assertSee('3 good, 900 corrected')->assertSee('Sentences people tried where nothing would show: 12 good, 5 corrected.');
});
