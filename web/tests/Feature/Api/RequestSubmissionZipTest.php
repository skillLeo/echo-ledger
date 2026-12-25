<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionZip;
use App\Services\Storage\RecordingFiles;
use App\Stt\Audio\AudioPrep;
use App\Support\ZipWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/request_submission_helpers.php';

/*
 * docs/API.md "Request messages" (since 2.0.0-cc): GET /api/request-submissions/{id}/zip sends the message (message.html,
 * message.txt) and the originals by folder in one ZIP, as it is made; parts taken out and audio in Trash are left out,
 * names are safe, and more than 2 GB is 413 too_large.
 */

beforeEach(function () {
    Queue::fake();
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Acme']);
});

afterEach(function () {
    // A download sets its own time limit; the tests after it in this process run without one again, as the CLI does.
    set_time_limit(0);
});

/**
 * The submission's ZIP, read back: each entry's words by name, in the order written, each checked against its sum.
 *
 * @return array<string, string>
 */
function submissionZipEntries(object $test, RequestSubmission $submission, ?string &$name = null): array
{
    $response = ownerApi($test)->get("/api/request-submissions/{$submission->id}/zip")->assertOk()->assertHeader('Content-Type', 'application/zip');
    $name = $response->headers->get('Content-Disposition');
    $path = RecordingFiles::tempPath('test-zip');
    file_put_contents($path, $response->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $bytes = (string) $zip->getFromIndex($i);
        expect($stat['crc'])->toBe(crc32($bytes))->and($stat['size'])->toBe(strlen($bytes));
        $entries[$stat['name']] = $bytes;
    }
    $zip->close();
    @unlink($path);

    return $entries;
}

it('sends the message and the originals in one ZIP named from the sender and the day', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $voice = RequestUpload::query()->where('request_submission_id', $submission->id)->where('part', 'voice_note')->sole();

    $entries = submissionZipEntries($this, $submission, $name);

    expect(array_keys($entries))->toBe(['message.html', 'message.txt', 'voice-notes/Voice note 1.wav', 'files/scope.txt', 'screenshots/shot.png'])
        ->and($name)->toContain('Ahmed '.$submission->created_at->format('Y-m-d').'.zip')
        ->and($entries['message.html'])->toContain('<p>Here are the <strong>files</strong>.</p>')->toStartWith('<!DOCTYPE html>')
        ->and($entries['message.txt'])->toBe((string) $submission->message_text)
        ->and(strlen($entries['voice-notes/Voice note 1.wav']))->toBe($voice->size_bytes)
        ->and($entries['files/scope.txt'])->toBe('Scope of work')
        ->and($entries['screenshots/shot.png'])->toStartWith("\x89PNG");
});

it('leaves out parts taken out and audio in Trash', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    foreach (RequestUpload::query()->where('request_submission_id', $submission->id)->whereIn('name', ['note.wav', 'scope.txt'])->pluck('id') as $part) {
        ownerApi($this)->deleteJson("/api/request-submissions/{$submission->id}/parts/{$part}")->assertOk();
    }
    ownerApi($this)->deleteJson("/api/request-submissions/{$submission->id}/parts/message")->assertOk();

    expect(array_keys(submissionZipEntries($this, $submission)))->toBe(['screenshots/shot.png']);
});

it('reads what the submission keeps itself, with safe names kept apart', function () {
    ownerLink($this, withProject: false);
    app('auth')->forgetGuards();
    $send = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    $ids = [ownerUpload($this, $send, 'First', 'notes.txt'), ownerUpload($this, $send, 'Second', 'notes.txt'), ownerUpload($this, $send, 'Third', 'NOTES.txt')];
    app('auth')->forgetGuards();
    $id = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $send])->postJson($this->path.'/submissions', [
        'sender_name' => "../Ali\u{202E} / Khan", 'upload_ids' => $ids,
    ])->assertCreated()->json('data.id');
    $submission = RequestSubmission::acrossPeople()->findOrFail($id);

    $entries = submissionZipEntries($this, $submission, $name);

    expect($entries)->toBe(['files/notes.txt' => 'First', 'files/notes (2).txt' => 'Second', 'files/NOTES (3).txt' => 'Third'])
        ->and($name)->toContain('Ali Khan '.$submission->created_at->format('Y-m-d').'.zip');
});

