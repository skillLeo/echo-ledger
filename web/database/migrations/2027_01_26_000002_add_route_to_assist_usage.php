<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Speed and cost per route (V23-31, services/assist-relay/PROTOCOL.md "Speed and cost per route"): each usage record's
 * `route` (answer, shorter, go_deeper, rewrite, upgrade, screen, screen_go_deeper, practice, facts, summary, opening,
 * prepared), the `error` code the app got, the provider's `refusal` category, and a Go deeper's `deeper_units` (1, or
 * 2.5 on Best). Codes and numbers only. Rows from before stay empty (the admin page reads their route from their kind).
 * down() drops the four columns and the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->string('route', 24)->nullable()->after('kind');
            $table->string('error', 40)->nullable()->after('outcome');
            $table->string('refusal', 32)->nullable()->after('error');
            $table->decimal('deeper_units', 4, 1)->nullable()->after('refusal');
            $table->index(['occurred_at', 'route']);
        });
    }

    public function down(): void
    {
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->dropIndex(['occurred_at', 'route']);
            $table->dropColumn(['route', 'error', 'refusal', 'deeper_units']);
        });
    }
};
