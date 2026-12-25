<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientFile;
use App\Services\Projects\ProjectLooks;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A project's look (2.0.0-cd, docs/API.md "Project looks and Overview"): an icon from the fixed list, a colour token
 * picked from the name until one is chosen, a one-line description, its files and its last activity.
 */
beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
});

it('answers a new project with the initials, the colour picked from its name and no description', function () {
    $this->postJson('/api/clients', ['name' => 'Acme Holdings'])->assertCreated()
        ->assertJsonPath('data.icon', null)
        ->assertJsonPath('data.color_token', 'indigo')
        ->assertJsonPath('data.color_token_chosen', false)
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.file_count', 0)
        ->assertJsonPath('data.last_activity_at', null)
        ->assertJsonPath('data.avatar', null)
        ->assertJsonPath('data.color', null);

    // CRC-32 of the trimmed, lower-case name, modulo 8 in teal, blue, indigo, purple, pink, red, amber, green.
    expect(ProjectLooks::defaultToken('Acme Holdings'))->toBe('indigo')
        ->and(ProjectLooks::defaultToken('  ACME holdings '))->toBe('indigo')
        ->and(ProjectLooks::defaultToken('Nova Clinics'))->toBe('blue')
        ->and(ProjectLooks::defaultToken('Acme'))->toBe('amber');
});

it('keeps a chosen icon, colour and description, and goes back to the default colour on null', function () {
    $id = $this->postJson('/api/clients', ['name' => 'Acme', 'icon' => 'building-store', 'color_token' => 'teal', 'description' => 'Spare parts shop'])
        ->assertCreated()->assertJsonPath('data.icon', 'building-store')->assertJsonPath('data.color_token', 'teal')
        ->assertJsonPath('data.color_token_chosen', true)->assertJsonPath('data.description', 'Spare parts shop')->json('data.id');

    // A chosen colour stays when the name changes; the default follows the name.
    $this->patchJson("/api/clients/{$id}", ['name' => 'Nova Clinics'])->assertOk()->assertJsonPath('data.color_token', 'teal');
    $this->patchJson("/api/clients/{$id}", ['color_token' => null])->assertOk()
        ->assertJsonPath('data.color_token', 'blue')->assertJsonPath('data.color_token_chosen', false);
    $this->patchJson("/api/clients/{$id}", ['name' => 'Acme'])->assertOk()->assertJsonPath('data.color_token', 'amber');

    // Every label colour may be picked, grey too; null takes the icon and the description away.
    foreach (['orange', 'yellow', 'lime', 'cyan', 'grey', 'green'] as $token) {
        $this->patchJson("/api/clients/{$id}", ['color_token' => $token])->assertOk()->assertJsonPath('data.color_token', $token);
    }
    $this->patchJson("/api/clients/{$id}", ['icon' => null, 'description' => null])->assertOk()
        ->assertJsonPath('data.icon', null)->assertJsonPath('data.description', null)->assertJsonPath('data.color_token', 'green');
    $this->patchJson("/api/clients/{$id}", ['description' => "  \n "])->assertOk()->assertJsonPath('data.description', null);

    expect(Client::query()->findOrFail($id)->only(['icon', 'color_token', 'description']))->toBe(['icon' => null, 'color_token' => 'green', 'description' => null]);
});

