<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * STO-A: Trash keeps items 7 days (168 hours) instead of 48. A server that stored the old default, exactly 48, gets 168;
 * any other value an admin chose stays as it is. Rollback puts 48 back only where this step wrote 168: it leaves the
 * marker table `trash_keep_hours_raised` when it does, so an admin's own 168 is never touched.
 */
return new class extends Migration
{
    private const MARKER = 'trash_keep_hours_raised';

    public function up(): void
    {
        if ($this->stored() !== 48) {
            return;
        }
        DB::table('settings')->where('key', 'trash.keep_hours')->update(['value' => json_encode(168), 'updated_at' => now()]);
        if (! Schema::hasTable(self::MARKER)) {
            Schema::create(self::MARKER, function (Blueprint $table): void {
                $table->id();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::MARKER)) {
            return;
        }
        if ($this->stored() === 168) {
            DB::table('settings')->where('key', 'trash.keep_hours')->update(['value' => json_encode(48), 'updated_at' => now()]);
        }
        Schema::drop(self::MARKER);
    }

    /** The stored trash.keep_hours when it is a whole number of hours, else null (none stored, or another value). */
    private function stored(): ?int
    {
        $value = DB::table('settings')->where('key', 'trash.keep_hours')->value('value');
        $decoded = $value === null ? null : json_decode((string) $value, true);

        return is_int($decoded) || (is_string($decoded) && ctype_digit($decoded)) ? (int) $decoded : null;
    }
};
