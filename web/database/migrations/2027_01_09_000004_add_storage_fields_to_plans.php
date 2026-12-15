<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * STO-B (docs/PLAN_STORAGE.md §6): per plan, whether storage add-ons may be bought and how many days a device keeps new
 * calls when the account is full (0 = off, 1 to 14, 7 by default). The plan's storage limit stays `plans.storage_bytes`
 * (null = Unlimited), the column every limit check already reads.
 *
 * Free goes from 1 GB to 2 GB, only while it still holds the value the v1.6 plans migration gave it, so a limit the
 * admin chose is kept. Paid storage is never cut here: Pro keeps its 20 GB until the owner decides (a smaller Pro
 * would fill paying people's accounts at once), and a plan called Ultra does not exist, so none is set for it. What a plan held is kept in `plans_before_storage` for down(). Add-ons are off on
 * Free, on elsewhere.
 */
return new class extends Migration
{
    private const GB = 1024 ** 3;

    /** key => [the v1.6 value, the new default]; only raises. */
    private const DEFAULTS = ['free' => [self::GB, 2 * self::GB]];

    public function up(): void
    {
        if (! Schema::hasColumn('plans', 'addons_allowed')) {
            Schema::table('plans', function (Blueprint $table): void {
                $table->boolean('addons_allowed')->default(true);
                $table->unsignedTinyInteger('full_device_days')->default(7);
            });
        }
        DB::table('plans')->where('key', 'free')->update(['addons_allowed' => false]);

        if (! Schema::hasTable('plans_before_storage')) {
            Schema::create('plans_before_storage', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64);
                $table->unsignedBigInteger('storage_bytes')->nullable();
                $table->timestamps();
            });
        }
        foreach (self::DEFAULTS as $key => [$was, $default]) {
            $plan = DB::table('plans')->where('key', $key)->first(['id', 'storage_bytes']);
            if ($plan === null || (int) $plan->storage_bytes !== $was) {
                continue;
            }
            DB::table('plans_before_storage')->insert(['key' => $key, 'storage_bytes' => $was, 'created_at' => now(), 'updated_at' => now()]);
            // updated_at stays: the plan's own settings did not change, only the default it started with.
            DB::table('plans')->where('id', $plan->id)->update(['storage_bytes' => $default]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plans_before_storage')) {
            foreach (DB::table('plans_before_storage')->get() as $row) {
                $default = self::DEFAULTS[$row->key][1] ?? null;
                // Only a value nobody changed since goes back.
                DB::table('plans')->where('key', $row->key)->where('storage_bytes', $default)->update(['storage_bytes' => $row->storage_bytes]);
            }
            Schema::drop('plans_before_storage');
        }
        if (Schema::hasColumn('plans', 'addons_allowed')) {
            Schema::table('plans', function (Blueprint $table): void {
                $table->dropColumn(['addons_allowed', 'full_device_days']);
            });
        }
    }
};
