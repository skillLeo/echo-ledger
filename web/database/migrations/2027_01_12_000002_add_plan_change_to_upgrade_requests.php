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
 * Rollback cannot keep a plan waiting to start. For a lower plan that was paid for (it has a price and an end), the
 * workspace keeps the plan it is on until that end, so nobody loses time they paid for; one that costs nothing or has
 * no end is let go (the workspace's plan ends when it would have, onto the default plan). Then the three columns go.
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
            ->whereNotNull('starts_at')->whereNull('started_at')->whereNotNull('approved_until')->orderBy('starts_at')
            ->get(['workspace_id', 'approved_plan', 'approved_until']);
        foreach ($waiting as $row) {
            $plan = DB::table('plans')->where('key', $row->approved_plan)->first(['price_pkr', 'price_amount', 'price_usd']);
            $priced = $plan !== null && ((int) ($plan->price_pkr ?? 0) > 0 || (float) ($plan->price_amount ?? 0) > 0 || (float) ($plan->price_usd ?? 0) > 0);
            if ($priced) {
                DB::table('workspaces')->where('id', $row->workspace_id)->update(['plan_expires_at' => $row->approved_until, 'updated_at' => $now]);
            }
        }
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        Schema::table('upgrade_requests', function (Blueprint $table) use ($mysql): void {
            // On MySQL and MariaDB up()'s index took over from the foreign key's own, and they refuse to drop it while
            // the key is there: the key goes first and comes back as it was, with its own index.
            if ($mysql) {
                $table->dropForeign(['workspace_id']);
            }
            $table->dropIndex(['workspace_id', 'status', 'started_at']);
            $table->dropColumn(['direction', 'starts_at', 'started_at']);
            if ($mysql) {
                $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            }
        });
    }
};
