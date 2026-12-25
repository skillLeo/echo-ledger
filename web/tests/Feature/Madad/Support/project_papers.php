<?php

declare(strict_types=1);

use App\Models\ClientFile;
use App\Models\Device;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/** A paper in a project of its own, sealed on the (pretended) disk as the app adds it. */
function projectPaper(Device $owner, string $bytes = '%PDF-1.7', string $mime = 'application/pdf'): ClientFile
{
    static $disk = null;
    if ($disk !== app()) {
        // Once in a test: a second one would empty it.
        Storage::fake('recordings');
        $disk = app();
    }
    $project = Fx::client($owner->user);
    $project->forceFill(['workspace_id' => $owner->workspace_id])->save();
    $file = ClientFile::query()->withoutGlobalScopes()->create(['workspace_id' => $owner->workspace_id, 'user_id' => $owner->user_id, 'client_id' => $project->id,
        'name' => 'Offer', 'mime' => $mime, 'size_bytes' => strlen($bytes), 'status' => 'ready', 'text' => 'x']);
    $plain = (string) tempnam(sys_get_temp_dir(), 'el-test-');
    file_put_contents($plain, $bytes);
    app(RecordingFiles::class)->encryptInto($plain, $path = "client-files/{$project->id}/{$file->id}.elr", $file->id);
    @unlink($plain);
    $file->forceFill(['path' => $path])->save();

    return $file;
}

function pageAddress(ClientFile $file, int|string $page = 1): string
{
    return "/api/madad/projects/{$file->client_id}/files/{$file->id}/pages/{$page}";
}
