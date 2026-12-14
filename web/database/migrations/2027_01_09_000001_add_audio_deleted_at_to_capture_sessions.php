<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * docs/PLAN_STORAGE.md §7 `recordings.audio_deleted_at`: when a recording's audio went to Trash while its transcript,
 * notes and screens stay (Free up space, and the retention rules). The audio stays on disk, counted as Trash, until
 * Trash is emptied or its hours are over (App\Services\Storage\AudioBin). Shared by the retention work: made only when
 * missing, so either migration may run first, and taken away on rollback only by the migration that made it (this one
 * leaves the marker table `audio_deleted_at_made_by_storage` when it does), so a rollback never loses the other's data.
 */
return new class extends Migration
{
    private const MARKER = 'audio_deleted_at_made_by_storage';

    public function up(): void
    {
        if (Schema::hasColumn('capture_sessions', 'audio_deleted_at')) {
            return;
        }
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->timestamp('audio_deleted_at')->nullable();
        });
        Schema::create(self::MARKER, function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::MARKER)) {
            return; // the retention work made the column: it stays, with its data
        }
        if (Schema::hasColumn('capture_sessions', 'audio_deleted_at')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->dropColumn('audio_deleted_at');
            });
        }
        Schema::drop(self::MARKER);
    }
};
