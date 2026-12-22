<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Live Assist's numbers read the prepared answers and openings shown in a period (AssistStats: model `prepared`, the
 * kind, shown_at in the period, the newest first): one index serves both the count and the read. down() drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assist_suggestions', function (Blueprint $table): void {
            $table->index(['model', 'kind', 'shown_at'], 'assist_suggestions_model_kind_shown_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('assist_suggestions', function (Blueprint $table): void {
            $table->dropIndex('assist_suggestions_model_kind_shown_at_index');
        });
    }
};
