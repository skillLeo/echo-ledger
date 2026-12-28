<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Services\Madad\SpeakTo;
use App\Services\Workspaces\Workspaces;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| How Arabic and Urdu speak to the person of a file, and of our user (docs/MADAD_API.md, MM-05): man, woman or not said. "Not said" is
| how it begins, and nobody guesses anything from a name. All names are invented.
*/

uses(ApiClient::class);

/** @param  list<string>  $contacts */
function speakFile(User $user, array $contacts = [], ?string $kind = 'client', string $name = 'James · Harbor Foods'): Client
{
    $file = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id, 'name' => $name, 'kind' => $kind]);
    foreach ($contacts as $contact) {
        $file->contacts()->create(['name' => $contact]);
    }

    return $file;
}

/** @param  array<string, mixed>|null  $body  what the app sends; null only asks */
function speakAsk(Client $file, ?array $body = null, ?User $by = null): TestResponse
{
    packDoor();
    $app = test()->api(Fx::token(Device::factory()->create(['user_id' => $by->id ?? $file->user_id, 'workspace_id' => $by->current_workspace_id ?? $file->workspace_id])));

    return $body === null ? $app->getJson("/api/madad/projects/{$file->id}/speak") : $app->putJson("/api/madad/projects/{$file->id}/speak", $body);
}

it('begins with not said, whatever the name is, and takes what our user says', function (): void {
    $file = speakFile(User::factory()->create(['name' => 'Fatima']), ['Mariam']);
    speakAsk($file)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['me' => null, 'people' => [['name' => 'Mariam', 'spoken_to_as' => null]]]);

    speakAsk($file, ['name' => ' mariam', 'spoken_to_as' => 'her'])->assertOk()->assertExactJson(['me' => null, 'people' => [['name' => 'Mariam', 'spoken_to_as' => 'her']]]);
    // The page after a call reads the same answer.
    expect(SpeakTo::of($file->refresh(), 'Mariam'))->toBe('her');

    // Taken back: the page after a call does not ask again either.
    speakAsk($file, ['name' => 'Mariam', 'spoken_to_as' => null])->assertOk()->assertJsonPath('people.0.spoken_to_as', null);
    expect(SpeakTo::of($file->refresh(), 'Mariam'))->toBeNull()->and(SpeakTo::isAnswered($file, 'Mariam'))->toBeTrue();
});

