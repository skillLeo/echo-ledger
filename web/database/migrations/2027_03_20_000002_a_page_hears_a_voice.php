<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the other person said about a page after a call instead of writing it (docs/MADAD_API.md, AG-08b). The sound lies encrypted
 * in the store of the recordings until two engines have heard it, one hour at the most; the words are erased after two days.
 *
 * Only a new table: with the switch md_page off nothing writes here, and an older app does not know it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreement_voices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Whose page it is: they pay for the hearing.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('link_id')->constrained('client_agreement_links')->cascadeOnDelete();
            // The text of the page they spoke about: its line numbers mean nothing on another one.
            $table->char('fingerprint', 64);
            $table->char('sha256', 64);
            // waits | hearing | words | heard | sent | failed
            $table->string('state', 16);
            // How often the model was asked about the words.
            $table->unsignedTinyInteger('asked')->default(0);
            // The sound. Empty once it is erased.
            $table->string('path')->nullable();
            // What both engines heard and where the model points, encrypted.
            $table->longText('heard')->nullable();
            $table->timestamps();
            $table->index(['link_id', 'sha256']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_voices');
    }
};
