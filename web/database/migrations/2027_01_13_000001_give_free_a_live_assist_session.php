<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The owner's decision of 2026-12-16: Free gets one 15-minute live Live Assist session a month, in Fast, with $0.25 of AI
 * budget (config/assist.php gives Free the Fast mode). Free's live minutes and budget become 15 and $0.25 only while the
 * plan still holds the none the v2.0 limits migration gave it (0 and $0): a value an admin chose in Admin › Plans stays,
 * so on a server where it was already set this changes nothing. Practice keeps its own 30 minutes and $1. Rollback puts
 * the none back only where this step wrote it and nobody changed it since: it leaves the marker table
 * `free_live_assist_given` when it writes.
 */
return new class extends Migration
{
    private const MARKER = 'free_live_assist_given';

    public function up(): void
    {
        $changed = DB::table('plans')->where('key', 'free')->where('assist_minutes', 0)->where('assist_usd', 0)
            ->update(['assist_minutes' => 15, 'assist_usd' => 0.25]);
        if ($changed > 0 && ! Schema::hasTable(self::MARKER)) {
            Schema::create(self::MARKER, function (Blueprint $table): void {
                $table->id();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::MARKER)) {
            return;
        }
        DB::table('plans')->where('key', 'free')->where('assist_minutes', 15)->where('assist_usd', 0.25)
            ->update(['assist_minutes' => 0, 'assist_usd' => 0]);
        Schema::drop(self::MARKER);
    }
};
