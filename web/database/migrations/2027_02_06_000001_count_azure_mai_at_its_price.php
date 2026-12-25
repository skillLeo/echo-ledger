<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Azure MAI's transcription is counted at US$0.54 an hour (Microsoft's retail price) instead of 0.10, so the monthly
 * limit, AI stops at and the plans' minutes never count it at a fifth of what it costs. A price table saved from Admin ›
 * Server usage › Prices keeps every pair, so a server that saved it still holds the old 0.10: each Azure pair that holds
 * exactly 0.10 gets 0.54, and a price an admin chose stays as it is. Rollback puts 0.10 back only on the pairs this step
 * moved, while they still hold 0.54 (the marker table `azure_mai_price_raised` names them).
 */
return new class extends Migration
{
    private const MARKER = 'azure_mai_price_raised';

    private const OLD = 0.10;

    private const NEW = 0.54;

    private const USE_CASES = ['final_transcript', 'voice_note'];

    public function up(): void
    {
        $prices = $this->stored();
        if ($prices === null) {
            return;
        }
        $moved = [];
        foreach (self::USE_CASES as $useCase) {
            if ($this->holds($prices, $useCase, self::OLD)) {
                $prices['azure_mai'][$useCase] = self::NEW;
                $moved[] = $useCase;
            }
        }
        if ($moved === []) {
            return;
        }
        $this->store($prices);
        if (! Schema::hasTable(self::MARKER)) {
            Schema::create(self::MARKER, function (Blueprint $table): void {
                $table->string('use_case', 32)->primary();
            });
        }
        DB::table(self::MARKER)->insertOrIgnore(array_map(fn (string $useCase): array => ['use_case' => $useCase], $moved));
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::MARKER)) {
            return;
        }
        $prices = $this->stored();
        if ($prices !== null) {
            $changed = false;
            foreach (DB::table(self::MARKER)->pluck('use_case') as $useCase) {
                if ($this->holds($prices, (string) $useCase, self::NEW)) {
                    $prices['azure_mai'][(string) $useCase] = self::OLD;
                    $changed = true;
                }
            }
            if ($changed) {
                $this->store($prices);
            }
        }
        Schema::drop(self::MARKER);
    }

    /** @return array<string, mixed>|null the stored price table, or null when none is stored */
    private function stored(): ?array
    {
        $value = DB::table('settings')->where('key', 'budget.prices')->value('value');
        $decoded = $value === null ? null : json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $prices */
    private function holds(array $prices, string $useCase, float $price): bool
    {
        $value = is_array($prices['azure_mai'] ?? null) ? ($prices['azure_mai'][$useCase] ?? null) : null;

        return (is_int($value) || is_float($value)) && abs((float) $value - $price) < 0.000001;
    }

    /** @param array<string, mixed> $prices */
    private function store(array $prices): void
    {
        DB::table('settings')->where('key', 'budget.prices')->update(['value' => json_encode($prices), 'updated_at' => now()]);
    }
};
