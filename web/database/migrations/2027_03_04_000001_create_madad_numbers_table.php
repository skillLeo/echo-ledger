<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How well calls are heard, in weekly counts (App\Services\Madad\CallNumbers). `madad_numbers`: one row for a week, a
 * language, an engine and its job. `madad_screen_numbers`: one row for a week and a language, what people saw. Counts,
 * times and money only. Nothing here leads to a person, a workspace, a device or a call, and no row says at what moment it
 * was written: with one call in a week that would say when it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('madad_numbers', function (Blueprint $table): void {
            $table->id();
            // The week's Monday (UTC).
            $table->date('week');
            // As config madad.MA-13a lists them.
            $table->string('language', 12);
            $table->string('engine', 32);
            $table->string('job', 12);
            // Key facts it was asked about; those neither right nor wrong nobody could tell.
            $table->unsignedBigInteger('asked')->default(0);
            $table->unsignedBigInteger('right')->default(0);
            $table->unsignedBigInteger('wrong')->default(0);
            // Clips (or lines, for a translation) sent to it, and why some got no answer.
            $table->unsignedBigInteger('tries')->default(0);
            foreach (['timeout', 'rate_limited', 'auth', 'refused', 'network', 'bad_answer', 'cannot_tell', 'other'] as $reason) {
                $table->unsignedBigInteger('no_'.$reason)->default(0);
            }
            // Answers that came within 1.2, 2.5 and 6 seconds, each counting the faster ones too.
            $table->unsignedBigInteger('within_1200')->default(0);
            $table->unsignedBigInteger('within_2500')->default(0);
            $table->unsignedBigInteger('within_6000')->default(0);
            $table->unsignedBigInteger('sound_ms')->default(0);
            // Millionths of a US dollar.
            $table->unsignedBigInteger('cost_micro_usd')->default(0);
            // What the best engine heard in the whole recording after the call: facts compared, and how many were the same.
            $table->unsignedBigInteger('final_checked')->default(0);
            $table->unsignedBigInteger('final_same')->default(0);
            $table->unique(['week', 'language', 'engine', 'job']);
        });
        Schema::create('madad_screen_numbers', function (Blueprint $table): void {
            $table->id();
            $table->date('week');
            $table->string('language', 12);
            // How the key facts stood in the end: clear, with a red line, as a question, or not checked.
            foreach (['clear', 'marked', 'question', 'unchecked'] as $end) {
                $table->unsignedBigInteger($end)->default(0);
            }
            // Clear ones of which somebody knew the truth later (the final hearing, the person's answer, a correction), and
            // how many of those were wrong: wrong on the screen without a mark. This is the number that decides.
            $table->unsignedBigInteger('clear_checked')->default(0);
            $table->unsignedBigInteger('clear_wrong')->default(0);
            // Red lines, and how many were gone within 6 seconds.
            $table->unsignedBigInteger('red_lines')->default(0);
            $table->unsignedBigInteger('red_gone_6000')->default(0);
            $table->unsignedBigInteger('speech_ms')->default(0);
            $table->unique(['week', 'language']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('madad_screen_numbers');
        Schema::dropIfExists('madad_numbers');
    }
};
