<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A page after a call while it is prepared, one for each call that somebody asked it for. What stands in it is encrypted and only
 * its owner sees it. It goes with its call and with its project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_page_drafts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('capture_session_id')->unique()->constrained()->cascadeOnDelete();
            // waiting | written | ready | failed
            $table->string('state', 16);
            // A fixed word: why it waits or failed.
            $table->string('reason', 24)->nullable();
            // The languages of the page: "en,ar".
            $table->string('languages', 16);
            // How often the step it is at was asked, and how often its call got other words meanwhile.
            $table->unsignedTinyInteger('tries')->default(0);
            $table->unsignedTinyInteger('rounds')->default(0);
            // The words it was made from, as a keyed hash.
            $table->char('text_hash', 64)->nullable();
            // Encrypted: the lines, what was left out, what nobody spoke of.
            $table->longText('body')->nullable();
            $table->timestamp('wanted_at');
            // A question is being answered since then.
            $table->timestamp('busy_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_page_drafts');
    }
};
