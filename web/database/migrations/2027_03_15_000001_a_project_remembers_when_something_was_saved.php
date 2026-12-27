<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When something of what a project knows was saved or taken away last, in milliseconds of the server's clock: a rule that is
 * gone leaves no row that could tell. The relay asks for the pack of a call again when it is older than that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->unsignedBigInteger('facts_saved_ms')->nullable());
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('facts_saved_ms'));
    }
};
