<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ShareLinkView;
use App\Models\User;
use App\Services\ChunkedUploadService;
use App\Services\RecordingIngestor;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Api\Support\MediaBytes as Media;

uses(InteractsWithDeviceApi::class);

/*
 * What a share link gives out of a recording's file. Sound has its player, its address and its place in the ZIP; a file
 * that is not sound only (SoundOnly) has none of them, and its transcript is shared as ever. Every test looks at a
 * recording of each kind: the talk, an M4A with a cover, and the film, an MP4 with pictures. Both are stored under the
 * same type, as an import stores them.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll();
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->sound = Media::m4a();
    $this->video = Media::video();
    $this->talk = sharedFile($this, 'Talk', $this->sound);
    $this->film = sharedFile($this, 'Film', $this->video);
});

/** A finished recording of the client with this file; its transcript says "Words of" its title. */
function sharedFile(object $test, string $title, string $bytes, string $mime = 'audio/mp4', bool $transcribed = true): CaptureSession
{
    $session = $test->makeReadySession($test->device, $bytes, ['title' => $title, 'status' => SessionStatus::Completed, 'client_id' => $test->client->id], ['mime' => $mime]);
    if ($transcribed) {
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => "Words of {$title}"]]]);
    }

    return $session;
}

/** Where a new link opens this recording: a link of its own, or one to its client. */
function outsidePath(object $test, CaptureSession $session, array $body, bool $ofClient = false): string
{
    $link = $test->asToken($test->token)->postJson($ofClient ? "/api/clients/{$session->client_id}/shares" : "/api/sessions/{$session->id}/shares", $body);

    return parse_url((string) $link->assertCreated()->json('url'), PHP_URL_PATH).($ofClient ? '/'.$session->id : '');
}

/** What somebody without an account gets there. */
function fromOutside(object $test, string $path, array $headers = [], string $method = 'get'): TestResponse
{
    app('auth')->forgetGuards();

    return $test->flushHeaders()->{$method}($path, $headers);
}

