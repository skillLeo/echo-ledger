<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A page can show one number and give another one to the program that reads its text. The fact then waits for the person,
 * who sees both: the one that was read is its value, the ones only the page's other reader saw stand here (encrypted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_facts', fn (Blueprint $table) => $table->text('second')->nullable()->after('reader'));
    }

    public function down(): void
    {
        Schema::table('client_facts', fn (Blueprint $table) => $table->dropColumn('second'));
    }
};
