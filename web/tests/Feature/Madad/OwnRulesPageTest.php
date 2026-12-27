<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Madad\Person;
use App\Livewire\Madad\OwnRules;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientRule;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Your rules" on the website. The words of a rule go to nobody but the person who presses Show: they stand in no page, in
| no state that Livewire sends along, and in no log.
*/

require_once __DIR__.'/Support/pack_world.php';

beforeEach(function (): void {
    // "Riyals" is SAR where the person has looked at a price in SAR. Before that the page asks which money it is.
    packAllLookedAt();
    ['user' => $this->person, 'file' => $this->file, 'rules' => $this->rules] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

function ownRules(object $test): Testable
{
    return Livewire::test(OwnRules::class, ['projectId' => $test->file->id]);
}

/** [$page] without its checksums, ids and tokens: any four digits can stand in those, and no rule does. */
function ownRulesReadable(string $page): string
{
    return (string) preg_replace('/[0-9A-Za-z]{20,}/', '', $page);
}

it('counts the rules and keeps their words out of the page and its state until Show is pressed', function (): void {
    $page = $this->get("/app/people/{$this->file->id}?tab=rules")->assertOk()->getContent();
    $part = ownRules($this);
    $all = ownRulesReadable($page.$part->html().json_encode($part->snapshot));

    expect($all)->toContain('Private rule')->toContain('Only you see this')->not->toContain('4,321')->not->toContain('4321')->not->toContain('No discount over')
        // The page offers "Not more than" to pick; of which rule it is true, nothing says.
        ->and(json_encode($part->snapshot))->not->toContain('at_most');
    $part->call('words', $this->rules['website'])->assertReturned(fn (array $said): bool => array_diff_key($said, ['seen' => true]) === ['text' => 'Never below 4,321 riyals', 'lang' => 'en', 'dir' => 'ltr']);
    expect($part->html().json_encode($part->snapshot))->not->toContain('4,321');
});

it('writes, changes and deletes a rule, and brings a deleted one back', function (): void {
    $part = ownRules($this);
    $part->call('read', 'Not below 4,500 SAR for the shop');
    $means = $part->effects['returns'][0];
    expect($means['whole'])->toBeTrue()->and($means)->not->toHaveKey('text');

    $part->call('add', 'Not below 4,500 SAR for the shop')->assertReturned(['done' => true])->assertDispatched('own-rules-changed');
    $rule = ClientRule::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->whereNotIn('id', array_values($this->rules))->sole();
    expect([$rule->op, $rule->value['value'], $rule->private])->toBe(['at_least', 4500, true]);

    $seen = $rule->updated_at->toIso8601String();
    $this->travel(1)->minutes();
    $part->call('change', $rule->id, $seen, 'Not below 4,800 SAR for the shop')->assertReturned(['done' => true]);
    expect($rule->refresh()->value['value'])->toBe(4800);
    // The same screen again, with what it had shown before: somebody changed the rule meanwhile.
    $part->call('change', $rule->id, $seen, 'Not below 100 SAR for the shop');
    expect($part->effects['returns'][0])->toBe(['why' => 'This rule was changed somewhere else. Look at it again.'])->and($rule->refresh()->value['value'])->toBe(4800);

    $part->call('remove', $rule->id);
    $gone = $part->effects['returns'][0];
    expect($gone['text'])->toBe('Not below 4,800 SAR for the shop')->and(ClientRule::query()->withoutGlobalScopes()->whereKey($rule->id)->exists())->toBeFalse();
    $part->call('add', $gone['text'], $gone['op'], $gone['kind'], $gone['topic'])->assertReturned(['done' => true]);
    expect(ClientRule::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->count())->toBe(3);
});

it('asks which money "riyals" is as long as nobody has looked at a price of the project', function (): void {
    ClientFact::query()->withoutGlobalScopes()->update(['verdict' => null, 'confirmed_at' => null]);
    $before = ClientRule::query()->withoutGlobalScopes()->count();
    ownRules($this)->call('add', 'Not below 4,500 riyals for the shop')->assertReturned(fn (array $said): bool => str_starts_with($said['why'] ?? '', 'Which money is it?'));

    expect(ClientRule::query()->withoutGlobalScopes()->count())->toBe($before);
});

it('never writes over a change made in another window: words and the moment they are from come together', function (): void {
    $id = $this->rules['website'];
    [$here, $there] = [ownRules($this), ownRules($this)];
    $here->call('words', $id);
    $old = $here->effects['returns'][0];
    $this->travel(1)->minutes();
    $there->call('change', $id, $old['seen'], 'Never below 6,000 riyals')->assertReturned(['done' => true]);

    $here->call('change', $id, $old['seen'], 'Never below 4,400 riyals')->assertReturned(['why' => 'This rule was changed somewhere else. Look at it again.']);
    $here->call('words', $id);
    $new = $here->effects['returns'][0];
    expect([$old['text'], $new['text']])->toBe(['Never below 4,321 riyals', 'Never below 6,000 riyals'])->and($new['seen'])->not->toBe($old['seen'])
        // The page shows words only beside the moment they are from: the new one is on the page now, the old one is not.
        ->and($here->html())->toContain("known('{$id}', '{$new['seen']}')")->not->toContain("known('{$id}', '{$old['seen']}')");
});

it('says in one line that a rule was deleted in another window, and shows the fresh list', function (string $press): void {
    $id = $this->rules['website'];
    [$here, $there] = [ownRules($this), ownRules($this)];
    $here->call('words', $id);
    $seen = $here->effects['returns'][0]['seen'];
    $there->call('remove', $id);
    expect($here->html())->toContain("known('{$id}'");

    $here->call(...['Show or Fix' => ['words', $id], 'Save' => ['change', $id, $seen, 'Never below 4,400 riyals'], 'Delete' => ['remove', $id]][$press])
        ->assertOk()->assertReturned(['why' => 'This rule was deleted somewhere else.', 'gone' => true])->assertDispatched('own-rules-changed');
    expect($here->html())->not->toContain($id)->and(ClientRule::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->count())->toBe(1);
})->with(['Show or Fix', 'Save', 'Delete']);

it('says the same when the page was drawn anew between Fix and Save, as Save reads the words first', function (): void {
    $id = $this->rules['website'];
    [$here, $there] = [ownRules($this), ownRules($this)];
    $here->call('words', $id);
    $seen = $here->effects['returns'][0]['seen'];
    $there->call('remove', $id);

    $here->call('read', 'Never below 4,400 riyals')->assertOk();
    expect($here->effects['returns'][0]['whole'])->toBeTrue()->and($here->html())->not->toContain($id);
    $here->call('change', $id, $seen, 'Never below 4,400 riyals')->assertOk()->assertReturned(['why' => 'This rule was deleted somewhere else.', 'gone' => true]);
    // A rule that this page never showed stays an address that does not exist.
    $new = ownRules($this);
    $new->call('change', $id, $seen, 'Never below 4,400 riyals')->assertStatus(404);
});

it('keeps the words that were typed while a rule was being saved', function (): void {
    $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/own-rules.test.mjs']);
    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
});

it('is an unknown address for somebody who may only look in the workspace, also while the page is open', function (): void {
    $part = ownRules($this);
    $this->person->workspaces()->updateExistingPivot($this->file->workspace_id, ['role' => WorkspaceRole::Viewer->value]);
    // A role is looked up once in a request; the next press is a new one.
    array_map(app()->forgetInstance(...), [Workspaces::class, ConsoleAccess::class]);
    $this->actingAs($this->person->fresh(), 'web');
    $before = ClientRule::query()->withoutGlobalScopes()->count();

    $part->call('add', 'Not below 4,500 SAR')->assertStatus(404);
    $this->get("/app/people/{$this->file->id}")->assertNotFound();
    $this->get('/app/people')->assertNotFound();
    expect(ClientRule::query()->withoutGlobalScopes()->count())->toBe($before);
});

it('keeps the topic of a rule whose words change but not what it is about', function (): void {
    $rule = ClientRule::query()->withoutGlobalScopes()->findOrFail($this->rules['website']);
    ownRules($this)->call('change', $rule->id, $rule->updated_at->toIso8601String(), 'Never below 4,900 SAR')->assertReturned(['done' => true]);
    expect($rule->refresh()->topic_id)->not->toBeNull();
    ownRules($this)->call('change', $rule->id, $rule->updated_at->toIso8601String(), 'Never before 3 January', 'never', 'date');
    expect($rule->refresh()->topic_id)->toBeNull();
});

it('says in plain words why a rule cannot be saved, and asks for what the words leave open', function (): void {
    $part = ownRules($this);
    $part->call('add', 'Not less than a fair price', 'at_least', 'price')->assertReturned(['why' => 'Write a number in it, for example 4,500 SAR.']);
    $part->call('add', "two\nlines");
    expect($part->effects['returns'][0])->toHaveKey('why');
    $part->call('add', str_repeat('a', 501));
    expect($part->effects['returns'][0])->toHaveKey('why');
    $part->call('read', 'The garden');
    expect($part->effects['returns'][0])->toMatchArray(['whole' => false, 'op' => false]);
    $before = ClientRule::query()->withoutGlobalScopes()->count();
    $part->call('add', 'The garden');
    expect(ClientRule::query()->withoutGlobalScopes()->count())->toBe($before);
});

it('is an unknown address for somebody else, and while it is off', function (): void {
    $other = User::factory()->create();
    $theirs = Client::factory()->create(['user_id' => $other->id]);
    $foreign = factsRule(['client' => $theirs], ['text' => 'MARKERTHEIRS'])->id;
    foreach (['words' => [$foreign], 'remove' => [$foreign], 'change' => [$foreign, now()->toIso8601String(), 'Never below 5 SAR']] as $method => $with) {
        ownRules($this)->call($method, ...$with)->assertStatus(404);
    }
    expect(ClientRule::query()->withoutGlobalScopes()->whereKey($foreign)->exists())->toBeTrue();
    Livewire::test(OwnRules::class, ['projectId' => $theirs->id])->assertStatus(404);

    $part = ownRules($this);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], []);
    $part->call('words', $this->rules['website'])->assertStatus(404);
});

it('writes no word of a rule into a log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.json_encode($line->context);
    });
    $part = ownRules($this);
    $part->call('add', 'Not below 7,771 SAR for MARKERRULE');
    $part->call('add', 'MARKERRULE not less than a fair price', 'at_least', 'price');
    Livewire::test(Person::class, ['project' => $this->file->id]);
    expect(implode("\n", $logged))->not->toContain('MARKERRULE')->not->toContain('7,771');
});
