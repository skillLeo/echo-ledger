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
 * on offer: Free 3, 0 and $0.15; Pro 30, 30 and $1.50; Business 40, 60 and $2.00.
 *
 * The relay's usage records gain what its plan limits report (services/assist-relay/PROTOCOL.md 9, 10): the Go deeper
 * units an answer took, whether it ran in the grace after the month's live minutes, and its route. And the seconds a
 * session lost to our own failures (POST /api/internal/assist/uncharged) are kept, once per id, so the month's time
 * leaves them out.
 *
 * Only these columns and the new table change: no workspace, person or usage row is touched. down() drops them.
 */
return new class extends Migration
{
    /** @var array<string, array{prep_builds: int, deeper_units: int, prep_usd: float}> */
    private const VALUES = [
        'free' => ['prep_builds' => 3, 'deeper_units' => 0, 'prep_usd' => 0.15],
        'pro' => ['prep_builds' => 30, 'deeper_units' => 30, 'prep_usd' => 1.50],
        'business' => ['prep_builds' => 40, 'deeper_units' => 60, 'prep_usd' => 2.00],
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
            $table->decimal('deeper_units', 4, 1)->default(0)->after('outcome');
            $table->boolean('grace')->default(false)->after('deeper_units');
            $table->string('route', 24)->nullable()->after('grace');
        });
        Schema::create('assist_uncharged', function (Blueprint $table): void {
            $table->string('id', 128)->primary();
            $table->string('assist_session_id', 26)->index();
            $table->foreignId('workspace_id');
            $table->foreignId('user_id')->index();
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
            $table->dropColumn(['deeper_units', 'grace', 'route']);
        });
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn(['prep_builds', 'deeper_units', 'prep_usd']);
        });
    }
};
