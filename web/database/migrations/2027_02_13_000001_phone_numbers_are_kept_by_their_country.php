<?php

declare(strict_types=1);

use App\Services\Callers\CallerMatcher;
use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A contact's number was found by its last 10 digits, whatever the country. Numbers in the Gulf have 8 or 9, so
 * "+966 50 123 4567" and "050 123 4567" had different ones and a call was not filed by its number. The digits are worked
 * out again from the number as it was typed (`phone`, a rule's `value`), which nothing here changes; so is what is taken
 * away on the way back.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->again(CallerMatcher::digits(...), fn (string $typed): ?string => PhoneNumber::read($typed)?->written());
    }

    public function down(): void
    {
        $lastTen = function (string $typed): ?string {
            $digits = (string) preg_replace('/\D+/', '', $typed);

            return strlen($digits) >= 6 ? substr($digits, -10) : null;
        };
        $this->again($lastTen, $lastTen);
    }

    /**
     * @param  Closure(string): (string|null)  $contact  what a contact's number is found by
     * @param  Closure(string): (string|null)  $rule  what a rule's number is compared by
     */
    private function again(Closure $contact, Closure $rule): void
    {
        DB::table('client_contacts')->select(['id', 'phone', 'phone_digits'])->whereNotNull('phone')->chunkById(500, function ($rows) use ($contact): void {
            foreach ($rows as $row) {
                $digits = $contact($row->phone);
                if ($digits !== $row->phone_digits) {
                    DB::table('client_contacts')->where('id', $row->id)->update(['phone_digits' => $digits]);
                }
            }
        });
        DB::table('filing_rules')->select(['id', 'workspace_id', 'user_id', 'value', 'match_value'])->where('kind', 'contact')->where('match_value', 'like', 'phone:%')
            ->chunkById(500, function ($rows) use ($rule): void {
                foreach ($rows as $row) {
                    $digits = $rule($row->value);
                    $match = 'phone:'.$digits;
                    // One number is one rule of a person. Where two become the same, the later one stays as it is: its
                    // contact still files the calls, and the person can remove it.
                    $taken = DB::table('filing_rules')->where(['workspace_id' => $row->workspace_id, 'user_id' => $row->user_id, 'kind' => 'contact', 'match_value' => $match])->exists();
                    if ($digits !== null && $match !== $row->match_value && ! $taken) {
                        DB::table('filing_rules')->where('id', $row->id)->update(['match_value' => $match]);
                    }
                }
            });
    }
};