/** @return array<string, string> the files in a downloaded ZIP, by the ending of their names */
function zipByEnding(TestResponse $response): array
{
    $path = $response->assertOk()->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[pathinfo((string) $zip->getNameIndex($i), PATHINFO_EXTENSION)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    @unlink($path);

    return $files;
}

describe('a link to a recording, or to its client,', function () {
    it('shows a player for sound, and the transcript alone for a video', function (bool $ofClient) {
        $talk = fromOutside($this, outsidePath($this, $this->talk, ['audience' => 'public'], $ofClient))->assertOk()->assertSee('Words of Talk');
        $film = fromOutside($this, outsidePath($this, $this->film, ['audience' => 'public'], $ofClient))->assertOk()->assertSee('Words of Film');

        expect($talk->getContent())->toContain('<audio')
            ->and($film->getContent())->not->toContain('<audio')->not->toContain('<video')->not->toContain('/audio')
            ->and($this->workFiles())->toBe([]);
    })->with(['its own' => false, 'of its client' => true]);

    it('gives out sound, whole and in parts, and not a byte of a video', function (bool $ofClient) {
        $talk = outsidePath($this, $this->talk, ['audience' => 'public'], $ofClient).'/audio';
        $film = outsidePath($this, $this->film, ['audience' => 'public'], $ofClient).'/audio';

        foreach (['bytes=100-199' => substr($this->sound, 100, 100), 'bytes=-50' => substr($this->sound, -50), 'bytes=0-' => $this->sound, '' => $this->sound] as $range => $part) {
            $headers = $range === '' ? [] : ['Range' => $range];
            expect(fromOutside($this, $talk, $headers)->assertSuccessful()->streamedContent())->toBe($part);
            fromOutside($this, $film, $headers)->assertNotFound();
        }
        expect(fromOutside($this, $talk, method: 'head')->assertOk()->streamedContent())->toBe('');
        fromOutside($this, $film, method: 'head')->assertNotFound();

        // The log has a line for each time the talk was played from its start, and none for the film.
        $played = ShareLinkView::query()->where('outcome', 'audio')->with('shareLink')->get();
        expect($played)->toHaveCount(3)->and($played->pluck('share_link_id')->unique())->toHaveCount(1)
            ->and($this->workFiles())->toBe([]);
    })->with(['its own' => false, 'of its client' => true]);

    it('packs sound with its transcript, and the transcript alone of a video', function (bool $ofClient) {
        $body = ['audience' => 'public', 'allow_download' => true];
        $film = outsidePath($this, $this->film, $body, $ofClient);
        $ofTalk = zipByEnding(fromOutside($this, outsidePath($this, $this->talk, $body, $ofClient).'/download'));
        $ofFilm = zipByEnding(fromOutside($this, $film.'/download'));

        expect(array_keys($ofTalk))->toBe(['m4a', 'txt'])->and($ofTalk['m4a'])->toBe($this->sound)->and($ofTalk['txt'])->toContain('Words of Talk')
            ->and(array_keys($ofFilm))->toBe(['txt'])->and($ofFilm['txt'])->toContain('Words of Film')
            ->and(fromOutside($this, $film)->getContent())->toContain('/download')->not->toContain('<audio')
            ->and($this->workFiles())->toBe([]);
    })->with(['its own' => false, 'of its client' => true]);

    it('offers no download of a video before its transcript is there', function (bool $ofClient) {
        $body = ['audience' => 'public', 'allow_download' => true];
        $talk = outsidePath($this, sharedFile($this, 'Talk, no words yet', $this->sound, transcribed: false), $body, $ofClient);
        $film = outsidePath($this, sharedFile($this, 'Film, no words yet', $this->video, transcribed: false), $body, $ofClient);

        expect(fromOutside($this, $talk)->getContent())->toContain('/download')
            ->and(fromOutside($this, $film)->assertOk()->getContent())->not->toContain('/download')->not->toContain('<audio')
            ->and(zipByEnding(fromOutside($this, $talk.'/download')))->toBe(['m4a' => $this->sound]);
        fromOutside($this, $film.'/download')->assertNotFound();
        expect(ShareLinkView::query()->where('outcome', 'download')->count())->toBe(1)
            ->and($this->workFiles())->toBe([]);
    })->with(['its own' => false, 'of its client' => true]);
});

describe('every link', function () {
    it('goes by what is in the file, whatever type it is stored under', function (string $mime) {
        $talk = outsidePath($this, sharedFile($this, 'Talk', $this->sound, $mime), ['audience' => 'public']);
        $film = outsidePath($this, sharedFile($this, 'Film', $this->video, $mime), ['audience' => 'public']);

        expect(fromOutside($this, $talk.'/audio')->assertOk()->streamedContent())->toBe($this->sound)
            ->and(fromOutside($this, $film)->assertOk()->getContent())->not->toContain('<audio');
        fromOutside($this, $film.'/audio')->assertNotFound();
    })->with(['audio/ogg', 'audio/mpeg', 'audio/flac', 'audio/wav', 'audio/webm', 'video/mp4']);

    it('gives the same behind a password, to named people, and when it was made with include_audio', function () {
        $ana = User::factory()->create(['email' => 'ana@example.com']);
        foreach ([
            ['audience' => 'password', 'password' => 'secret12'],
            ['audience' => 'people', 'people' => ['ana@example.com']],
            ['expires_in' => 3600, 'include_audio' => true],
        ] as $body) {
            [$talk, $film] = [outsidePath($this, $this->talk, $body), outsidePath($this, $this->film, $body)];
            $this->flushHeaders()->actingAs($ana, 'web');
            foreach (isset($body['password']) ? [$talk, $film] : [] as $locked) {
                $this->post($locked, ['password' => 'secret12'])->assertRedirect($locked);
            }

            expect($this->get($talk)->assertOk()->assertSee('Words of Talk')->getContent())->toContain('<audio')
                ->and($this->get($talk.'/audio')->assertOk()->streamedContent())->toBe($this->sound)
                ->and($this->get($film)->assertOk()->assertSee('Words of Film')->getContent())->not->toContain('<audio');
            $this->get($film.'/audio')->assertNotFound();
        }
    });

    it('knows an imported video by its file, also where two recordings read one stored file', function () {
        foreach ([[$this->talk, $this->sound], [$this->film, $this->video]] as [$first, $bytes]) {
            $file = app(ChunkedUploadService::class)->tempPath('import');
            file_put_contents($file, $bytes);
            $session = CaptureSession::factory()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'status' => SessionStatus::Completed]);
            $import = app(RecordingIngestor::class)->ingestLocalFile($session, $file, RecordingRole::Primary, 'video/mp4');
            unlink($file);
            expect($import->mime)->toBe('audio/mp4')->and($import->shared_file_of)->toBe($first->recordings()->sole()->id);

            $path = outsidePath($this, $session, ['audience' => 'public']);
            expect(str_contains((string) fromOutside($this, $path)->assertOk()->getContent(), '<audio'))->toBe($bytes === $this->sound);
            fromOutside($this, $path.'/audio')->assertStatus($bytes === $this->sound ? 200 : 404);
        }
    });

    it('leaves the owner the whole file of either, in the console and the apps', function () {
        foreach ([[$this->talk, $this->sound, 200], [$this->film, $this->video, 404]] as [$session, $bytes, $outside]) {
            $address = $this->asToken($this->token)->getJson("/api/sessions/{$session->id}")->assertOk()->json('playback_url');

            expect(fromOutside($this, $address)->assertOk()->streamedContent())->toBe($bytes);
            fromOutside($this, outsidePath($this, $session, ['audience' => 'public']).'/audio')->assertStatus($outside);
        }
    });
});

