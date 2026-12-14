<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADM-01: how often AssemblyAI refused a live session, counted per day, kind and source, from the apps' reports
 * (POST /api/v1/stt/refusals) and the server's own token requests. Counts only: no provider text, no audio, no person.
 * The admin console's red banner and the once-a-day email read them (App\Stt\SttRefusals).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stt_refusals', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('kind', 16);
            $table->string('source', 16);
            // `app` (a device's report) or `server` (the server's own token request).
            $table->string('reporter', 8);
            $table->unsignedInteger('total')->default(0);
            $table->timestamp('last_at');
            $table->timestamps();
            $table->unique(['day', 'kind', 'source', 'reporter']);
            $table->index(['kind', 'last_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stt_refusals');
    }
};
