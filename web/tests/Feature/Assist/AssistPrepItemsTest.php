<?php

declare(strict_types=1);

use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistUsage;
use App\Models\UsageLedgerEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Get ready's bubbles (V23-14, docs/API_ASSIST.md "Preps"): text, files, photos, voice notes and the saved CV, added to
 * a prep's sections; read on the server, encrypted, limited per plan by config/assist_prep.php, and gone with the prep.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

function prepApi(object $test, string $plan = 'pro'): array
{
    $device = assistPerson($plan);
    $api = (fn () => $this->api(Fx::token($device)))->call($test);
    $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->assertCreated()->json();

    return [$api, $prep['id'], $device];
}

it('adds a typed bubble, keeps it encrypted, tags its language and lists it without its text', function () {
    [$api, $id] = prepApi($this);

    $item = $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods, Faisalabad. Field sales to shops.'])
        ->assertCreated()->json();

    expect($item)->toMatchArray(['section' => 'job', 'kind' => 'text', 'status' => 'ready', 'language' => 'en', 'edited' => false, 'position' => 0]);
    expect((string) DB::table('assist_prep_items')->where('id', $item['id'])->value('text'))->not->toContain('Mehran');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'extra', 'text' => 'میرا نوٹس پیریڈ ایک مہینہ ہے'])->assertCreated()->assertJsonPath('language', 'ur');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'extra', 'text' => 'Main ne 2 saal sales ki hai aur mera notice period ek mahina hai'])->assertJsonPath('language', 'roman_ur');

    $list = $api->getJson('/api/assist/preps')->json('data.0');
    expect($list['items'])->toHaveCount(3)->and($list['items'][0])->not->toHaveKey('text');
    $one = $api->getJson("/api/assist/preps/{$id}")->json();
    expect($one['items'][0]['text'])->toContain('Mehran Foods')
        ->and($one['limits'])->toMatchArray(['files' => 10, 'pages' => 30, 'voice_notes' => 10, 'saved_cvs' => 3, 'corrections' => 5, 'file_mb' => 20, 'voice_seconds' => 180]);
});

it('refuses an unknown section, an empty or too long bubble, as codes', function () {
    [$api, $id] = prepApi($this);

    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'diary', 'text' => 'x'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => '  '])->assertStatus(422);
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => str_repeat('a', 20001)])->assertStatus(422);
});

it('edits, moves and deletes a bubble; an edited one is marked', function () {
    [$api, $id] = prepApi($this);
    $one = $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'One'])->json('id');
    $two = $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Two'])->json('id');

    $api->patchJson("/api/assist/preps/{$id}/items/{$one}", ['text' => 'One, fixed'])->assertOk()->assertJsonPath('edited', true);
    $api->patchJson("/api/assist/preps/{$id}/items/{$two}", ['section' => 'cv'])->assertOk()->assertJsonPath('section', 'cv');
    $api->patchJson("/api/assist/preps/{$id}/items/{$one}", ['position' => 5])->assertOk()->assertJsonPath('position', 5);
    $api->deleteJson("/api/assist/preps/{$id}/items/{$two}")->assertNoContent();

    expect(AssistPrepItem::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$one]);
});

it('reads a Word file and a text file at once, and a PDF and a photo on the prep queue, keeping the originals encrypted', function () {
    $ai = fakePrepAi();
    [$api, $id] = prepApi($this);

    $text = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'job', 'file' => UploadedFile::fake()->createWithContent('job.md', "# Sales Executive\nField sales.")], ['Accept' => 'application/json'])
        ->assertCreated()->json();
    expect($text)->toMatchArray(['kind' => 'file', 'status' => 'ready', 'mime' => 'text/markdown', 'name' => 'job.md']);

    $pdf = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPdf()], ['Accept' => 'application/json'])->assertCreated()->json();
    $photo = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->assertCreated()->json();

    // The queue is sync here: read by the time the answer comes back.
    $read = AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($pdf['id']);
    expect($read->status)->toBe('ready')->and($read->text)->toContain('Qureshi Textiles')->and($read->pages)->toBe(1);
    $image = AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($photo['id']);
    expect($image->text)->toContain('25%');
    // The photo was scaled to the long edge before it was read.
    $sent = collect($ai->calls)->firstWhere('call', 'image');
    $stored = Storage::disk('recordings')->get((string) $read->path);
    expect($stored)->not->toContain('Qureshi')->and($read->path)->toStartWith('assist-prep/');
    // Each read is billed to the prep, as prep_read.
    expect(AssistUsage::query()->where('assist_prep_id', $id)->pluck('kind')->all())->toBe(['prep_read', 'prep_read'])
        ->and(AssistUsage::query()->whereNull('assist_session_id')->count())->toBe(2);
    expect($sent['input'][0])->toBe('image/jpeg');
});

