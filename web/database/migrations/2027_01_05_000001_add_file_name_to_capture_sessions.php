<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * LIST-07, contract 2.0.0-ac: the name of an imported file, kept for its Details while the recording gets the automatic
 * title like any other (a file's name is not a title anybody chose). Null for recordings that were not imported, and for
 * imports from before this. Rollback drops the column: the release before ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->string('file_name', 255)->nullable()->after('title_by_person');
        });
    }

    public function down(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->dropColumn('file_name');
        });
    }
};
