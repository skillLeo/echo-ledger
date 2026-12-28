<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Models\AccountExport;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\AccountExporter;
use App\Services\InterfaceFlags;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| How our user is spoken to, in their own account (docs/API.md, 2.0.0-dc): the answer, its change and the export have it only where
| Madad's door is open for the person. For everybody else the account is what it was, key by key. What somebody said stays theirs: it is
| kept when the door closes, stands in their export and goes with their account. All names are invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    Mail::fake();
    Storage::fake('recordings');
    $this->user = Fx::user(['name' => 'Fatima', 'email' => 'fatima@example.test']);
    $this->token = Fx::token(Fx::device($this->user->fresh(), ['workspace_id' => $this->user->current_workspace_id]));
});

/** @param  list<int>|null  $workspaces  only there; null: for everyone */
function speakDoor(bool $isOpen = true, array $flags = [InterfaceFlags::MD_WINDOW, InterfaceFlags::MD_PEOPLE], ?array $workspaces = null): void
{
    config(['madad.open' => $isOpen]);
    foreach ([InterfaceFlags::MD_WINDOW, InterfaceFlags::MD_PEOPLE] as $flag) {
        $isOn = $isOpen && in_array($flag, $flags, true);
        app(InterfaceFlags::class)->set($flag, $isOn && $workspaces === null, 0, $isOn ? $workspaces ?? [] : [], [], $isOn && $workspaces === null ? 'everyone' : 'off');
    }
}

/** @param  array<string, mixed>|null  $body  what the app changes; null only asks */
function speakAccount(?array $body = null, ?string $token = null): TestResponse
{
    $app = test()->api($token ?? test()->token);

    return $body === null ? $app->getJson('/api/account') : $app->patchJson('/api/account', $body);
}

/** @return array{account: array<string, mixed>, projects: list<array<string, mixed>>} the list of the person's export */
function speakExport(User $user): array
{
    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    app(RecordingFiles::class)->decryptToFile((string) $export->fresh()->path, $path, $export->id);
    $zip = new ZipArchive;
    $zip->open($path);
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    $zip->close();
    @unlink($path);

    return $manifest;
}

/** The answer to the code that changes the address of the account. */
function speakNewEmail(string $email): TestResponse
{
    test()->api(test()->token)->postJson('/api/account/email', ['email' => $email, 'password' => 'password'])->assertStatus(202);

    return test()->api(test()->token)->postJson('/api/account/email/confirm', ['code' => Mail::queued(EmailCodeMail::class)->last()->code])->assertOk();
}

it('is nowhere in the account while the door is shut', function (Closure $shut): void {
    $shut();
    Fx::client($this->user, 'Harbor Foods');
    $before = array_keys(speakAccount()->assertOk()->assertJsonMissingPath('spoken_to_as')->json());

    // As any word the server does not know: alone it changes nothing, beside a name only the name counts, whatever it says.
    $unknown = speakAccount(['a_word_nobody_knows' => 'her'])->assertStatus(422)->json();
    expect(speakAccount(['spoken_to_as' => 'her'])->assertStatus(422)->json())->toBe($unknown);
    foreach (['her', 'she', null, ['her']] as $said) {
        expect(array_keys(speakAccount(['name' => 'Fatima Khan', 'spoken_to_as' => $said])->assertOk()->assertJsonPath('name', 'Fatima Khan')->json()))->toBe($before);
    }
    expect($this->user->fresh()->spoken_to_as)->toBeNull();

    expect(array_keys(speakNewEmail('new.fatima@example.test')->json()))->toBe($before);

    $export = speakExport($this->user->fresh());
    expect(array_keys($export['account']))->toBe(['name', 'email', 'created_at'])->and($export['projects'])->toHaveCount(1)->and($export['projects'][0])->not->toHaveKey('spoken_to_as');
})->with([
    'as the server starts' => [fn () => null],
    'the door is open, but no switch of Madad' => [fn () => speakDoor(flags: [])],
    'the switches are on, but the door is shut' => [function (): void {
        speakDoor();
        config(['madad.open' => false]);
    }],
    'open, but in another workspace' => [fn () => speakDoor(workspaces: [Fx::user()->current_workspace_id])],
]);

