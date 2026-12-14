<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Formats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A storage add-on pack staff offer (STO-D, docs/PLAN_STORAGE.md §5, §6): extra storage on top of the plan, for a monthly
 * price and an optional yearly one, in whole units of `currency`. `plan_keys` names the plans that may buy it (null:
 * every plan that takes add-ons, Plan::$addons_allowed). Switched off, never deleted.
 *
 * @property int $id
 * @property string $name
 * @property int $bytes
 * @property int $price a month, in whole units of the currency
 * @property int|null $yearly_price a year, or null when it is sold by the month only
 * @property string $currency
 * @property list<string>|null $plan_keys
 * @property bool $active
 * @property int $sort_order
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class StorageAddon extends Model
{
    public const PERIODS = ['month', 'year'];

    protected $fillable = ['name', 'bytes', 'price', 'yearly_price', 'currency', 'plan_keys', 'active', 'sort_order', 'created_by'];

    /**
     * @param  Builder<StorageAddon>  $query
     * @return Builder<StorageAddon>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->where('active', true)->orderBy('sort_order')->orderBy('bytes')->orderBy('id');
    }

    /** @return HasMany<UserAddon, $this> what people bought of it */
    public function sold(): HasMany
    {
        return $this->hasMany(UserAddon::class);
    }

    /** Whether people on [$plan] may buy it (the plan's own switch is checked by the caller). */
    public function forPlan(Plan $plan): bool
    {
        return $this->plan_keys === null || $this->plan_keys === [] || in_array($plan->key, $this->plan_keys, true);
    }

    /** The price of [$period], or null when the pack has none for it. */
    public function priceFor(string $period): ?int
    {
        return $period === 'year' ? $this->yearly_price : $this->price;
    }

    /** "Rs 500", "$5": the amount with the currency's sign. */
    public static function money(int $amount, string $currency): string
    {
        $symbol = Plan::CURRENCIES[$currency] ?? $currency;

        return $currency === 'PKR' ? Formats::rupees($amount) : trim($symbol.' '.number_format($amount));
    }

    /** "Rs 500 a month" or "Rs 5,000 a year" (English, as the API answers; the console translates its own). */
    public function priceText(string $period = 'month'): ?string
    {
        $amount = $this->priceFor($period);

        return $amount === null ? null : self::money($amount, $this->currency).($period === 'year' ? ' a year' : ' a month');
    }

    /** "+5 GB". */
    public function size(): string
    {
        return '+'.Formats::bytes($this->bytes);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'price' => 'integer', 'yearly_price' => 'integer', 'plan_keys' => 'array', 'active' => 'boolean', 'sort_order' => 'integer'];
    }
}
