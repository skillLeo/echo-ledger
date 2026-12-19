<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Get ready (V23-14, contract 1.9.0-t): a prep's bubbles (text, files, voice notes, the saved CV), the saved CVs
 * ("My documents"), the preparation built from them, and its usage rows, which belong to a prep rather than a session.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A saved CV is the person's, in every workspace of theirs: a workspace deleted leaves it (workspace_id null).
        Schema::create('assist_library_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8)->default('cv');
            $table->string('name', 200);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->unsignedSmallInteger('pages')->nullable();
            $table->string('path')->nullable();
            $table->longText('text')->nullable();
            $table->string('language', 8)->nullable();
            $table->string('status', 10)->default('reading');
            $table->string('error', 40)->nullable();
            // A long PDF's parts read so far (encrypted), one queued job per part: a failed part resumes after them.
            $table->longText('read_parts')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'kind']);
        });

        Schema::create('assist_prep_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('assist_prep_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('section', 16);
            $table->string('kind', 8);
            $table->longText('text')->nullable();
            $table->longText('digest')->nullable();
            $table->string('name', 200)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedSmallInteger('pages')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('path')->nullable();
            $table->ulid('library_file_id')->nullable();
            $table->string('language', 8)->nullable();
            $table->string('status', 10)->default('ready');
            $table->string('error', 40)->nullable();
            // A long PDF's parts read so far (encrypted), one queued job per part: a failed part resumes after them.
            $table->longText('read_parts')->nullable();
            $table->unsignedInteger('tokens')->default(0);
            $table->boolean('edited')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->index(['assist_prep_id', 'section', 'position']);
        });

        Schema::table('assist_preps', function (Blueprint $table): void {
            $table->text('my_name')->nullable();
            $table->boolean('use_project')->default(true);
            $table->string('prep_status', 10)->default('none');
            $table->string('prep_tier', 8)->nullable();
            $table->longText('prep_result')->nullable();
            $table->longText('prep_pack')->nullable();
            $table->string('prep_model', 64)->nullable();
            $table->timestamp('prep_built_at')->nullable();
            $table->string('prep_error', 40)->nullable();
            $table->string('prep_notice', 40)->nullable();
            $table->char('prep_input_hash', 64)->nullable();
            // The build that may write the preparation: a job from an earlier, timed-out build finds another id and stops.
            $table->char('prep_build_id', 26)->nullable();
            $table->boolean('keep')->default(false);
            $table->timestamp('delete_after')->nullable()->index();
            $table->unsignedTinyInteger('corrections_used')->default(0);
            $table->unsignedSmallInteger('voice_notes_added')->default(0);
            // Counts every change to the bubbles (and to my_name); a preparation keeps the count it was built from, and
            // is stale once they differ.
            $table->unsignedInteger('items_version')->default(0);
            $table->unsignedInteger('prep_items_version')->nullable();
        });

        // Voice notes a person added in a month, in every prep: reserved before the engine is asked (a conditional
        // update), never lowered by a delete.
        Schema::create('assist_prep_voice_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'month']);
        });

        // Preps made before retention existed: 180 days after their meeting, or after their last change.
        DB::table('assist_preps')->whereNull('delete_after')->orderBy('id')->chunkById(500, function ($preps): void {
            foreach ($preps as $prep) {
                $from = $prep->scheduled_at ?? $prep->updated_at ?? now()->toDateTimeString();
                DB::table('assist_preps')->where('id', $prep->id)->update(['delete_after' => Carbon::parse($from)->addDays(180)]);
            }
        });

        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->ulid('assist_session_id')->nullable()->change();
            $table->foreignUlid('assist_prep_id')->nullable()->after('assist_session_id')->constrained('assist_preps')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assist_prep_id');
        });
        // Rows that belong to a prep only have no session to keep them under.
        DB::table('assist_usage')->whereNull('assist_session_id')->delete();
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->ulid('assist_session_id')->nullable(false)->change();
        });
        Schema::table('assist_preps', function (Blueprint $table): void {
            $table->dropIndex(['delete_after']);
            $table->dropColumn(['my_name', 'use_project', 'prep_status', 'prep_tier', 'prep_result', 'prep_pack', 'prep_model', 'prep_built_at',
                'prep_error', 'prep_notice', 'prep_input_hash', 'prep_build_id', 'keep', 'delete_after', 'corrections_used', 'voice_notes_added', 'items_version', 'prep_items_version']);
        });
        Schema::dropIfExists('assist_prep_voice_counts');
        Schema::dropIfExists('assist_prep_items');
        Schema::dropIfExists('assist_library_files');
    }
};
