<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a person last changed the words of a line of a project's memory: it stays when the notes of its call are written
 * again, as a pinned one does (App\Models\ClientMemoryItem::reword). The words it had before are kept as a fingerprint only.
 *
 * Nobody noted this for the lines that are there. Only a person's change or pin has ever saved one again, so a line that is
 * not pinned and was saved after it was made counts as changed: it stays rather than goes. Only adds, and a line's own
 * times stay as they are; the way back takes away these two columns and nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_memory_items', function (Blueprint $table): void {
            $table->timestamp('edited_at')->nullable();
            $table->char('first_words_hash', 64)->nullable();
        });
        DB::table('client_memory_items')->where('pinned', false)->whereNull('edited_at')->whereColumn('updated_at', '>', 'created_at')
            ->select(['id'])->chunkById(500, function ($lines): void {
                DB::table('client_memory_items')->whereIn('id', $lines->pluck('id'))->update(['edited_at' => DB::raw('updated_at')]);
            });
    }

    public function down(): void
    {
        Schema::table('client_memory_items', function (Blueprint $table): void {
            $table->dropColumn(['edited_at', 'first_words_hash']);
        });
    }
};
