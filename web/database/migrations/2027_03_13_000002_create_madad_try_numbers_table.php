<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What people say about the answers to the sentences they try ("Good answer", "Correct it"), in weekly counts
 * (App\Services\Madad\TryNumbers). As in madad_check_numbers, nothing leads to a person, a workspace or a project, no word is
 * here, and no row says at what moment it was written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('madad_try_numbers', function (Blueprint $table): void {
            $table->id();
            // The week's Monday (UTC).
            $table->date('week');
            // 1 to 9, as docs/MADAD_CONTRACT.md numbers the cards; 0: the answer was that a call would show nothing.
            $table->unsignedTinyInteger('check');
            $table->unsignedBigInteger('good')->default(0);
            $table->unsignedBigInteger('wrong')->default(0);
            $table->unique(['week', 'check']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('madad_try_numbers');
    }
};