it('refuses a file it cannot read, one too large, and a PDF over the plan\'s pages, as codes', function () {
    fakePrepAi();
    [$api, $id] = prepApi($this, 'free');

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->create('song.mp3', 10, 'audio/mpeg')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'file_type_not_supported');
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->create('big.pdf', 21 * 1024, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'file_too_large');
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPdf(11)], ['Accept' => 'application/json'])
        ->assertStatus(403)->assertJsonPath('code', 'limit_reached')->assertJsonPath('limit', 'pages')->assertJsonPath('value', 10)->assertJsonPath('lowest_plan', 'pro');
});

it('counts files and voice notes per prep against the plan', function () {
    fakePrepAi();
    $voice = fakePrepVoice();
    [$api, $id] = prepApi($this, 'free');
    for ($i = 0; $i < 3; $i++) {
        $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'extra', 'file' => UploadedFile::fake()->createWithContent("n{$i}.txt", 'notes')], ['Accept' => 'application/json'])->assertCreated();
        $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent("v{$i}.m4a", 'audio')], ['Accept' => 'application/json'])->assertCreated();
    }

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'extra', 'file' => UploadedFile::fake()->createWithContent('n4.txt', 'notes')], ['Accept' => 'application/json'])
        ->assertStatus(403)->assertJsonPath('code', 'limit_reached')->assertJsonPath('limit', 'files');
    $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent('v4.m4a', 'audio')], ['Accept' => 'application/json'])
        ->assertStatus(403)->assertJsonPath('limit', 'voice_notes');
});

it('turns a voice note into its words, deletes the audio when the request ends, and counts its minutes', function () {
    $voice = fakePrepVoice();
    [$api, $id, $device] = prepApi($this);

    $item = $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent('note.m4a', 'audio bytes')], ['Accept' => 'application/json'])
        ->assertCreated()->json();

    expect($item)->toMatchArray(['kind' => 'voice', 'status' => 'ready', 'language' => 'roman_ur', 'duration_ms' => 60000]);
    expect(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($item['id'])->text)->toContain('Qureshi Textiles')
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($item['id'])->path)->toBeNull();
    expect($voice->paths)->toHaveCount(1)->and(file_exists($voice->paths[0]))->toBeFalse('the audio is gone');
    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'prep-voice/'.$item['id'])->sole();
    expect($row->use_case)->toBe('voice_note')->and($row->billed_ms)->toBe(42000)->and($row->user_id)->toBe($device->user_id);

    $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent('long.m4a', 'LONG audio')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'voice_too_long');
    expect(collect($voice->paths)->every(fn (string $p): bool => ! file_exists($p)))->toBeTrue();
});

it('keeps saved CVs in My documents, copies one into a prep, and limits them per plan', function () {
    fakePrepAi();
    [$api, $id] = prepApi($this, 'free');

    $cv = $api->post('/api/assist/library', ['file' => UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan. Sales, 2 years.')], ['Accept' => 'application/json'])
        ->assertCreated()->json();
    expect($cv)->toMatchArray(['kind' => 'cv', 'name' => 'cv.txt', 'status' => 'ready']);
    $api->post('/api/assist/library', ['file' => UploadedFile::fake()->createWithContent('cv2.txt', 'x')], ['Accept' => 'application/json'])
        ->assertStatus(403)->assertJsonPath('limit', 'saved_cvs')->assertJsonPath('value', 1);
    expect($api->getJson('/api/assist/library')->json('data'))->toHaveCount(1);

    $item = $api->postJson("/api/assist/preps/{$id}/items/saved", ['section' => 'cv', 'library_file_id' => $cv['id']])->assertCreated()->json();
    expect($item)->toMatchArray(['kind' => 'saved_cv', 'library_file_id' => $cv['id']]);
    // A copy: replacing the CV later leaves the prep as it was.
    $api->deleteJson("/api/assist/library/{$cv['id']}")->assertNoContent();
    expect(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($item['id'])->text)->toContain('Ayesha Khan');
});

it('keeps another person\'s prep, items and saved CVs unknown', function () {
    fakePrepAi();
    [$api, $id] = prepApi($this);
    $item = $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Mine'])->json('id');
    $cv = $api->post('/api/assist/library', ['file' => UploadedFile::fake()->createWithContent('cv.txt', 'Mine')], ['Accept' => 'application/json'])->json('id');
    $other = $this->api(Fx::token(assistPerson()));

    $other->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'x'])->assertNotFound();
    $other->patchJson("/api/assist/preps/{$id}/items/{$item}", ['text' => 'x'])->assertNotFound();
    $other->deleteJson("/api/assist/library/{$cv}")->assertNotFound();
    $mine = $other->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $other->postJson("/api/assist/preps/{$mine}/items/saved", ['section' => 'cv', 'library_file_id' => $cv])->assertNotFound();
    expect($other->getJson('/api/assist/library')->json('data'))->toBe([]);
});

