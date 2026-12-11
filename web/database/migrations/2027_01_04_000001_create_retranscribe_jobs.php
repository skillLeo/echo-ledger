<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Improve a transcript (since 2.1, RTX-01): one row per request to transcribe a recording again, with its state and
 * progress for the apps. The transcripts themselves stay in `transcripts` (the run, then the final one; the one it
 * replaced as kind `previous`, kept 30 days). No transcript text is kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retranscribe_jobs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('capture_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->ulid('transcript_id')->nullable()->index();
            $table->ulid('previous_transcript_id')->nullable();
            $table->string('status', 16);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('language', 16)->nullable();
            $table->unsignedTinyInteger('speakers')->nullable();
            $table->unsignedInteger('minutes')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['capture_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retranscribe_jobs');
    }
};
