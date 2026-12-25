<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How often the checks of a call spoke and what people did with their cards, in weekly counts (App\Services\Madad\CallNumbers
 * writes them, CheckSwitches reads them). `madad_check_numbers`: one row for a week, a language and a check.
 * `madad_quiet_numbers`: how often which rule held a card back. As in madad_numbers, nothing leads to a person, a workspace,
 * a device or a call, and no row says at what moment it was written.
 *
 * Which checks came in a call, and which of them somebody called wrong, stands in the call's own row until a day after its
 * last ticket, when no part can come any more: that is how one call counts once, however many parts it has.
 *
 * `madad_check_marks`: that somebody called a check wrong this week, so that a person counts once a week for it. Only a keyed
 * hash of the person, the check and the week, and it is deleted when the week is over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('madad_check_numbers', function (Blueprint $table): void {
            $table->id();
            // The week's Monday (UTC).
            $table->date('week');
            // The language of the other side, as config madad.MA-13a lists it.
            $table->string('language', 12);
            // 1 to 9, as docs/MADAD_CONTRACT.md numbers the cards.
            $table->unsignedTinyInteger('check');
            // Calls in which it came, and calls in which somebody said that it was wrong (one a week of each person).
            $table->unsignedBigInteger('calls')->default(0);
            $table->unsignedBigInteger('calls_wrong')->default(0);
            // Cards that stood on a screen, and what people did with them.
            foreach (['shown', 'not_important', 'wrong', 'closed', 'answered', 'expired', 'taken_back'] as $count) {
                $table->unsignedBigInteger($count)->default(0);
            }
            $table->unique(['week', 'language', 'check']);
        });
        Schema::create('madad_quiet_numbers', function (Blueprint $table): void {
            $table->id();
            $table->date('week');
            $table->string('language', 12);
            // 0: the rule held a number back before any check looked at it.
            $table->unsignedTinyInteger('check');
            // As config madad.MM-07a lists them.
            $table->string('rule', 32);
            $table->unsignedBigInteger('times')->default(0);
            $table->unique(['week', 'language', 'check', 'rule']);
        });
        Schema::create('madad_check_marks', function (Blueprint $table): void {
            // No number of its own: it would say in which order they came.
            $table->char('mark', 64)->primary();
            $table->date('week')->index();
        });
        Schema::table('madad_calls', function (Blueprint $table): void {
            // One bit for each check: 1 for check 1, 2 for check 2, 4 for check 3 …
            $table->unsignedSmallInteger('checks_came')->default(0);
            $table->unsignedSmallInteger('checks_wrong')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            $table->dropColumn(['checks_came', 'checks_wrong']);
        });
        Schema::dropIfExists('madad_check_marks');
        Schema::dropIfExists('madad_quiet_numbers');
        Schema::dropIfExists('madad_check_numbers');
    }
};