it('makes a name of dots and spaces alone "file", and keeps every name one Windows can unpack', function () {
    ownerLink($this, withProject: false);
    app('auth')->forgetGuards();
    $send = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($this->path.'/sends')->assertCreated()->json('data.send_token');
    $ids = [];
    foreach (['First', 'Second', 'Third', 'Fourth', 'Fifth'] as $n => $words) {
        $ids[] = ownerUpload($this, $send, $words, "part{$n}.txt");
    }
    app('auth')->forgetGuards();
    $id = $this->withHeaders(['Authorization' => '', RequestSends::HEADER => $send])->postJson($this->path.'/submissions', ['upload_ids' => $ids])
        ->assertCreated()->json('data.id');
    // Names a stranger's own page could send: no folder, no hidden file, nothing Windows refuses to write.
    foreach (['. ..', '. .', 'Invoice: "March" <final>|v2?*.txt. . ', 'con.txt', " ..\u{00A0}notes.txt"] as $n => $name) {
        RequestUpload::query()->whereKey($ids[$n])->update(['name' => $name]);
    }

    expect(submissionZipEntries($this, RequestSubmission::acrossPeople()->findOrFail($id)))->toBe([
        'files/file' => 'First', 'files/file (2)' => 'Second', 'files/Invoice March finalv2.txt' => 'Third', 'files/_con.txt' => 'Fourth', 'files/notes.txt' => 'Fifth',
    ]);
});

it('reads a name in its plain letters first: a full-width slash is one, a device name is kept from, and two forms of a letter are one name', function () {
    ownerLink($this, withProject: false);
    $link = RequestLink::acrossPeople()->sole();
    $submission = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $link->user_id,
        'sender_name' => "\u{FF0E}\u{FF0E}\u{FF3C}Ali", 'files' => 7]);
    foreach (["\u{FF0E}\u{FF0E}\u{FF3C}run.txt", 'con .txt', 'CONIN$', 'conout$.log', "COM\u{00B9}.txt", "caf\u{00E9}.txt", "cafe\u{0301}.txt"] as $n => $name) {
        $path = 'request-held/'.$link->id.'/'.$n;
        $upload = RequestUpload::query()->create(['request_link_id' => $link->id, 'request_submission_id' => $submission->id, 'kind' => 'file', 'name' => $name,
            'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'ready', 'mime' => 'text/plain', 'path' => $path]);
        $plain = RecordingFiles::tempPath('test-plain');
        file_put_contents($plain, (string) $n);
        app(RecordingFiles::class)->encryptInto($plain, $path, $upload->id);
    }

    $entries = submissionZipEntries($this, $submission, $download);
    expect(array_keys($entries))->toBe(['files/run.txt', 'files/_con .txt', 'files/_CONIN$', 'files/_conout$.log', 'files/_COM1.txt', "files/caf\u{00E9}.txt", "files/caf\u{00E9} (2).txt"])
        ->and($download)->toContain('Ali '.$submission->created_at->format('Y-m-d').'.zip');
});

it('puts the message in message.html only as the allow-list keeps it, as the console shows it', function () {
    ownerLink($this, withProject: false);
    $submission = ownerSend($this, file: false);
    $submission->forceFill(['message_html' => '<p>Hi <span data-color="red">there</span></p><img src="x" onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)">go</a>'])->save();

    $page = submissionZipEntries($this, $submission)['message.html'];
    expect($page)->toContain('<p>Hi <span data-color="red">there</span></p>')->toContain('go')
        ->not->toContain('<script')->not->toContain('<img')->not->toContain('onerror')->not->toContain('javascript:');

    // A stored message larger than a page may send (cleaning can make it so) is still shown, cleaned as any.
    $paragraphs = intdiv(RequestMessage::MAX_STORED_ELEMENTS, 2) - 1;
    $submission->forceFill(['message_html' => str_repeat('<p>a</p>', $paragraphs).'<script>alert(4)</script>'])->save();
    $entries = submissionZipEntries($this, $submission);
    expect(substr_count($entries['message.html'], '<p>a</p>'))->toBe($paragraphs)
        ->and($entries['message.html'])->not->toContain('<script')
        ->and($entries['message.txt'])->toBe('Here are the files.');
});