it('deletes a prep\'s items and their encrypted files with it', function () {
    fakePrepAi();
    [$api, $id] = prepApi($this);
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Job'])->assertCreated();
    $pdf = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPdf()], ['Accept' => 'application/json'])->json('id');
    $path = (string) AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($pdf)->path;
    Storage::disk('recordings')->assertExists($path);

    $api->deleteJson("/api/assist/preps/{$id}")->assertNoContent();

    expect(AssistPrepItem::query()->withoutGlobalScopes()->count())->toBe(0);
    Storage::disk('recordings')->assertMissing($path);
    expect(AssistPrep::query()->withoutGlobalScopes()->withTrashed()->findOrFail($id)->prep_result)->toBeNull();
});

it('refuses a PDF whose pages can\'t be counted, and checks the real count and the budget before any model call', function () {
    $ai = fakePrepAi();
    [$api, $id, $device] = prepApi($this, 'free');

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent('odd.pdf', "%PDF-1.4\n<< /Type /Page >>\n%%EOF")], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'pdf_pages_unknown');
    // Free's 10 cents of prep budget are nearly used: reading 10 pages would cross them.
    AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'suggestion_id' => 'spent-1',
        'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'light', 'kind' => 'prep_read', 'cost_usd' => 0.0999, 'occurred_at' => now()]);
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPdf(10)], ['Accept' => 'application/json'])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
    expect(collect($ai->calls)->where('call', 'pdf'))->toHaveCount(0, 'no model was asked');
});

it('refuses a photo of too many pixels before it is decoded', function () {
    fakePrepAi();
    [$api, $id] = prepApi($this);
    $image = imagecreatetruecolor(10, 10);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    $huge = substr($bytes, 0, 16).pack('NN', 10000, 10000).substr($bytes, 24);

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent('huge.png', $huge)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'photo_too_large');
});

it('makes a digest only within the prep budget, from at most the input cap', function () {
    $ai = fakePrepAi();
    config(['assist_prep.digest_over_tokens' => 10, 'assist_prep.input_chars' => 500]);
    [$api, $id, $device] = prepApi($this, 'free');

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'job', 'file' => UploadedFile::fake()->createWithContent('long.txt', str_repeat('Field sales to shops. ', 200))], ['Accept' => 'application/json'])->assertCreated();
    expect(collect($ai->calls)->firstWhere('call', 'digest')['input'])->toBe(500, 'the text sent is capped');

    AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'suggestion_id' => 'spent-2',
        'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'light', 'kind' => 'prep_read', 'cost_usd' => 0.2, 'occurred_at' => now()]);
    $item = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'job', 'file' => UploadedFile::fake()->createWithContent('long2.txt', str_repeat('Monthly targets. ', 200))], ['Accept' => 'application/json'])
        ->assertCreated()->json();
    expect(collect($ai->calls)->where('call', 'digest'))->toHaveCount(1, 'past the budget: no digest')
        ->and($item['status'])->toBe('ready');
});

it('counts voice notes as they are added, so deleting one never gives another, per prep and per month', function () {
    $voice = fakePrepVoice();
    [$api, $id] = prepApi($this, 'free');
    $add = fn (string $prep) => $api->post("/api/assist/preps/{$prep}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent('v.m4a', 'audio')], ['Accept' => 'application/json']);
    for ($i = 0; $i < 3; $i++) {
        $item = $add($id)->assertCreated()->json('id');
        $api->deleteJson("/api/assist/preps/{$id}/items/{$item}")->assertNoContent();
    }

    $add($id)->assertStatus(403)->assertJsonPath('code', 'limit_reached')->assertJsonPath('limit', 'voice_notes');
    // Free's month: 10 voice notes in all preps.
    for ($p = 0; $p < 3; $p++) {
        $other = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
        for ($i = 0; $i < ($p < 2 ? 3 : 1); $i++) {
            $add($other)->assertCreated();
        }
    }
    $last = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $calls = count($voice->paths);
    $add($last)->assertStatus(403)->assertJsonPath('limit', 'voice_notes_month')->assertJsonPath('value', 10);
    expect($voice->paths)->toHaveCount($calls, 'refused before the engine was asked');
    expect($api->getJson("/api/assist/preps/{$last}")->json('limits.voice_notes_month'))->toBe(10);
});
