<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The page a client opens from a link to say whether an agreement is right (docs/MADAD_API.md, MM-13a): the links, of
 * which only the SHA-256 of the secret is kept, and every answer that came through one, only ever added to. Both go with
 * the project. The agreement's id is kept as plain text: only its own class reads agreements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreement_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained('clients')->cascadeOnDelete();
            // The first version: the link shows the newest one that was sent.
            $table->ulid('agreement_id')->index();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_answer_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id']);
        });

        Schema::create('client_agreement_answers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('link_id')->constrained('client_agreement_links')->cascadeOnDelete();
            $table->ulid('agreement_id')->index();
            $table->unsignedInteger('version');
            // SHA-256 of the text that was shown, in all its languages.
            $table->string('fingerprint', 64);
            $table->string('answer', 10);
            // The line they tapped, counted from 0, and their own words (encrypted), under "Something is different".
            $table->unsignedSmallInteger('line')->nullable();
            $table->text('words')->nullable();
            // One press of one opened page: its code saves one answer, also when it comes twice at once.
            $table->string('code_hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
            $table->index(['link_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_answers');
        Schema::dropIfExists('client_agreement_links');
    }
};