it('keeps a description on one line without control or bidi characters, the joiners and marks inside the text kept', function () {
    $id = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme'])->id;
    $cases = [
        "Phase one\r\nlaunch\tplan" => 'Phase one launch plan',
        "Admin \u{202E}tpircs\u{202C} page" => 'Admin tpircs page',
        "\u{2066}Shop\u{2069}\u{0007}\u{FEFF} website" => 'Shop website',
        "\u{200F}می\u{200C}خواهم\u{200F}" => "می\u{200C}خواهم",
        "Ali \u{200E}(Lahore)\u{200E} office\u{2028}" => "Ali \u{200E}(Lahore)\u{200E} office",
    ];
    foreach ($cases as $sent => $kept) {
        $this->patchJson("/api/clients/{$id}", ['description' => $sent])->assertOk()->assertJsonPath('data.description', $kept);
    }

    // A long run of spaces or marks is read once, not again from each of its characters.
    $started = microtime(true);
    $this->patchJson("/api/clients/{$id}", ['description' => 'a'.str_repeat(" \u{200E}", 200_000).'b'])->assertUnprocessable()->assertJsonStructure(['errors' => ['description']]);
    expect(ProjectLooks::description('Acme'.str_repeat(' ', 300_000)))->toBe('Acme')->and(microtime(true) - $started)->toBeLessThan(5.0);

    // The 140 characters are counted once cleaned: pasted text with line breaks still saves.
    $this->patchJson("/api/clients/{$id}", ['description' => str_repeat('a', 70)."\n\u{202E}\u{0000}".str_repeat('b', 69)])->assertOk()
        ->assertJsonPath('data.description', str_repeat('a', 70).' '.str_repeat('b', 69));
    $this->patchJson("/api/clients/{$id}", ['description' => str_repeat('ک', 140)])->assertOk();
    $this->patchJson("/api/clients/{$id}", ['description' => str_repeat('a', 141)])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['description']]);
    expect(Client::query()->findOrFail($id)->description)->toBe(str_repeat('ک', 140));
});

it('refuses an icon or a colour off the lists, and a description that is not text', function (array $body, string $field) {
    $id = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme'])->id;

    $this->patchJson("/api/clients/{$id}", $body)->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => [$field]]);
    $this->postJson('/api/clients', ['name' => 'Nova Clinics', ...$body])->assertUnprocessable()->assertJsonStructure(['errors' => [$field]]);
    expect(Client::query()->count())->toBe(1)->and(Client::query()->findOrFail($id)->only(['icon', 'color_token', 'description']))->toBe(['icon' => null, 'color_token' => null, 'description' => null]);
})->with([
    'an unknown icon' => [['icon' => 'skull'], 'icon'],
    'an icon in capitals' => [['icon' => 'Briefcase'], 'icon'],
    'an icon that is not text' => [['icon' => ['briefcase']], 'icon'],
    'a hex colour' => [['color_token' => '#26978f'], 'color_token'],
    'an unknown colour' => [['color_token' => 'magenta'], 'color_token'],
    'a description that is not text' => [['description' => ['Spare parts']], 'description'],
    'a description too long' => [['description' => str_repeat('x', 141)], 'description'],
]);

it('counts a project\'s files and answers its last activity, the newer of a recording started and a file added', function () {
    $client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $other = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Nova Clinics']);
    $this->makeReadySession($this->device, Fixtures::audio(3000), ['client_id' => $client->id, 'status' => 'completed', 'started_at' => Carbon::parse('2026-12-01T09:00:00Z')]);
    Carbon::setTestNow('2026-12-03T10:00:00Z');
    ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'user_id' => $client->user_id, 'client_id' => $client->id, 'name' => 'scope.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready']);
    ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'user_id' => $client->user_id, 'client_id' => $client->id, 'name' => 'Rules', 'mime' => 'text/plain', 'size_bytes' => 5, 'status' => 'ready']);
    Carbon::setTestNow();

    $listed = collect($this->getJson('/api/clients')->assertOk()->json('data'))->keyBy('id');
    expect($listed[$client->id])->toMatchArray(['file_count' => 2, 'session_count' => 1, 'last_activity_at' => '2026-12-03T10:00:00+00:00'])
        ->and($listed[$other->id])->toMatchArray(['file_count' => 0, 'session_count' => 0, 'last_activity_at' => null]);

    // A newer recording is the last activity; the workspace's client and a PATCH answer say the same.
    $this->makeReadySession($this->device, Fixtures::audio(3000), ['client_id' => $client->id, 'status' => 'completed', 'started_at' => Carbon::parse('2026-12-05T08:30:00Z')]);
    $this->getJson("/api/clients/{$client->id}/workspace")->assertOk()
        ->assertJsonPath('data.client.last_activity_at', '2026-12-05T08:30:00+00:00')->assertJsonPath('data.client.file_count', 2)
        ->assertJsonPath('data.client.color_token', 'amber')->assertJsonPath('data.client.icon', null)->assertJsonPath('data.client.description', null);
    $this->patchJson("/api/clients/{$client->id}", ['pinned' => true])->assertOk()
        ->assertJsonPath('data.last_activity_at', '2026-12-05T08:30:00+00:00')->assertJsonPath('data.file_count', 2);
});