it('puts the plain-text copy, escaped, in message.html when the stored message is too large to clean again', function () {
    ownerLink($this, withProject: false);
    $submission = ownerSend($this, file: false);
    $text = "Many <b>a</b>\nlines & more";
    foreach ([str_repeat('<p>a</p>', intdiv(RequestMessage::MAX_STORED_ELEMENTS, 2) + 1), '<p>'.str_repeat('b', RequestMessage::MAX_HTML_BYTES).'</p>'] as $stored) {
        $submission->forceFill(['message_html' => $stored, 'message_text' => $text])->save();

        $entries = submissionZipEntries($this, $submission);
        expect($entries['message.html'])->toContain('<meta http-equiv="Content-Security-Policy" content="default-src \'none\'">')
            ->toContain("<body>Many &lt;b&gt;a&lt;/b&gt;<br>\nlines &amp; more</body>")->not->toContain('<p>a</p>')->not->toContain('bbbb')
            ->and($entries['message.txt'])->toBe($text);
    }
});

it('refuses more than 2 GB of parts before sending anything', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->update(['size_bytes' => RequestSubmissionZip::MAX_BYTES]);

    ownerApi($this)->get("/api/request-submissions/{$submission->id}/zip")->assertStatus(413)->assertJsonPath('code', 'too_large');
});

it('stops when the download stops, leaving no decrypted copy behind', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $zip = app(RequestSubmissionZip::class);
    $left = fn (): array => glob(config('echoledger.tmp_dir').'/request-zip-*') ?: [];
    $before = $left();
    $out = fopen('php://memory', 'w+b');
    $writes = 0;
    // Gone while the voice note is written: the message's two entries take four writes, the voice note's header a fifth.
    $zip->write($submission, $zip->plan($submission), $out, function () use (&$writes): bool {
        return ++$writes >= 6;
    });
    rewind($out);
    $bytes = (string) stream_get_contents($out);

    expect($left())->toBe($before)
        ->and($bytes)->toContain('voice-notes/Voice note 1.wav')->not->toContain('files/scope.txt')
        ->and(substr($bytes, -22, 4))->not->toBe("PK\x05\x06");
});

it('writes each original into the ZIP as it is decrypted, never as a decrypted copy on the disk', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $zip = app(RequestSubmissionZip::class);
    $temp = fn (): array => glob(config('echoledger.tmp_dir').'/*') ?: [];
    $before = $temp();
    $seen = [];
    $out = fopen('php://memory', 'w+b');
    // Looked at with every piece written.
    $zip->write($submission, $zip->plan($submission), $out, function () use ($temp, &$seen): bool {
        $seen = array_unique([...$seen, ...$temp()]);

        return false;
    });
    rewind($out);
    $path = RecordingFiles::tempPath('test-zip');
    file_put_contents($path, (string) stream_get_contents($out));
    $read = new ZipArchive;
    expect($read->open($path, ZipArchive::CHECKCONS))->toBeTrue()
        ->and($read->numFiles)->toBe(5)
        ->and($read->getFromName('files/scope.txt'))->toBe('Scope of work')
        ->and($read->statName('voice-notes/Voice note 1.wav')['crc'])->toBe(crc32((string) $read->getFromName('voice-notes/Voice note 1.wav')));
    $read->close();
    @unlink($path);

    expect(array_values(array_diff($seen, $before)))->toBe([]);
});

it('makes one ZIP at a time for each person: another meanwhile is 429 rate_limited, and the next goes once it is done', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $running = RequestSubmissionZip::lock($this->device->user_id);
    expect($running->get())->toBeTrue();

    ownerApi($this)->get("/api/request-submissions/{$submission->id}/zip")->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After', (string) RequestSubmissionZip::BUSY_RETRY_SECONDS);
    // Someone else's ZIP is theirs.
    expect(RequestSubmissionZip::lock($this->device->user_id + 1)->get())->toBeTrue();

    $running->release();
    expect(submissionZipEntries($this, $submission))->toHaveKey('files/scope.txt')
        ->and(submissionZipEntries($this, $submission))->toHaveKey('files/scope.txt');
    // A HEAD request sends no ZIP, so it takes no turn either.
    app('auth')->forgetGuards();
    $this->call('HEAD', "/api/request-submissions/{$submission->id}/zip", [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token])->assertOk();
    // Done: free for the next.
    expect(RequestSubmissionZip::lock($this->device->user_id)->get())->toBeTrue();
});