it('is in the account, its change and its export where the door is open', function (array $flags): void {
    speakDoor(flags: $flags);
    Fx::client($this->user, 'Harbor Foods');
    speakAccount()->assertOk()->assertJson(['spoken_to_as' => null])->assertJsonStructure(['language', 'spoken_to_as', 'retention']);
    expect(speakExport($this->user)['account'])->toHaveKey('spoken_to_as', null)->and(speakExport($this->user)['projects'][0])->toHaveKey('spoken_to_as', null);

    speakAccount(['spoken_to_as' => 'her'])->assertOk()->assertJsonPath('spoken_to_as', 'her')->assertJsonPath('name', 'Fatima');
    speakAccount(['name' => 'X', 'spoken_to_as' => 'she'])->assertStatus(422)->assertJsonStructure(['error_codes' => ['spoken_to_as']]);
    speakNewEmail('new.fatima@example.test')->assertJsonPath('spoken_to_as', 'her')->assertJsonPath('name', 'Fatima');
    expect(speakExport($this->user->fresh())['account']['spoken_to_as'])->toBe('her');

    speakAccount(['spoken_to_as' => null])->assertOk()->assertJson(['spoken_to_as' => null]);
    expect($this->user->fresh()->spoken_to_as)->toBeNull();
    // The app shows the choice with the one switch, the website with the other: either is enough, as for the people of a file.
})->with(['both switches' => [[InterfaceFlags::MD_WINDOW, InterfaceFlags::MD_PEOPLE]], 'only the call window' => [[InterfaceFlags::MD_WINDOW]], 'only the pages of people' => [[InterfaceFlags::MD_PEOPLE]]]);

it('counts where the device is, not where the person looked last', function (): void {
    $second = app(Workspaces::class)->createFor($this->user, 'Second');
    $there = Fx::token(Device::factory()->create(['user_id' => $this->user->id, 'workspace_id' => $second->id]));
    speakDoor(workspaces: [$second->id]);

    speakAccount(token: $there)->assertOk()->assertJson(['spoken_to_as' => null])->assertJsonStructure(['spoken_to_as']);
    speakAccount()->assertOk()->assertJsonMissingPath('spoken_to_as');
    speakAccount(['spoken_to_as' => 'her'])->assertStatus(422);
    speakAccount(['spoken_to_as' => 'him'], $there)->assertOk()->assertJsonPath('spoken_to_as', 'him');
});

it('keeps what somebody said when the door closes: hidden from the apps, in their export, gone with the account', function (): void {
    speakDoor();
    $file = Fx::client($this->user, 'Harbor Foods');
    $quiet = Fx::client($this->user, 'Bright Ideas');
    speakAccount(['spoken_to_as' => 'her'])->assertOk();
    $file->forceFill(['spoken_to_as' => ['harbor foods' => 'him']])->save();

    speakDoor(false);
    speakAccount()->assertOk()->assertJsonMissingPath('spoken_to_as');
    // Between the reading and the saving of an app the door closed: refused, and nothing is lost.
    speakAccount(['spoken_to_as' => null])->assertStatus(422);
    speakAccount(['name' => 'Fatima Khan', 'spoken_to_as' => null])->assertOk()->assertJsonMissingPath('spoken_to_as');
    expect($this->user->fresh()->spoken_to_as)->toBe('her');
    $export = speakExport($this->user->fresh());
    expect($export['account']['spoken_to_as'])->toBe('her');
    $of = array_column($export['projects'], null, 'id');
    expect($of[$file->id]['spoken_to_as'])->toBe(['harbor foods' => 'him'])->and($of[$quiet->id])->not->toHaveKey('spoken_to_as');

    // The door opens again, and it is there as it was said.
    speakDoor();
    speakAccount()->assertOk()->assertJsonPath('spoken_to_as', 'her');

    speakDoor(false);
    $this->user->fresh()->forceFill(['deletes_at' => now()->subMinute(), 'deletion_requested_at' => now()->subDays(7)])->save();
    expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)
        ->and(DB::table('users')->whereNotNull('spoken_to_as')->count())->toBe(0)->and(DB::table('clients')->whereNotNull('spoken_to_as')->count())->toBe(0);
});

it('leaves an app of 2.3.1 as it was, with the door open too', function (): void {
    // It knows nothing of the field: it changes the name, the language and the colour, each alone, and reads the same answer.
    speakDoor(false);
    $before = speakAccount()->assertOk()->json();
    speakDoor();
    $now = speakAccount()->assertOk()->json();
    expect(array_diff_key($now, ['spoken_to_as' => true]))->toBe($before);

    speakAccount(['spoken_to_as' => 'him'])->assertOk();
    foreach ([['name' => 'Fatima Khan'], ['language' => 'ur'], ['avatar_color' => 3]] as $change) {
        speakAccount($change)->assertOk()->assertJson($change)->assertJsonPath('spoken_to_as', 'him');
    }
    speakAccount([])->assertStatus(422)->assertJsonPath('error_codes.name', [['code' => 'required']]);
    expect($this->user->fresh()->spoken_to_as)->toBe('him');
});
