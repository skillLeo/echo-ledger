<?php

declare(strict_types=1);

use App\Jobs\FileRequestSubmissionJob;
use App\Models\RequestSubmission;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Stt\Support\WavFile;

/*
 * Shared by the request submission tests (docs/API.md "Request messages", since 2.0.0-cc): a link of the test's
 * person, a send through its page with a voice note, a document and a screenshot, and the person's API.
 */

/** A link (in the project or none) and a send on it. */
function ownerLink(object $test, bool $withProject): void
{
    app('auth')->forgetGuards();
    $test->path = parse_url($test->asToken($test->token)->postJson('/api/request-links', $withProject ? ['client_id' => $test->project->id] : ['title' => 'Papers'])
        ->assertCreated()->json('data.url'), PHP_URL_PATH);
}

function ownerUpload(object $test, string $send, string $bytes, string $name, array $extra = []): string
{
    app('auth')->forgetGuards();
    $page = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $send]);
    $start = $page->postJson($test->path.'/files', ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), ...$extra])->assertCreated();
    foreach ($start->json('missing_chunks') as $index) {
        $chunk = substr($bytes, $index * $start->json('chunk_size'), $start->json('chunk_size'));
        $test->call('POST', $test->path.'/files/'.$start->json('upload_id').'/chunks/'.$index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json', 'HTTP_UPLOAD_CHUNK_SHA256' => hash('sha256', $chunk), 'HTTP_SEND_TOKEN' => $send], $chunk)->assertOk();
    }
    $page->postJson($test->path.'/files/'.$start->json('upload_id').'/complete')->assertOk();

    return (string) $start->json('upload_id');
}

/** A message with a voice note, a document and a screenshot from Ahmed on the current link; filed when [$file]. */
function ownerSend(object $test, bool $file = true): RequestSubmission
{
    app('auth')->forgetGuards();
    $send = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => ''])->postJson($test->path.'/sends')->assertCreated()->json('data.send_token');
    $ids = [
        ownerUpload($test, $send, WavFile::header(1, 16000, 16, 300_000).random_bytes(300_000), 'note.wav', ['part' => 'voice_note']),
        ownerUpload($test, $send, 'Scope of work', 'scope.txt'),
        ownerUpload($test, $send, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), 'shot.png', ['part' => 'screenshot']),
    ];
    app('auth')->forgetGuards();
    $id = $test->withHeaders(['Authorization' => '', RequestSends::HEADER => $send])->postJson($test->path.'/submissions', [
        'message_html' => '<p>Here are the <strong>files</strong>.</p>', 'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.test', 'upload_ids' => $ids,
    ])->assertCreated()->json('data.id');
    $submission = RequestSubmission::acrossPeople()->findOrFail($id);
    if ($file) {
        (new FileRequestSubmissionJob($id))->handle(app(RequestSubmissionFiling::class));
    }

    return $submission->fresh();
}

function ownerApi(object $test): object
{
    app('auth')->forgetGuards();

    return $test->asToken($test->token);
}
