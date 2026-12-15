<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Lower plans (docs/API.md "Changing plan", since 2.0.0-ap): a plan request says whether it asked for a higher or a
 * lower plan than the one the workspace was on (`direction`; null for a storage request and for every request before).
 * A lower plan approved while the paid plan still runs starts when that plan ends (`starts_at`, no gap, no overlap); the
 * hourly plan run switches it on then (`started_at`). An approval that switches at once has both set to that moment.
 *
 * Rollback cannot keep a plan waiting to start, so the workspace keeps the plan it is on until the end of the lower plan
 * it paid for (nobody loses time they paid for); then it drops the three columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->string('direction', 8)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->index(['workspace_id', 'status', 'started_at']);
        });
    }

    public function down(): void
    {
        $now = now();
        $waiting = DB::table('upgrade_requests')->where('kind', 'plan')->where('status', 'approved')
            ->whereNotNull('starts_at')->whereNull('started_at')->orderBy('starts_at')->get(['workspace_id', 'approved_until']);
        foreach ($waiting as $row) {
            DB::table('workspaces')->where('id', $row->workspace_id)->update(['plan_expires_at' => $row->approved_until, 'updated_at' => $now]);
        }
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'status', 'started_at']);
            $table->dropColumn(['direction', 'starts_at', 'started_at']);
        });
    }
};
