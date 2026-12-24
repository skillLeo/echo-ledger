<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Since 2.0.0-ca (App\Services\Usage\LiveTokenAnswers): one row for each answer to a live session's key (captions,
 * dictation, a practice, Live Translate): given, or the reason it was refused, with the app and version that asked, so
 * staff see at once whether a release-day switch turned people away. Counts only: no person, device or words; `account`
 * is a keyed hash that only tells one account from another. Kept 7 days. down() drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_token_answers', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('answered_at');
            $table->string('kind', 16);
            $table->string('outcome', 16);
            $table->string('platform', 16)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('account', 16);
            $table->boolean('paid')->default(false);
            $table->index(['answered_at', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_token_answers');
    }
};
