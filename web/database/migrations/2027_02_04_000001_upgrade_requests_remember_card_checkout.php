<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card payments: a plan request remembers that its person started paying by card on Freemius, for which Freemius plan
 * and when (the request's own `plan` is the plan key). A paid license is matched to the request, and so to its
 * workspace, through these. Empty for every request paid by bank transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->string('card_plan_id', 20)->nullable()->after('started_at');
            $table->timestamp('card_started_at')->nullable()->after('card_plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->dropColumn(['card_plan_id', 'card_started_at']);
        });
    }
};
