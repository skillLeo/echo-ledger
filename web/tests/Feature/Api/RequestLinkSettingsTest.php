<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\RequestLink;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Request messages" (since 2.0.0-cc), link settings: what a link's message page takes. Set when the link is
 * made and changed with PATCH; served whatever the flag, which decides only whether they are used.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
});

const LINK_SETTINGS_DEFAULTS = ['message_max_chars' => 20000, 'voice_note_max_minutes' => 30, 'name_required' => false, 'email_required' => false, 'submissions' => 0];

describe('making a link', function () {
    it('answers the message page\'s settings, with their defaults, on create and in the list', function () {
        $made = $this->postJson('/api/request-links', ['client_id' => $this->project->id])->assertCreated()->json('data');

        expect($made)->toMatchArray(LINK_SETTINGS_DEFAULTS)
            ->and($this->getJson('/api/request-links')->assertOk()->json('data.0'))->toMatchArray(LINK_SETTINGS_DEFAULTS);
    });

    it('takes the four settings when the link is made', function () {
        $made = $this->postJson('/api/request-links', ['message_max_chars' => 1000, 'voice_note_max_minutes' => 60, 'name_required' => true, 'email_required' => true])
            ->assertCreated()->json('data');

        expect($made)->toMatchArray(['message_max_chars' => 1000, 'voice_note_max_minutes' => 60, 'name_required' => true, 'email_required' => true, 'submissions' => 0]);
    });

    it('refuses a setting out of range with the field named', function (string $field, mixed $value) {
        $this->postJson('/api/request-links', [$field => $value])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
        expect(RequestLink::withoutGlobalScopes()->count())->toBe(0);
    })->with([
        'too few characters' => ['message_max_chars', 999],
        'too many characters' => ['message_max_chars', 50001],
        'a voice note of no minutes' => ['voice_note_max_minutes', 0],
        'a voice note over an hour' => ['voice_note_max_minutes', 61],
        'a name rule that is not yes or no' => ['name_required', 'maybe'],
        'an email rule sent empty' => ['email_required', null],
    ]);
});

describe('PATCH /api/request-links/{id}', function () {
    it('changes any of the four and leaves the rest as they were', function () {
        $id = $this->postJson('/api/request-links', ['max_files' => 5])->assertCreated()->json('data.id');

        $changed = $this->patchJson("/api/request-links/{$id}", ['message_max_chars' => 5000, 'email_required' => true])->assertOk()->json('data');
        expect($changed)->toMatchArray(['id' => $id, 'max_files' => 5, 'message_max_chars' => 5000, 'voice_note_max_minutes' => 30, 'name_required' => false, 'email_required' => true])
            ->and($changed)->not->toHaveKey('url');

        $this->patchJson("/api/request-links/{$id}", ['voice_note_max_minutes' => 1, 'title' => 'Not this way', 'max_files' => 99])->assertOk()
            ->assertJsonPath('data.voice_note_max_minutes', 1)->assertJsonPath('data.max_files', 5)->assertJsonPath('data.message_max_chars', 5000);
        expect(RequestLink::withoutGlobalScopes()->findOrFail($id)->title)->not->toBe('Not this way');
    });

    it('refuses a value out of range and changes nothing', function () {
        $id = $this->postJson('/api/request-links', [])->assertCreated()->json('data.id');

        $this->patchJson("/api/request-links/{$id}", ['message_max_chars' => 60000, 'name_required' => true])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['message_max_chars']);
        expect(RequestLink::withoutGlobalScopes()->findOrFail($id))->message_max_chars->toBe(20000)->name_required->toBeFalse();
    });

    it('answers 404 not_found for a link that is not the caller\'s', function () {
        $id = $this->postJson('/api/request-links', [])->assertCreated()->json('data.id');
        [, $otherToken] = $this->enroll();

        $this->asToken($otherToken)->patchJson("/api/request-links/{$id}", ['name_required' => true])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->asToken($otherToken)->patchJson('/api/request-links/01ARZ3NDEKTSV4RRFFQ69G5FAV', ['name_required' => true])->assertNotFound()->assertJsonPath('code', 'not_found');
        expect(RequestLink::withoutGlobalScopes()->findOrFail($id)->name_required)->toBeFalse();
    });
});
