<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Every streaming speech grant the server gives (App\Services\Usage\SttGrants, docs/API.md "Streaming grants"): each
 * `POST /api/stt/token` and `POST /api/live-translate/token` leaves one row, the person, workspace and device it was
 * for, what it was for, its engine and channels, its full length and until when its report counts. A usage report
 * marks the grant it came under; one that never came is charged at its full length once it ran out.
 * Times and numbers only. down() drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stt_grants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Kept when the device is removed, so a grant no report came under is still charged.
            $table->foreignUlid('device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16);
            $table->string('use_case', 32);
            $table->string('provider', 32);
            $table->unsignedTinyInteger('channels');
            $table->unsignedInteger('length_seconds');
            $table->timestamp('minted_at');
            $table->timestamp('open_until');
            $table->timestamp('reported_at')->nullable();
            $table->unsignedBigInteger('reported_ms')->default(0);
            $table->timestamp('charged_at')->nullable();
            $table->unsignedBigInteger('charged_ms')->default(0);
            $table->index(['user_id', 'open_until']);
            $table->index(['device_id', 'kind', 'minted_at']);
            $table->index(['charged_at', 'reported_at', 'open_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stt_grants');
    }
};
