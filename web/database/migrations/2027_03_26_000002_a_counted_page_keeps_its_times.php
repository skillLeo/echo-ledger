<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a counted page was sent, opened and answered the first time, for the numbers in Admin (App\Services\Madad\PageNumbers). Times
 * only: nothing of the page, and nobody's name. Only adds.
 */
return new class extends Migration
{
    private const TIMES = ['sent_at', 'opened_at', 'yes_at', 'changes_at', 'no_at'];

    public function up(): void
    {
        Schema::table('madad_pages_made', function (Blueprint $table): void {
            foreach (self::TIMES as $time) {
                $table->timestamp($time)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('madad_pages_made', function (Blueprint $table): void {
            $table->dropColumn(self::TIMES);
        });
    }
};
