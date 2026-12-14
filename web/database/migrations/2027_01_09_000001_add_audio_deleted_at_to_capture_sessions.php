<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * docs/PLAN_STORAGE.md §7 `recordings.audio_deleted_at`: when a recording's audio went to Trash while its transcript,
 * notes and screens stay (Free up space, and the retention rules). The audio stays on disk, counted as Trash, until
 * Trash is emptied or its hours are over (App\Services\Storage\AudioBin). Shared by the retention work: made only when
 * missing, so either migration may run first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('capture_sessions', 'audio_deleted_at')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->timestamp('audio_deleted_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('capture_sessions', 'audio_deleted_at')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->dropColumn('audio_deleted_at');
            });
        }
    }
};
