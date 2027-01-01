<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\SentItem;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sharing\Teammates;
use App\Services\Storage\StorageAccount;
use App\Services\Views\TranscriptViews;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Api\Support\MediaBytes as Media;

uses(InteractsWithDeviceApi::class);

/*
 * What somebody with an account gets of a recording that was sent to them (Teammates): its sound, as through a share link
 * (ShareSoundOnlyTest), and never the file of a film, which has its pictures, its place and its camera in it. Its
 * transcript is theirs to read as ever, also in a copy they save. Every test looks at a recording of each kind: the talk, an
 * M4A with a cover, and the film, an MP4 with pictures, both stored under the same type, as an import stores them.
 */

beforeEach(function () {
    $this->ana = User::factory()->create(['name' => 'Ana', 'email' => 'ana@example.com']);
    [$this->device, $this->token] = $this->enroll($this->ana);
    $this->omar = User::factory()->create(['name' => 'Omar', 'email' => 'omar@example.com']);
    [$this->omarDevice, $this->omarToken] = $this->enroll($this->omar, platform: 'windows');
    // An app from 2.2.0 hears storage_full.
    $this->omarDevice->forceFill(['app_version' => '2.2.0'])->save();
    $this->sound = Media::m4a();
    $this->video = Media::video();
    $this->talk = mateFile($this, 'Talk', $this->sound);
    $this->film = mateFile($this, 'Film', $this->video);
});

/** A finished recording of Ana's with this file; its transcript says "Words of" its title. */
function mateFile(object $test, string $title, string $bytes, ?Client $project = null, bool $transcribed = true, SessionStatus $status = SessionStatus::Completed): CaptureSession
{
    $session = $test->makeReadySession($test->device, $bytes, ['title' => $title, 'status' => $status, 'client_id' => $project?->id], ['mime' => 'audio/mp4']);
    if ($transcribed) {
        $segments = [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => "Words of {$title}"]];
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => "Words of {$title}",
            'segments' => $segments,
            'meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint(new Transcript(['segments' => $segments])), 'roman' => ["Roman {$title}"]]]]);
    }
    $session->markers()->create(['at_ms' => 500, 'tag' => 'Budget', 'source' => 'device']);

    return $session;
}

/** Ana sends it to Omar; his item of it. */
function mateSends(object $test, CaptureSession|Client $target): SentItem
{
    app(Teammates::class)->send($test->ana, $target, ['omar@example.com'], null);

    return SentItem::query()->where('to_user_id', $test->omar->id)->where($target instanceof Client ? 'client_id' : 'capture_session_id', $target->id)->sole();
}

/** What [$token]'s app is told of the recording. */
function mateDetail(object $test, string $token, string $session): array
{
    return $test->asToken($token)->getJson("/api/sessions/{$session}")->assertOk()->json();
}

/** The bytes behind an address, for whoever has it. */
function mateBytes(object $test, string $address): string
{
    app('auth')->forgetGuards();

    return $test->flushHeaders()->get($address)->assertOk()->streamedContent();
}

