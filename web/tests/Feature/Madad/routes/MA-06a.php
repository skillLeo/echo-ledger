<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use App\Services\CredentialVault;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

$ask = fn (Device $owner, Device $files): array => [
    'uri' => '/api/madad/calls/'.Fx::session($owner->user, $owner, ['status' => SessionStatus::Recording, 'workspace_id' => $owner->workspace_id])->id.'/ear1',
    'body' => ['sides' => ['me' => ['into' => 'ar'], 'client' => ['into' => 'ur']], 'file_id' => Fx::client($files->user)->id],
];

return [
    'api.madad.calls.ear1' => ['method' => 'POST', 'right' => 'stt:token', 'flag' => ['gt_captions', 'md_window'], 'answer' => 200,
        'make' => function (Device $owner) use ($ask): array {
            callChecksFor($owner);
            app(CredentialVault::class)->put('soniox', 'api_key', 'account-key');
            Http::fake(['api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'one-stream-key'], 201)]);

            return $ask($owner, $owner);
        },
        // A call of the owner with a project of somebody else.
        'mixes' => fn (Device $owner, Device $stranger): array => [$ask($owner, $stranger)]],
];
