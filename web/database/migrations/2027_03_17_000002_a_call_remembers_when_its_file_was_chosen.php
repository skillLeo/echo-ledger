<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the choice of the file that counts for a call was made, in milliseconds of the server's clock. A pick in the app that
 * is told again, because its answer was lost, is compared with it: the newer of the two counts. Empty for a choice that was
 * made before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('madad_calls', fn (Blueprint $table) => $table->unsignedBigInteger('file_chosen_ms')->nullable());
    }

    public function down(): void
    {
        Schema::table('madad_calls', fn (Blueprint $table) => $table->dropColumn('file_chosen_ms'));
    }
};
