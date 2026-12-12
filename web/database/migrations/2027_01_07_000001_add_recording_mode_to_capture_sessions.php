<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * How a recording was made (since 2.1, REC-02): `in_person` for several people in one room on one microphone (the
 * desktop's Record now with no meeting). Its engines are asked to tell the speakers apart. Null as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->string('recording_mode', 16)->nullable()->after('source_app');
        });
    }

    public function down(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->dropColumn('recording_mode');
        });
    }
};
