<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The row of a call stays when its recording is erased for good, so that what the call had spent by then is still booked
 * (App\Services\Madad\CallNumbers). It holds ids, times and numbers only; it goes with its person and its workspace, and
 * a few days after the recording by itself (App\Models\MadadCall::prunable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('madad_calls', fn (Blueprint $table) => $table->dropForeign(['capture_session_id']));
    }

    public function down(): void
    {
        // A row without its recording cannot have the foreign key: before this migration it went with the recording.
        DB::table('madad_calls')->whereNotIn('capture_session_id', DB::table('capture_sessions')->select('id'))->delete();
        Schema::table('madad_calls', fn (Blueprint $table) => $table->foreign('capture_session_id')->references('id')->on('capture_sessions')->cascadeOnDelete());
    }
};
