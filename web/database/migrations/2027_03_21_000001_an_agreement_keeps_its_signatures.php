<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agreement that both sides sign (docs/MADAD_API.md, AG-11): what it was made from and where its code goes, the codes, and the
 * signatures. Only adds tables. All three go with their agreement and its project.
 */
return new class extends Migration
{
    public function up(): void
    {
        $owned = static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
        };
        Schema::create('client_agreement_signings', function (Blueprint $table) use ($owned): void {
            $owned($table);
            // The agreement's first version: one row for each agreement.
            $table->foreignUlid('agreement_id')->unique()->constrained('client_agreements')->cascadeOnDelete();
            // The confirmed page it was made from, and which of its versions. Without a foreign key: it is only what was so then.
            $table->char('source_id', 26)->index();
            $table->unsignedSmallInteger('source_version');
            // Encrypted: the full names, companies and cities as they were typed, and which standard sentences in which version.
            $table->text('details');
            // Encrypted: the address the owner gave for the code.
            $table->text('mail');
            $table->timestamps();
        });
        Schema::create('client_agreement_codes', function (Blueprint $table) use ($owned): void {
            $owned($table);
            $table->foreignUlid('agreement_id')->constrained('client_agreements')->cascadeOnDelete();
            $table->string('person', 64);
            // A keyed hash of the code. The code itself is nowhere.
            $table->char('mark', 64);
            // A keyed hash of the text it is for and the address it went to: with another text or address it opens nothing.
            $table->char('meant_for', 64);
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['agreement_id', 'person', 'created_at']);
        });
        Schema::create('client_agreement_signatures', function (Blueprint $table) use ($owned): void {
            $owned($table);
            $table->foreignUlid('agreement_id')->constrained('client_agreements')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('person', 64);
            // The SHA-256 of `seal`. The press in the chain of the page has the same one, so neither can change alone.
            $table->char('press', 64)->unique();
            // Encrypted: the drawing or the letters, the name, how we knew who it was, and the internet address.
            $table->mediumText('seal');
            $table->timestamp('created_at')->nullable();
            // Nobody signs one version twice.
            $table->unique(['agreement_id', 'version', 'person'], 'client_agreement_signatures_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_signatures');
        Schema::dropIfExists('client_agreement_codes');
        Schema::dropIfExists('client_agreement_signings');
    }
};
