<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sentences somebody can begin a call with, written once from what the project knows. A row is one question: it is there
 * before the question is sent, so nobody asks the same twice, and it goes with its project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_sentences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // What they were made from, as a keyed hash: other facts by now, and they are not shown any more.
            $table->char('mark', 64);
            // writing | written
            $table->string('state', 16);
            // Encrypted. Null while nobody has answered; an empty list when no sentence was left.
            $table->text('items')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'mark']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_sentences');
    }
};