it('takes no other word and no other person, and keeps what stands', function (): void {
    $file = speakFile(User::factory()->create(), ['Mariam']);
    SpeakTo::sayOf($file, 'Mariam', 'her');
    foreach ([['name' => 'Mariam'], ['name' => 'Mariam', 'spoken_to_as' => 'both'], ['name' => 'Mariam', 'spoken_to_as' => ['her']], ['name' => 'Omar', 'spoken_to_as' => 'him'], ['spoken_to_as' => 'him']] as $wrong) {
        speakAsk($file, $wrong)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
    expect($file->refresh()->spoken_to_as)->toBe(['mariam' => 'her']);
});

it('has a row for each person of a company, and none for a product', function (): void {
    $user = User::factory()->create();
    $company = speakFile($user, ['Sara', 'Omar', 'sara ']);
    speakAsk($company, ['name' => 'Omar', 'spoken_to_as' => 'him'])->assertOk()
        ->assertJsonPath('people', [['name' => 'Sara', 'spoken_to_as' => null], ['name' => 'Omar', 'spoken_to_as' => 'him']]);
    speakAsk(speakFile($user, kind: 'project', name: 'New shop'))->assertOk()->assertJsonPath('people', []);
    speakAsk(speakFile($user, ['Sara'], 'team', 'Builders'))->assertOk()->assertJsonPath('people', [['name' => 'Sara', 'spoken_to_as' => null]]);
});

/** A part of the table that the app is held to as well: with whom a call is. */
function sameNames(string $part = 'rows'): array
{
    $rows = json_decode((string) file_get_contents(base_path('../services/madad-record/tests/same_name.json')), true, flags: JSON_THROW_ON_ERROR)[$part];
    expect($rows)->not->toBeEmpty();

    return $rows;
}

it('has a form only for the very same name, as the app does', function (): void {
    $user = User::factory()->create();
    foreach (sameNames() as ['person' => $person, 'call' => $call, 'same' => $same]) {
        $row = "[{$person}] and [{$call}]";
        // What was said on the person's page, read for a call; also of a contact beside another one.
        $file = speakFile($user, [$person, 'Zeta'], 'client', 'Harbour Works');
        SpeakTo::sayOf($file, $person, 'her');
        SpeakTo::sayOf($file, 'Zeta', 'him');
        foreach ([true, false] as $isPicked) {
            $who = SpeakTo::personOf($file->refresh(), $call, $isPicked);
            expect(SpeakTo::of($file, $who))->toBe($same ? 'her' : null, $row)
                // Then the page after that call asks, and does not take what is known of somebody else.
                ->and(SpeakTo::isAnswered($file, $who))->toBe($same, $row);
        }

        // What was said after a call, read on the page of the one person of a file.
        $file = speakFile($user, name: $person);
        SpeakTo::say($file, SpeakTo::personOf($file, $call, isPicked: true), 'her');
        expect(SpeakTo::people($file->refresh()))->toBe([['name' => $person, 'spoken_to_as' => $same ? 'her' : null]], $row);
    }
});

it('is that of the only person of a file when the call names nobody, as in the app', function (): void {
    $user = User::factory()->create();
    [$one, $two] = [speakFile($user, ['Sara'], 'client', 'Harbour Works'), speakFile($user, ['Sara', 'Zeta'], 'client', 'Harbour Works')];
    $nobody = speakFile($user, [], 'project', 'Harbour Works');
    foreach ([...sameNames('names_nobody'), ...sameNames('words')] as $call) {
        expect(SpeakTo::personOf($one, $call, isPicked: true))->toBe('Sara', "[{$call}]")
            // With more people nobody can tell, and a file that nobody picked says nothing of who it was.
            ->and(SpeakTo::personOf($two, $call, isPicked: true))->toBe($call, "[{$call}]")
            ->and(SpeakTo::personOf($nobody, $call, isPicked: true))->toBe($call, "[{$call}]")
            ->and(SpeakTo::personOf($one, $call, isPicked: false))->toBe($call, "[{$call}]");
    }
    foreach (sameNames('may_name_somebody') as $call) {
        expect(SpeakTo::personOf($one, $call, isPicked: true))->toBe($call, "[{$call}]");
    }
});

it('keeps what is said of a name that is only digits when something is said of another one', function (): void {
    $file = speakFile(User::factory()->create(), ['966501234567', 'Sara'], 'client', 'Harbour Works');
    foreach (['966501234567' => 'her', 'Sara' => 'him'] as $name => $form) {
        SpeakTo::sayOf($file, (string) $name, $form);
    }
    expect(SpeakTo::people($file->refresh()))->toBe([['name' => '966501234567', 'spoken_to_as' => 'her'], ['name' => 'Sara', 'spoken_to_as' => 'him']]);
});

it('does not take another caller for the one person of a file, and keeps what was said of both', function (): void {
    $file = speakFile(User::factory()->create());
    SpeakTo::say($file, 'Omar', 'him');
    SpeakTo::say($file, 'James', 'him');
    speakAsk($file)->assertJsonPath('people', [['name' => 'James · Harbor Foods', 'spoken_to_as' => null]]);
    speakAsk($file, ['name' => 'James · Harbor Foods', 'spoken_to_as' => 'her'])->assertOk()->assertJsonPath('people.0.spoken_to_as', 'her');
    expect($file->refresh()->spoken_to_as)->toBe(['omar' => 'him', 'james' => 'him', 'james · harbor foods' => 'her']);
});

it('is our user\'s own: nobody else reads it or changes it, also not in the same workspace', function (): void {
    $file = speakFile($owner = User::factory()->create(), ['Mariam']);
    SpeakTo::sayOf($file, 'Mariam', 'her');
    $mate = User::factory()->create();
    app(Workspaces::class)->addMember($owner->currentWorkspace, $mate);
    $mate->forceFill(['current_workspace_id' => $owner->current_workspace_id])->save();
    foreach ([User::factory()->create(), $mate] as $other) {
        speakAsk($file, null, $other)->assertNotFound();
        speakAsk($file, ['name' => 'Mariam', 'spoken_to_as' => 'him'], $other)->assertNotFound();
    }
    expect($file->refresh()->spoken_to_as)->toBe(['mariam' => 'her']);
});

it('takes it from our user about themselves, and gives it with every person of theirs', function (): void {
    $file = speakFile($user = User::factory()->create(['name' => 'Fatima']), ['Mariam']);
    packDoor();
    $app = fn () => $this->api(Fx::token(Device::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id])));
    $app()->getJson('/api/account')->assertOk()->assertJson(['spoken_to_as' => null]);
    $app()->patchJson('/api/account', ['spoken_to_as' => 'her'])->assertOk()->assertJsonPath('spoken_to_as', 'her')->assertJsonPath('name', 'Fatima');
    speakAsk($file)->assertJsonPath('me', 'her');
    $app()->patchJson('/api/account', ['spoken_to_as' => 'she'])->assertStatus(422)->assertJsonStructure(['error_codes' => ['spoken_to_as']]);
    // Another change leaves it as it is.
    $app()->patchJson('/api/account', ['name' => 'Fatima Khan'])->assertOk()->assertJsonPath('spoken_to_as', 'her');
    $app()->patchJson('/api/account', ['spoken_to_as' => null])->assertOk()->assertJsonPath('spoken_to_as', null);
    expect($user->refresh()->spoken_to_as)->toBeNull();
});
