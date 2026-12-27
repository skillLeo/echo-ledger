<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PDF of an agreed page after a call (docs/MADAD_API.md, AG-10): made once for each version that everybody said yes to, and
 * kept, so the file is the same every time. Only adds a table. It goes with its agreement and its project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreement_papers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // The page's first version, and which of its versions this is.
            $table->foreignUlid('agreement_id')->constrained('client_agreements')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            // Of the file itself: a file with another one is not the original.
            $table->char('sha256', 64)->index();
            // SHA-256 of the mark in the file, to know a changed one again.
            $table->char('mark_hash', 64)->index();
            // Encrypted: the PDF, some 100 KB. In the database, so a backup has it with its page and nothing is left behind.
            $table->mediumText('file');
            $table->timestamp('created_at')->nullable();
            // Two people who ask in the same second get the same file.
            $table->unique(['agreement_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_papers');
    }
};
