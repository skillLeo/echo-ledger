<?php

declare(strict_types=1);

namespace Tests\Feature\Storage\Support;

use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\Screen;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/** Storage test helpers (STO-B): plans with a storage limit and recordings of an exact size. */
final class StorageFixtures
{
    public const MB = 1024 * 1024;

    /** Puts the person's own workspace on a new plan with [$bytes] of storage (null = Unlimited). */
    public static function plan(User $user, ?int $bytes, array $attributes = []): Plan
    {
        $plan = Plan::query()->create(['key' => 'sto-'.Str::lower(Str::random(8)), 'name' => 'Storage test', 'storage_bytes' => $bytes, ...$attributes]);
        Workspace::query()->findOrFail($user->current_workspace_id)->forceFill(['plan_id' => $plan->id])->save();
        app(Entitlements::class)->forget();

        return $plan;
    }

    /** A recording of [$user] whose stored audio takes exactly [$bytes] (the row only: no file is read). */
    public static function recording(User $user, int $bytes, array $attributes = []): CaptureSession
    {
        $session = Fx::session($user, null, ['status' => 'completed', ...$attributes]);
        self::audio($session, $bytes);

        return $session->refresh();
    }

    public static function audio(CaptureSession $session, int $bytes): Recording
    {
        return Recording::query()->create([
            'capture_session_id' => $session->id, 'role' => 'primary', 'mime' => 'audio/ogg', 'channels' => 1,
            'declared_size_bytes' => $bytes, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => self::MB, 'total_chunks' => 1,
            'received_chunks' => [0], 'upload_status' => UploadStatus::Ready, 'stored_path' => 'recordings/'.Str::ulid().'.elr',
            'stored_size_bytes' => $bytes, 'key_id' => 'k1', 'assembled_at' => now(),
        ]);
    }

    public static function screen(CaptureSession $session, int $bytes): Screen
    {
        return Screen::query()->withoutGlobalScopes()->create([
            'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id, 'at_ms' => random_int(1, 100000), 'width' => 1, 'height' => 1,
            'trigger' => 'manual', 'sha256' => bin2hex(random_bytes(32)), 'mime' => 'image/png', 'bytes' => $bytes, 'stored_bytes' => $bytes,
        ]);
    }

    /** A transcribed recording: audio of [$bytes] and a finished final transcript. */
    public static function transcribed(User $user, int $bytes, array $attributes = []): CaptureSession
    {
        $session = self::recording($user, $bytes, $attributes);
        Fx::transcript($session);

        return $session;
    }
}
