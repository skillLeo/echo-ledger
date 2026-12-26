<?php

declare(strict_types=1);

use App\Models\ClientAgreementFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/page_browser.php';

/*
| What the script of a page after a call does with a file that somebody adds to their changes (docs/MADAD_API.md, AG-08): it says
| that the file comes, sends its parts, and hands its id to the list. Invented files only.
*/

const FILE_PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

/** Says that a file comes. [$over] in place of what the page's script would send. */
function fileStart(string $token, string $code, string $name, string $bytes, array $over = [], array $headers = [], array $cookies = []): TestResponse
{
    return test()->call('POST', "/m/a/{$token}/files", [...['code' => $code, 'name' => $name, 'type' => '', 'size' => (string) strlen($bytes), 'sha256' => hash('sha256', $bytes)], ...$over], $cookies, [],
        test()->transformHeadersToServerVars($headers));
}

function filePart(string $token, string $code, string $id, int $index, string $bytes, ?string $sha256 = null, array $headers = []): TestResponse
{
    return test()->call('POST', "/m/a/{$token}/files", [], [], [], test()->transformHeadersToServerVars(['Content-Type' => 'application/octet-stream', 'Upload-Code' => $code, 'Upload-Id' => $id,
        'Upload-Chunk-Index' => (string) $index, 'Upload-Chunk-Sha256' => $sha256 ?? hash('sha256', $bytes), ...$headers]), $bytes);
}

/** Sends the whole file as the page's script does, and answers its id. */
function fileSend(string $token, string $code, string $name, string $bytes): string
{
    $start = fileStart($token, $code, $name, $bytes)->assertOk()->json();
    foreach ($start['missing'] as $index) {
        $last = filePart($token, $code, $start['id'], $index, substr($bytes, $index * $start['part_bytes'], $start['part_bytes']))->assertOk()->json();
    }
    expect($last['missing'] ?? $start['missing'])->toBe([]);

    return $start['id'];
}

/** The list of somebody with one change in it: other words for a task. */
function filePage(string $token): TestResponse
{
    $list = pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk();

    return pageTap($token, pageTap($token, $list, 'do', 'line:4')->assertOk(), 'do', 'put:4', ['f[text]' => 'Confirms the tax in writing', 'f[why]' => 'want'])->assertOk();
}

/** What the page's script does when files are there: it hands their ids to the list. */
function fileAdd(string $token, TestResponse $page, string ...$ids): TestResponse
{
    $edit = pageDocument($page)->getElementById('edit');
    $sent = [];
    foreach ($edit->querySelectorAll('input[type="hidden"]') as $field) {
        $sent[$field->getAttribute('name')] = $field->getAttribute('value');
    }

    return pagePost($token, [...$sent, 'do' => 'file:'.implode(',', $ids)]);
}

function fileRow(string $id): ?ClientAgreementFile
{
    return ClientAgreementFile::acrossPeople()->find($id);
}

/** @return list<string> everything that lies in the store */
function filesKept(): array
{
    return Storage::disk('recordings')->allFiles();
}
