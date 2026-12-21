<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Call Assistant's plans and tiers (V23-15, docs/API_ASSIST.md "Plans"). Each plan gets the month's counts per person,
 * editable in Admin › Plans (empty means config/assist.php's value): Get ready builds (`prep_builds`), Go deeper units
 * (`deeper_units`, a Best answer counts 2.5) and the money for preparing (`prep_usd`). The defaults go on the three plans
 * on offer (the owner's plan CA-A10): Free 3, 0 and $0.15; Pro 30, 30 and $1.50; Business 100, 100 and $2.00. Screen
 * help and the project folder are features of a plan (Admin › Plans › Call Assistant) with nothing to change here: a
 * plan that never set one has config/assist.php's (screen help on every plan, the project folder on Business and
 * Personal).
 *
 * The relay's usage records gain whether an answer ran in the grace after the month's live minutes (PROTOCOL.md 10; the
 * route and the Go deeper units came with V23-31's 2027_01_26_000002). And the seconds a session lost to our own
 * failures (POST /api/internal/assist/uncharged) are kept, once per id, so the month's time leaves them out; they go
 * with their session, person or workspace.
 *
 * Only these columns and the new table change: no workspace, person or usage row is touched. down() drops them.
 */
return new class extends Migration
{
    /** @var array<string, array{prep_builds: int, deeper_units: int, prep_usd: float}> */
    private const VALUES = [
        'free' => ['prep_builds' => 3, 'deeper_units' => 0, 'prep_usd' => 0.15],
        'pro' => ['prep_builds' => 30, 'deeper_units' => 30, 'prep_usd' => 1.50],
        'business' => ['prep_builds' => 100, 'deeper_units' => 100, 'prep_usd' => 2.00],
    ];

    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->unsignedInteger('prep_builds')->nullable()->after('screen_looks');
            $table->unsignedInteger('deeper_units')->nullable()->after('prep_builds');
            $table->decimal('prep_usd', 10, 2)->nullable()->after('deeper_units');
        });
        foreach (self::VALUES as $key => $values) {
            DB::table('plans')->where('key', $key)->update($values);
        }
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->boolean('grace')->default(false)->after('deeper_units');
        });
        Schema::create('assist_uncharged', function (Blueprint $table): void {
            $table->string('id', 128)->primary();
            $table->foreignUlid('assist_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('seconds');
            $table->string('reason', 20);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assist_uncharged');
        Schema::table('assist_usage', function (Blueprint $table): void {
            $table->dropColumn('grace');
        });
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn(['prep_builds', 'deeper_units', 'prep_usd']);
        });
    }
};
