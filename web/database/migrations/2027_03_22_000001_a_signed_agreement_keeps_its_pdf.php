<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The PDF of an agreement that both sides signed (docs/MADAD_API.md, AG-11), with their signatures in it: made once for each version
 * and kept, as client_agreement_papers does for a page that everybody said yes to. A table of its own, because an agreement that was
 * signed before there were signatures in the PDF has a file there already. That one stays as it is. Only adds a table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreement_signed_papers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // The agreement's first version, and which of its versions this is.
            $table->foreignUlid('agreement_id')->constrained('client_agreements')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            // Of the file itself: a file with another one is not the original.
            $table->char('sha256', 64)->index();
            // SHA-256 of the mark in the file, to know a changed one again.
            $table->char('mark_hash', 64)->index();
            // Encrypted: the PDF.
            $table->mediumText('file');
            $table->timestamp('created_at')->nullable();
            // Two people who ask in the same second get the same file.
            $table->unique(['agreement_id', 'version'], 'client_agreement_signed_papers_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_signed_papers');
    }
};
