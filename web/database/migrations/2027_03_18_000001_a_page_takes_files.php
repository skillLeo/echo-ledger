<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The files that the other person adds to their changes on a page after a call (docs/MADAD_API.md, AG-08). They only lie beside
 * the changes: no line of a page is ever read out of one. The bytes are encrypted in the store of the recordings.
 *
 * Only a new table: with the switch md_page off nothing writes here, and an older app does not know it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreement_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Whose page it is: it counts in their storage.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('link_id')->constrained('client_agreement_links')->cascadeOnDelete();
            // Encrypted: a name says something too.
            $table->text('name');
            $table->string('mime', 100);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('chunk_size_bytes');
            $table->unsignedSmallInteger('total_chunks');
            // Empty while it is still coming.
            $table->string('path')->nullable();
            // The press it was sent with, as the page keeps it. Empty: it was picked and not sent, and is erased within days.
            $table->char('press', 32)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['link_id', 'press']);
            $table->index(['press', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_files');
    }
};