describe('the look into the file', function () {
    it('is taken once, at the first visit, and only for a page with a player or a download', function () {
        Exceptions::fake();
        $talk = outsidePath($this, $this->talk, ['audience' => 'public']);
        $film = outsidePath($this, $this->film, ['audience' => 'public']);
        fromOutside($this, $talk)->assertOk();
        fromOutside($this, $film.'/audio')->assertNotFound();
        $unseen = sharedFile($this, 'Not opened yet', $this->sound);

        // From here on a look would find no file, and say so.
        foreach ([$this->talk, $this->film, $unseen] as $session) {
            Storage::disk('recordings')->delete((string) $session->recordings()->sole()->stored_path);
        }
        $this->travel(29)->days();

        expect(fromOutside($this, $talk)->assertOk()->getContent())->toContain('<audio')
            ->and(fromOutside($this, $film)->assertOk()->getContent())->not->toContain('<audio');
        fromOutside($this, $film.'/audio')->assertNotFound();
        fromOutside($this, dirname(outsidePath($this, $unseen, ['audience' => 'public'], ofClient: true)))->assertOk()->assertSee('Not opened yet');
        fromOutside($this, outsidePath($this, $unseen, ['expires_in' => 3600]))->assertOk()->assertSee('Words of Not opened yet');
        Exceptions::assertNothingReported();
    });

    it('is taken anew when the file of a recording is another one', function () {
        $talk = outsidePath($this, $this->talk, ['audience' => 'public']);
        expect(fromOutside($this, $talk)->getContent())->toContain('<audio');

        $recording = $this->talk->recordings()->sole();
        $recording->update(['sha256' => hash('sha256', $this->video), 'declared_size_bytes' => strlen($this->video)]);
        $file = app(ChunkedUploadService::class)->tempPath('another');
        file_put_contents($file, $this->video);
        app(ChunkedUploadService::class)->storeEncrypted($recording, $file);
        unlink($file);

        expect(fromOutside($this, $talk)->assertOk()->assertSee('Words of Talk')->getContent())->not->toContain('<audio');
        fromOutside($this, $talk.'/audio')->assertNotFound();
    });

    it('gives nothing out when it fails, says so once, and is taken again after five minutes', function () {
        Exceptions::fake();
        $disk = Storage::disk('recordings');
        $stored = (string) $this->talk->recordings()->sole()->stored_path;
        $kept = (string) $disk->get($stored);
        $disk->put($stored, substr($kept, 0, -40));
        $talk = outsidePath($this, $this->talk, ['audience' => 'public', 'allow_download' => true]);

        expect(fromOutside($this, $talk)->assertOk()->assertSee('Words of Talk')->getContent())->not->toContain('<audio')
            ->and(array_keys(zipByEnding(fromOutside($this, $talk.'/download'))))->toBe(['txt']);
        fromOutside($this, $talk.'/audio')->assertNotFound();
        Exceptions::assertReportedCount(1);

        $disk->put($stored, $kept);
        $this->travel(6)->minutes();
        expect(fromOutside($this, $talk)->assertOk()->getContent())->toContain('<audio')
            ->and(fromOutside($this, $talk.'/audio')->assertOk()->streamedContent())->toBe($this->sound)
            ->and($this->workFiles())->toBe([]);
        Exceptions::assertReportedCount(1);
    });
});
