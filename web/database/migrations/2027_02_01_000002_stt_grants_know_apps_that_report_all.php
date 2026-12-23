<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Since 2.0.0-bx (App\Services\Usage\SttGrants): whether the app that asked for a grant reports every grant it is given
 * (0 ms for one it never used, and a run cut short by a crash once it starts again), so a grant with no report from it
 * may be charged; and an index for the grants a person started in the last hour (the hourly limit). down() drops both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stt_grants', function (Blueprint $table): void {
            $table->boolean('reports_all')->default(false)->after('length_seconds');
            $table->index(['user_id', 'minted_at']);
        });
    }

    public function down(): void
    {
        Schema::table('stt_grants', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'minted_at']);
            $table->dropColumn('reports_all');
        });
    }
};
