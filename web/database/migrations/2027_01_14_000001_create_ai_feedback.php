<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PR-H08: a person's thumbs up or down on an AI answer, or their report of a bad one (Ask, Live Assist, practice),
 * from the apps (POST /api/v1/ai-feedback) and the console's Ask page. The note and the answer's text are encrypted
 * (App\Models\AiFeedback). Staff read the reports on Admin → Reported answers and mark them reviewed. Every row is
 * deleted 90 days after it was sent, and at once with its person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_feedback', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // ask | live_assist | practice
            $table->string('surface', 16);
            // up | down, or null for a report without a rating.
            $table->string('rating', 8)->nullable();
            // wrong | harmful | offensive | other, or null for a rating only.
            $table->string('reason', 16)->nullable();
            $table->text('note')->nullable();
            $table->text('answer_excerpt')->nullable();
            // desktop | android | web
            $table->string('client', 16);
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->index();
            $table->index(['reason', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feedback');
    }
};
