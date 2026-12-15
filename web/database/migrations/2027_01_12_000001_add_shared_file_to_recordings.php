<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * STO-E (docs/PLAN_STORAGE.md §2): the same person's second upload of the very same file reads the encrypted file of
 * the first instead of storing it again. `shared_file_of` names the recording the file was encrypted for (its
 * authenticated data); null, as on every row before, means the recording's own file. A recording that reads another's
 * file adds nothing to storage (`stored_size_bytes` 0) until it is the last one left using it.
 *
 * The indexes find an earlier copy by its SHA-256 and the recordings still using a file before it is erased. Nothing
 * stored is changed. Rollback refuses while any recording still reads another's file: without the column its audio
 * could no longer be decrypted. `php artisan recordings:unshare` gives each its own file first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recordings', function (Blueprint $table): void {
            $table->string('shared_file_of', 26)->nullable();
            $table->index('sha256');
            $table->index('stored_path');
        });
    }

    public function down(): void
    {
        if (DB::table('recordings')->whereNotNull('shared_file_of')->exists()) {
            throw new RuntimeException('Recordings still share stored files; rolling back would leave their audio unreadable. '
                .'Set ECHOLEDGER_DEDUPE_RECORDINGS=false, run `php artisan recordings:unshare`, then roll back.');
        }
        Schema::table('recordings', function (Blueprint $table): void {
            $table->dropIndex(['sha256']);
            $table->dropIndex(['stored_path']);
            $table->dropColumn('shared_file_of');
        });
    }
};
