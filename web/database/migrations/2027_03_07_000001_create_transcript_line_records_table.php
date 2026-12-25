<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last record of every line of a captioned call, one row for each live transcript. It hangs on the transcript, not on
 * the recording: a deleted recording keeps its row for a while, its transcripts go, and the database takes this row along.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transcript_line_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('transcript_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('contract', 16);
            $table->unsignedInteger('line_count');
            $table->longText('records'); // packed, then sealed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transcript_line_records');
    }
};