it('answers a ZIP asked for while the turn is held before any of the work, a HEAD request included', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $running = RequestSubmissionZip::lock($this->device->user_id);
    expect($running->get())->toBeTrue();
    // Too large to send: a plan would refuse it with 413, so 429 is answered before any plan.
    RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->update(['size_bytes' => RequestSubmissionZip::MAX_BYTES]);

    ownerApi($this)->get("/api/request-submissions/{$submission->id}/zip")->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    // A HEAD request sends no ZIP and takes no turn: its size is looked at (and refused) as ever.
    app('auth')->forgetGuards();
    $this->call('HEAD', "/api/request-submissions/{$submission->id}/zip", [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token])->assertStatus(413);
    $running->release();
});

it('lets the turn go at once when a ZIP is refused before it is sent', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $part = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $bytes = $part->size_bytes;
    $part->forceFill(['size_bytes' => RequestSubmissionZip::MAX_BYTES])->save();

    ownerApi($this)->get("/api/request-submissions/{$submission->id}/zip")->assertStatus(413)->assertJsonPath('code', 'too_large');
    $part->forceFill(['size_bytes' => $bytes])->save();

    expect(submissionZipEntries($this, $submission))->toHaveKey('files/scope.txt');
});

it('leaves out a part it cannot read, names it, and sends the rest whole', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $file = RequestUpload::query()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->sole();
    $stored = (string) ClientFile::query()->withoutGlobalScopes()->findOrFail($file->client_file_id)->path;
    app(RecordingFiles::class)->disk()->put($stored, 'not an encrypted file');

    $entries = submissionZipEntries($this, $submission);
    expect(array_keys($entries))->toBe(['message.html', 'message.txt', 'voice-notes/Voice note 1.wav', 'screenshots/shot.png', 'not-included.txt'])
        ->and($entries['not-included.txt'])->toBe("These files could not be read, so they are not in this ZIP:\nfiles/scope.txt\n")
        ->and(RequestSubmissionZip::lock($this->device->user_id)->get())->toBeTrue();
});

it('lets the turn go when a ZIP is made ready and never sent', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    app(RequestSubmissionZip::class)->download($submission, false);
    $next = RequestSubmissionZip::lock($this->device->user_id);

    expect($next->get())->toBeFalse();
    app()->terminate();
    expect($next->get())->toBeTrue();
    // Letting go again is the first one's own turn only, never the next one's.
    app()->terminate();
    expect(RequestSubmissionZip::lock($this->device->user_id)->get())->toBeFalse();
});

it('answers a HEAD request from the parts\' sizes alone: nothing cleaned, no part looked up', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = $query->sql;
    });
    $response = app(RequestSubmissionZip::class)->download($submission, true);

    expect($asked)->toHaveCount(1)->and($asked[0])->toContain('sum(')
        ->and($response->headers->get('Content-Disposition'))->toContain('Ahmed '.$submission->created_at->format('Y-m-d').'.zip')
        ->and($response->headers->get('Content-Type'))->toBe('application/zip');
});

it('counts each part at the size it is kept at, when that is more than its sender said', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->update(['size_bytes' => RequestSubmissionZip::MAX_BYTES]);

    ownerApi($this)->get("/api/request-submissions/{$submission->id}/zip")->assertStatus(413)->assertJsonPath('code', 'too_large');
});

it('takes only what is its maker\'s own, in the submission\'s workspace', function () {
    ownerLink($this, withProject: true);
    $submission = ownerSend($this);
    $other = User::factory()->create();
    ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->where('name', 'scope.txt')->update(['user_id' => $other->id]);
    CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->update(['user_id' => $other->id]);

    expect(array_keys(submissionZipEntries($this, $submission)))->toBe(['message.html', 'message.txt', 'screenshots/shot.png']);
});

it('writes nothing of an entry past the 4 GB a zip can hold', function () {
    $out = fopen('php://memory', 'w+b');
    $zip = new ZipWriter($out, now(), fn (): bool => false);
    $zip->addString('a.txt', 'a');
    $size = ftell($out);

    expect(fn () => $zip->addPieces('b.bin', 0, 0xFFFFFFFF, fn () => null))->toThrow(RuntimeException::class, 'at most 4 GB')
        ->and(ftell($out))->toBe($size);
});
