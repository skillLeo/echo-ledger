<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Screen help's looks (plan CA-A10): how many pictures of a window a person may send to the Live Assist model a month,
 * per plan, editable in Admin › Plans. Empty means config/assist.php's value. The plan's defaults go on the three plans
 * on offer: Free 5, Pro 60, Business 200 per person. Only the plans change, and only this column (not updated_at): no
 * workspace, person or usage row. down() drops the column, so the config applies again.
 */
return new class extends Migration
{
    /** @var array<string, int> */
    private const VALUES = ['free' => 5, 'pro' => 60, 'business' => 200];

    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->unsignedInteger('screen_looks')->nullable()->after('practice_usd');
        });
        foreach (self::VALUES as $key => $looks) {
            DB::table('plans')->where('key', $key)->update(['screen_looks' => $looks]);
        }
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('screen_looks');
        });
    }
};
