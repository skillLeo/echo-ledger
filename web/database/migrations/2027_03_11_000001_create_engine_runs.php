<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Compare engines and the Accuracy Lab: two versions of one engine on one recording (App\Models\EngineRun).
 *
 * `transcripts` holds one comparison run for each recording and engine. A finished run moves here, with its id, before the
 * next version of its engine starts; a version picked while another one runs waits here, still without words. What a run
 * cost stays in `usage_ledger` under the same id.
 *
 * The words of a call lie in text, segments and meta, and an engine's answer in error: all four are encrypted. A row goes
 * with its recording and its workspace.
 *
 * Adds one table and changes nothing else; down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engine_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('capture_session_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            // The model picked by name; '' runs the one set on Settings.
            $table->string('version', 64)->default('');
            $table->string('status', 24)->index();
            $table->string('language', 16)->nullable();
            $table->longText('text')->nullable();
            $table->longText('segments')->nullable();
            $table->longText('meta')->nullable();
            $table->text('error')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['capture_session_id', 'provider', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engine_runs');
    }
};
