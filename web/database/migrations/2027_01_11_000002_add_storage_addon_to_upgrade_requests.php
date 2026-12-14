<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * STO-D (docs/PLAN_STORAGE.md §5): a storage add-on is asked for, paid and decided as an upgrade request is, with the
 * same reference code, receipts and inbox. `kind` tells them apart (`plan`, every request before; `storage`), with the
 * pack, its size when asked for (staff may change a pack later; the person gets what they paid for) and the period
 * (`month` or `year`) of a storage request. `plan` keeps the plan the person was on when they asked.
 *
 * Rollback drops the four columns; the storage requests' rows stay as plan requests for their plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->string('kind', 16)->default('plan');
            $table->foreignId('storage_addon_id')->nullable()->constrained('storage_addons')->nullOnDelete();
            $table->unsignedBigInteger('addon_bytes')->nullable();
            $table->string('addon_period', 8)->nullable();
            $table->index(['user_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'kind', 'status']);
            $table->dropConstrainedForeignId('storage_addon_id');
            $table->dropColumn(['kind', 'addon_bytes', 'addon_period']);
        });
    }
};
