<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * STO-D (docs/PLAN_STORAGE.md §5): a storage add-on is asked for, paid and decided as an upgrade request is, with the
 * same reference code, receipts and inbox. `kind` tells them apart (`plan`, every request before; `storage`), with the
 * pack, its size when asked for (staff may change a pack later; the person gets what they paid for) and the period
 * (`month` or `year`) of a storage request, and the currency of its amount when asked for. `plan` keeps the plan the
 * person was on when they asked.
 *
 * Rollback first cancels the storage requests still waiting (staff could otherwise approve one as a plan request for
 * the plan the person is already on), then drops the five columns; the decided ones stay as history.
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
            $table->string('currency', 3)->nullable();
            $table->index(['user_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        $now = now();
        DB::table('upgrade_requests')->where('kind', 'storage')->where('status', 'pending')->whereNull('cancelled_at')
            ->update(['status' => 'declined', 'cancelled_at' => $now, 'decided_at' => $now, 'decided_by' => null, 'reply' => 'Cancelled: storage add-ons were taken away', 'updated_at' => $now]);
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'kind', 'status']);
            $table->dropConstrainedForeignId('storage_addon_id');
            $table->dropColumn(['kind', 'addon_bytes', 'addon_period', 'currency']);
        });
    }
};