/** Omar saves the item from his app: his copy. */
function mateCopy(object $test, SentItem $item): CaptureSession
{
    $id = $test->asToken($test->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertCreated()->json('session_id');

    return unscoped(fn () => CaptureSession::query()->with(['recordings', 'transcripts', 'markers'])->findOrFail($id));
}

/** Omar's recordings. @return list<string> their titles */
function mateLibrary(object $test): array
{
    return unscoped(fn () => CaptureSession::query()->where('user_id', $test->omar->id)->orderBy('title')->pluck('title')->all());
}

/** The bytes Omar's plan has room for. */
function mateRoom(object $test, int $bytes): void
{
    $plan = Plan::query()->create(['key' => 'room-'.$bytes, 'name' => 'Room', 'storage_bytes' => $bytes]);
    Workspace::query()->whereKey($test->omar->current_workspace_id)->update(['plan_id' => $plan->id]);
}

describe('a recording that was sent', function () {
    it('plays on a phone or computer when it is sound, and is read without a player when it is a film', function (bool $inProject) {
        $project = $inProject ? Client::factory()->create(['user_id' => $this->ana->id, 'name' => 'Acme']) : null;
        $talk = $inProject ? mateFile($this, 'Talk', $this->sound, $project) : $this->talk;
        $film = $inProject ? mateFile($this, 'Film', $this->video, $project) : $this->film;
        foreach ($inProject ? [$project] : [$talk, $film] as $target) {
            mateSends($this, $target);
        }

        expect(mateBytes($this, mateDetail($this, $this->omarToken, $talk->id)['playback_url']))->toBe($this->sound);
        $detail = mateDetail($this, $this->omarToken, $film->id);
        expect($detail['playback_url'])->toBeNull()->and((string) json_encode($detail))->not->toContain('/audio?')
            ->and($detail['markers'])->toHaveCount(1);
        $this->getJson('/api/transcripts/'.$detail['transcript']['final_transcript_id'])->assertOk()->assertJsonPath('text', 'Words of Film');

        // Their owner has both as they are.
        expect(mateBytes($this, mateDetail($this, $this->token, $talk->id)['playback_url']))->toBe($this->sound)
            ->and(mateBytes($this, mateDetail($this, $this->token, $film->id)['playback_url']))->toBe($this->video)
            ->and($this->workFiles())->toBe([]);
    })->with(['on its own' => false, 'in a project' => true]);

    it('has a player on Shared with me when it is sound, and the transcript alone when it is a film', function () {
        [$talk, $film] = [mateSends($this, $this->talk), mateSends($this, $this->film)];
        Filament::setCurrentPanel('app');
        $this->flushHeaders()->actingAs($this->omar->fresh(), 'web');

        $page = Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('open')->table($talk))
            ->assertMountedActionModalSee('Words of Talk')->assertMountedActionModalSeeHtml('<audio');
        expect(preg_match('~<audio[^>]* src="([^"]+)"~', $page->getMountedActionModalHtml(), $m))->toBe(1)
            ->and(mateBytes($this, html_entity_decode($m[1])))->toBe($this->sound);

        $this->actingAs($this->omar->fresh(), 'web');
        Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('open')->table($film))
            ->assertMountedActionModalSee('Words of Film')->assertMountedActionModalDontSeeHtml('<audio')->assertMountedActionModalDontSeeHtml('/audio?');
        expect($this->workFiles())->toBe([]);
    });

    it('is a person\'s own film to them, also when they sent it to themselves', function () {
        app(Teammates::class)->send($this->ana, $this->film, ['ana@example.com'], null);
        $item = SentItem::query()->where('to_user_id', $this->ana->id)->sole();
        Filament::setCurrentPanel('app');
        $this->actingAs($this->ana->fresh(), 'web');

        Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('open')->table($item))->assertMountedActionModalSeeHtml('<audio');
    });

    it('is looked into once, and not by the lists', function () {
        Exceptions::fake();
        mateDetail($this, $this->omarToken, mateSends($this, $this->talk)->capture_session_id);
        mateDetail($this, $this->omarToken, mateSends($this, $this->film)->capture_session_id);
        mateSends($this, $unseen = mateFile($this, 'Not opened yet', $this->sound));

        // From here on a look would find no file, and say so.
        foreach ([$this->talk, $this->film, $unseen] as $session) {
            Storage::disk('recordings')->delete((string) $session->recordings()->sole()->stored_path);
        }
        expect(mateDetail($this, $this->omarToken, $this->talk->id)['playback_url'])->toBeString()
            ->and(mateDetail($this, $this->omarToken, $this->film->id)['playback_url'])->toBeNull();
        $this->asToken($this->omarToken)->getJson('/api/shared-with-me')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/library?folder=shared')->assertOk()->assertJsonCount(3, 'data');
        Filament::setCurrentPanel('app');
        $this->flushHeaders()->actingAs($this->omar->fresh(), 'web');
        Livewire::test(SharedWithMe::class)->assertSee('Not opened yet');
        Exceptions::assertNothingReported();
    });
});

