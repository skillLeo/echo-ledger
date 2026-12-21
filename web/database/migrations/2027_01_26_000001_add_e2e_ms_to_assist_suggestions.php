<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Speed as the person sees it (V23-31, V23-25): the app's `shown` action brings `render_ms` (the relay's
 * suggestion_start to the first text on screen) and `e2e_ms` (the other side's last voiced sound to the first word
 * painted). Numbers only; the first ones a suggestion was shown with stay. down() drops both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assist_suggestions', function (Blueprint $table): void {
            $table->unsignedInteger('render_ms')->nullable()->after('shown_at');
            $table->unsignedInteger('e2e_ms')->nullable()->after('render_ms');
        });
    }

    public function down(): void
    {
        Schema::table('assist_suggestions', function (Blueprint $table): void {
            $table->dropColumn(['render_ms', 'e2e_ms']);
        });
    }
};
