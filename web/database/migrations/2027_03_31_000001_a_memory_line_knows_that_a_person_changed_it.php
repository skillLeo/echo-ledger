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
 * Nobody noted this for the lines that are there. Only a person's change or pin has ever saved one again, so a line that was
 * saved after it was made counts as changed: it stays rather than goes. A pinned one too, or the words a person gave it
 * would go once it is no longer pinned. Only adds, and a line's own times stay as they are; the way back takes away these two
 * columns and nothing else. Stopped while it fills, it goes on where it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('client_memory_items', 'edited_at')) {
            Schema::table('client_memory_items', fn (Blueprint $table) => $table->timestamp('edited_at')->nullable());
        }
        if (! Schema::hasColumn('client_memory_items', 'first_words_hash')) {
            Schema::table('client_memory_items', fn (Blueprint $table) => $table->char('first_words_hash', 64)->nullable());
        }
        DB::table('client_memory_items')->whereNull('edited_at')->whereColumn('updated_at', '>', 'created_at')
            ->select(['id'])->chunkById(500, function ($lines): void {
                DB::table('client_memory_items')->whereIn('id', $lines->pluck('id'))->update(['edited_at' => DB::raw('updated_at')]);
            });
    }

    public function down(): void
    {
        foreach (['edited_at', 'first_words_hash'] as $column) {
            if (Schema::hasColumn('client_memory_items', $column)) {
                Schema::table('client_memory_items', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