describe('a copy', function () {
    it('has the sound of every kind the apps make, byte for byte', function (Closure $make) {
        $bytes = $make();
        $copy = mateCopy($this, mateSends($this, mateFile($this, 'Any sound', $bytes)));

        expect($copy->recordings)->toHaveCount(1)->and(mateBytes($this, mateDetail($this, $this->omarToken, $copy->id)['playback_url']))->toBe($bytes)
            ->and($copy->recordings[0]->stored_size_bytes)->toBeGreaterThan(0)->and($copy->transcripts->sole()->text)->toBe('Words of Any sound')
            ->and($this->workFiles())->toBe([]);
    })->with([
        'Ogg Opus, a recording of the phone or the computer' => fn () => Media::opus(),
        'FLAC, the computer without Opus' => fn () => Media::flac(),
        'WAV' => fn () => Media::wav(),
        'M4A with a cover, a voice note or an import' => fn () => Media::m4a(),
        'MP4 in pieces, a browser' => fn () => Media::fragmented(['soun']),
        'WebM, a browser' => fn () => Media::webm(Media::track(2)),
        'MP3' => fn () => Media::mp3(),
        'AAC' => fn () => Media::aac(),
    ]);

    it('has the words of a film and nothing of its file, and takes no room for it', function () {
        $item = mateSends($this, $this->film);
        $before = Storage::disk('recordings')->allFiles();
        // Not enough for the film.
        mateRoom($this, 200);
        $copy = mateCopy($this, $item);

        expect($copy->recordings)->toHaveCount(0)->and($copy->origin)->toBe(CaptureSession::ORIGIN_SAVED)->and($copy->status)->toBe(SessionStatus::Completed)
            ->and($copy->transcripts->sole()->text)->toBe('Words of Film')->and($copy->markers->sole()->tag)->toBe('Budget')
            ->and(Storage::disk('recordings')->allFiles())->toBe($before)->and($this->workFiles())->toBe([])
            ->and(app(StorageAccount::class)->usedBytes($this->omar->id))->toBe(0);
        $detail = mateDetail($this, $this->omarToken, $copy->id);
        expect($detail['playback_url'])->toBeNull()->and($detail['recordings'])->toBe([])->and($detail['facets']['state'])->toBe('transcribed');
        $this->getJson('/api/transcripts/'.$copy->transcripts->sole()->id.'/views')->assertOk()->assertJsonPath('roman', ['Roman Film']);

        // Ana's own is whole, and stays when the copy goes.
        $copy->delete();
        expect(mateBytes($this, mateDetail($this, $this->token, $this->film->id)['playback_url']))->toBe($this->video);
    });

    it('of a project has the sound of its talks and the words of its films, and counts what it has', function () {
        $project = Client::factory()->create(['user_id' => $this->ana->id, 'name' => 'Acme']);
        mateFile($this, 'Talk', $this->sound, $project);
        mateFile($this, 'Film', $this->video, $project);
        $item = mateSends($this, $project);
        $one = (int) Recording::query()->whereIn('capture_session_id', $project->captureSessions()->where('title', 'Talk')->select('id'))->sum('stored_size_bytes');

        mateRoom($this, $one - 1);
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertStatus(507)->assertJsonPath('code', 'storage_full');
        expect(mateLibrary($this))->toBe([]);
        mateRoom($this, $one);
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertCreated();

        $copies = unscoped(fn () => CaptureSession::query()->where('user_id', $this->omar->id)->with(['recordings', 'transcripts'])->get()->keyBy('title'));
        expect($copies->keys()->sort()->values()->all())->toBe(['Film', 'Talk'])
            ->and($copies['Talk']->recordings)->toHaveCount(1)->and($copies['Film']->recordings)->toHaveCount(0)
            ->and($copies['Film']->transcripts->sole()->text)->toBe('Words of Film')
            ->and(app(StorageAccount::class)->usedBytes($this->omar->id))->toBe($one);
    });

    it('is not made of a film before its transcript is there, and says why', function (SessionStatus $status) {
        $item = mateSends($this, $film = mateFile($this, 'Film, no words yet', $this->video, transcribed: false, status: $status));
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertStatus(409)
            // The computer app says "None of these recordings has a finished transcript." for this code.
            ->assertJsonPath('code', 'nothing_to_export')->assertJsonPath('message', 'The transcript is not ready yet.');
        expect(mateLibrary($this))->toBe([])->and($item->fresh()->saved_at)->toBeNull();

        // Sound without a transcript is copied as ever, to be heard.
        $copy = mateCopy($this, mateSends($this, mateFile($this, 'Talk, no words yet', $this->sound, transcribed: false, status: $status)));
        expect($copy->recordings)->toHaveCount(1)->and($copy->status)->toBe($status === SessionStatus::AudioOnly ? SessionStatus::AudioOnly : SessionStatus::Completed);

        // And the film once its words are there.
        $film->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'Words of it',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Words of it']]]);
        expect(mateCopy($this, $item)->transcripts->sole()->text)->toBe('Words of it');
    })->with(['being transcribed' => SessionStatus::Processing, 'kept as audio only' => SessionStatus::AudioOnly]);

    it('of a project leaves out a film that has no words yet, and has everything else', function () {
        $project = Client::factory()->create(['user_id' => $this->ana->id, 'name' => 'Acme']);
        mateFile($this, 'Talk', $this->sound, $project, transcribed: false);
        mateFile($this, 'Film', $this->video, $project);
        mateFile($this, 'Film, no words yet', $this->video, $project, transcribed: false);
        // Not on the server yet: a row without a file, as before.
        CaptureSession::factory()->create(['user_id' => $this->ana->id, 'device_id' => $this->device->id, 'client_id' => $project->id, 'title' => 'On its way', 'status' => SessionStatus::Uploading]);
        $item = mateSends($this, $project);
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertCreated();

        expect(mateLibrary($this))->toBe(['Film', 'On its way', 'Talk']);
    });

    it('looks into the files before it locks anything', function () {
        $project = Client::factory()->create(['user_id' => $this->ana->id, 'name' => 'Acme']);
        mateFile($this, 'Talk', $this->sound, $project);
        $film = mateFile($this, 'Film', $this->video, $project);
        // The second file of a recording is looked at as well, whatever the first one is.
        $this->makeReadyRecording($film, Media::video(), ['role' => 'channel_1']);
        $item = mateSends($this, $project);
        $around = DB::transactionLevel();
        $looked = [];
        Event::listen(KeyWritten::class, function (KeyWritten $kept) use (&$looked): void {
            if (str_starts_with($kept->key, 'share-sound:')) {
                $looked[] = DB::transactionLevel();
            }
        });
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertCreated();

        expect($looked)->toBe([$around, $around, $around]);
    });

    it('is never made without its sound because the file could not be read just now', function () {
        Exceptions::fake();
        $item = mateSends($this, $this->talk);
        $disk = Storage::disk('recordings');
        $stored = (string) $this->talk->recordings()->sole()->stored_path;
        $whole = (string) $disk->get($stored);
        $disk->put($stored, substr($whole, 0, -40));
        // Looked at while it cannot be read: no player for now.
        expect(mateDetail($this, $this->omarToken, $this->talk->id)['playback_url'])->toBeNull();
        $this->asToken($this->omarToken)->postJson("/api/shared-with-me/{$item->id}/save")->assertStatus(500);
        expect(mateLibrary($this))->toBe([])->and($item->fresh()->saved_at)->toBeNull();

        // It can be read again, within the minutes in which nobody looks.
        $disk->put($stored, $whole);
        $copy = mateCopy($this, $item);
        expect(mateBytes($this, mateDetail($this, $this->omarToken, $copy->id)['playback_url']))->toBe($this->sound)->and($this->workFiles())->toBe([]);
    });

    it('that was made before keeps its film for its person, and nobody gets the film from it', function () {
        // As a save made it until now.
        $old = $this->makeReadySession($this->omarDevice, $this->video, ['title' => 'Old copy', 'status' => SessionStatus::Completed, 'origin' => CaptureSession::ORIGIN_SAVED], ['mime' => 'audio/mp4']);
        $old->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'Old words',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Old words']]]);
        expect(mateBytes($this, mateDetail($this, $this->omarToken, $old->id)['playback_url']))->toBe($this->video);

        app(Teammates::class)->send($this->omar, $old, ['ana@example.com'], null);
        $item = SentItem::query()->where('to_user_id', $this->ana->id)->sole();
        expect(mateDetail($this, $this->token, $old->id)['playback_url'])->toBeNull();
        $copy = $this->asToken($this->token)->postJson("/api/shared-with-me/{$item->id}/save")->assertCreated()->json('session_id');
        expect(Recording::query()->where('capture_session_id', $copy)->count())->toBe(0);
    });
});

