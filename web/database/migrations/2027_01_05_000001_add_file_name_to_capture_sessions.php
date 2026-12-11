<?php

declare(strict_types=1);

use App\Services\Titles\ImportedFileNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * LIST-07, contract 2.0.0-ah: the name of an imported file, kept for its Details while the recording gets the automatic
 * title like any other (a file's name is not a title anybody chose). Null for recordings that were not imported. Imports
 * from before this get it only where that is safe (ImportedFileNames: nobody renamed them and the title is still the
 * file's name); no title is changed here, and how many were filled is logged. Rollback drops the column, which is all
 * this wrote: the release before ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->string('file_name', 255)->nullable()->after('title_by_person');
        });
        $filled = ImportedFileNames::backfill();
        if ($filled > 0) {
            Log::info('LIST-07: kept the file name of earlier imports', ['recordings' => $filled]);
        }
    }

    public function down(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->dropColumn('file_name');
        });
    }
};
