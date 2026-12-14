<?php

declare(strict_types=1);

use App\Services\Storage\StorageMeter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * STO-B (docs/PLAN_STORAGE.md §2): storage is counted per person. `users.used_bytes` is the person's counter, kept up
 * to date on every upload and delete (App\Services\Storage\StorageMeter) and checked by the nightly recount;
 * `capture_sessions.size_bytes` is what one recording takes (its audio and screen moments), for the largest recordings
 * and Free up space. The counters are filled here, best effort: a fill that fails is logged and the nightly
 * `storage:recount` fills them. Rollback drops the columns, which is all this wrote.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'used_bytes')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unsignedBigInteger('used_bytes')->default(0);
                $table->timestamp('storage_counted_at')->nullable();
            });
        }
        if (! Schema::hasColumn('capture_sessions', 'size_bytes')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->unsignedBigInteger('size_bytes')->default(0);
            });
        }
        try {
            // The first count: every counter starts at 0, which is no drift worth a line each.
            $report = app(StorageMeter::class)->recountAll(log: false);
            Log::info('STO-B: storage counted for every person', ['people' => $report['people'], 'corrected' => $report['corrected']]);
        } catch (Throwable $e) {
            Log::warning('STO-B: storage was not counted yet; the nightly recount fills it', ['error' => $e::class]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('capture_sessions', 'size_bytes')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->dropColumn('size_bytes');
            });
        }
        if (Schema::hasColumn('users', 'used_bytes')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn(['used_bytes', 'storage_counted_at']);
            });
        }
    }
};