describe('a copy without its sound', function () {
    it('says so before it is made and on its page, with nothing on it that needs the sound', function (string $language) {
        [$talk, $film] = [mateSends($this, $this->talk), mateSends($this, $this->film)];
        Filament::setCurrentPanel('app');
        $this->omar->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        $this->flushHeaders()->actingAs($this->omar->fresh(), 'web');
        app()->setLocale($language);

        Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('save')->table($talk))
            ->assertMountedActionModalSee(__('The recording, its audio and transcript are copied into this workspace\'s Inbox. Your copy stays when the sender deletes theirs.'));
        Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('save')->table($film))
            ->assertMountedActionModalSee(__('The recording is copied with its transcript, without its audio. Your copy stays when the sender deletes theirs.'))
            ->callMountedAction()->assertNotified(__('Saved to your library'));

        $copy = unscoped(fn () => CaptureSession::query()->where('user_id', $this->omar->id)->sole());
        Livewire::test(ViewCaptureSession::class, ['record' => $copy->id])->assertOk()
            ->assertSee(__('No audio in this recording'))->assertDontSee(__('Audio is not available (still uploading, deleted, or retention expired).'))->assertSeeHtml('Words of Film')
            ->assertDontSeeHtml('<audio')
            ->assertActionHidden('retry')->assertActionHidden('retranscribe_as')->assertActionHidden('improve');
        if ($language === 'ur') {
            expect(__('The recording is copied with its transcript, without its audio. Your copy stays when the sender deletes theirs.'))->toMatch('/\p{Arabic}/u');
        }
    })->with(['en', 'ur']);

    it('is refused with a reason when an app asks for its transcript again', function () {
        $copy = mateCopy($this, mateSends($this, $this->film));
        foreach (['retranscribe' => ['language' => 'ur'], 'improve' => []] as $what => $body) {
            $this->asToken($this->omarToken)->postJson("/api/sessions/{$copy->id}/{$what}", $body)->assertStatus(409)
                ->assertJsonPath('code', 'cannot_retranscribe')->assertJsonPath('message', 'The recording is not on the server any more, so it cannot be transcribed again.');
        }
        $this->asToken($this->omarToken)->postJson("/api/sessions/{$copy->id}/transcribe")->assertStatus(409);
        expect($copy->fresh()->status)->toBe(SessionStatus::Completed)->and($copy->transcripts()->sole()->text)->toBe('Words of Film');
    });
});
