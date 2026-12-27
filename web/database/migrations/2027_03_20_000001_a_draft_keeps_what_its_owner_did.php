<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the owner of a page after a call did with it before it is sent: the days they tapped, the lines they changed, added or took
 * out, what they began to type. It stands beside the lines that were made from the call, so neither writes over the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_page_drafts', function (Blueprint $table): void {
            // Encrypted, by the ids of the lines (App\Services\Madad\Checking\OwnerWork).
            $table->longText('work')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_page_drafts', function (Blueprint $table): void {
            $table->dropColumn('work');
        });
    }
};
