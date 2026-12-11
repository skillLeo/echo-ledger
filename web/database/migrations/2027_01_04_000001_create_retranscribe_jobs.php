<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            // The plan minutes it was estimated to use when it started; null when it bills nothing (an own key).
            $table->unsignedInteger('minutes')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['capture_session_id', 'status']);
        });
    }

    /**
     * The release before this one knows no transcript of kind `previous` (reading one fails), so each recording's newest
     * becomes its second version again (`alternate`, as Re-transcribe as left it then) when it has none, and the others
     * go, with the engine's copy queued for deletion as Re-transcribe does. A second version that failed does not count
     * (it goes the same way, and the newest earlier version takes its place); one finished or still running does.
     */
    public function down(): void
    {
        $sessions = DB::table('transcripts')->where('kind', 'previous')->distinct()->pluck('capture_session_id');
        foreach ($sessions as $sessionId) {
            $previous = DB::table('transcripts')->where('capture_session_id', $sessionId)->where('kind', 'previous')
                ->orderByDesc('completed_at')->orderByDesc('created_at')->orderByDesc('id')->get();
            $hasAlternate = false;
            foreach (DB::table('transcripts')->where('capture_session_id', $sessionId)->where('kind', 'alternate')->get() as $alternate) {
                if (in_array($alternate->status, ['pending', 'submitted', 'processing', 'awaiting_device', 'completed'], true)) {
                    $hasAlternate = true;
                } else {
                    self::forget($alternate);
                }
            }
            foreach ($previous as $i => $row) {
                if ($i === 0 && ! $hasAlternate) {
                    DB::table('transcripts')->where('id', $row->id)->update(['kind' => 'alternate', 'updated_at' => now()]);

                    continue;
                }
                self::forget($row);
            }
        }
        Schema::dropIfExists('retranscribe_jobs');
    }

    /** Removes a transcript row, with the engine's copy queued for deletion as Re-transcribe does. */
    private static function forget(object $row): void
    {
        if (is_string($row->provider_job_id) && $row->provider_job_id !== '' && $row->provider_deleted_at === null) {
            DB::table('provider_deletions')->updateOrInsert(
                ['provider' => $row->provider, 'provider_job_id' => mb_substr($row->provider_job_id, 0, 128)],
                ['provider_transcript_id' => $row->provider_transcript_id !== null ? mb_substr((string) $row->provider_transcript_id, 0, 128) : null,
                    'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            );
        }
        DB::table('transcripts')->where('id', $row->id)->delete();
    }
};
