<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * AIX-01, since 2.1 (docs/API.md "For AI, with screens"): a large recording's For AI export (ZIP or PDF) is made on the
 * queue, stored encrypted on the recordings disk (exports/ai/) and deleted 24 hours after it is ready, like "Export my
 * data". The session is a plain column, not a foreign key, so a deleted recording's file is still erased by the hourly
 * prune. Screens gain the app and window they were taken from, null until the desktop sends them.
 *
 * New table and nullable columns only. Rollback drops both; a file still on the disk goes by hand (exports/ai/).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_exports')) {
            Schema::create('ai_exports', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('workspace_id');
                $table->ulid('capture_session_id');
                $table->ulid('transcript_id');
                // ai_zip | ai_pdf
                $table->string('format', 8);
                $table->string('status', 16)->default('making');
                $table->string('filename', 255);
                $table->string('path', 255)->nullable();
                $table->unsignedBigInteger('bytes')->nullable();
                $table->string('error', 255)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'transcript_id', 'format', 'status']);
                $table->index(['status', 'expires_at']);
            });
        }
        Schema::table('screens', function (Blueprint $table): void {
            if (! Schema::hasColumn('screens', 'app')) {
                $table->string('app', 80)->nullable()->after('trigger');
            }
            if (! Schema::hasColumn('screens', 'window_title')) {
                $table->string('window_title', 255)->nullable()->after('app');
            }
        });
    }

    public function down(): void
    {
        Schema::table('screens', function (Blueprint $table): void {
            $table->dropColumn(['app', 'window_title']);
        });
        Schema::dropIfExists('ai_exports');
    }
};
