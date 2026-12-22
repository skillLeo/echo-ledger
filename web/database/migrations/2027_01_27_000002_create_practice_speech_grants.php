<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A practice's speech tokens (docs/API.md 2.0.0-ax, App\Services\Assist\PracticeSpeech): each `POST /api/stt/token` with
 * use case `practice` leaves one row, the device and practice it was for, when it was minted, how long its streaming
 * may last and how much of that the device's reports have used. A report counts as practice only under one of these.
 * Times and numbers only. down() drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('practice_speech_grants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('assist_session_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->timestamp('minted_at');
            $table->unsignedInteger('lifetime_ms');
            $table->timestamp('open_until');
            $table->unsignedBigInteger('used_ms')->default(0);
            $table->index(['assist_session_id', 'device_id']);
            $table->index('open_until');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('practice_speech_grants');
    }
};
