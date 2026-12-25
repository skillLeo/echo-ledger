<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Columns that hold one of a fixed list of words (a status, a kind, a side). Rows written by jobs, not by a form, are
 * checked here: a word outside the list is refused instead of stored. Null stays allowed where the column allows it.
 */
trait HasFixedValues
{
    public static function bootHasFixedValues(): void
    {
        static::saving(function (Model $model): void {
            foreach (static::fixedValues() as $column => $values) {
                $value = $model->getAttribute($column);
                if ($value !== null && ! in_array($value, $values, true)) {
                    throw new LogicException(class_basename($model)." {$column} must be one of: ".implode(', ', $values).'.');
                }
            }
        });
    }

    /** @return array<string, list<string>> column => the words it may hold */
    abstract protected static function fixedValues(): array;
}
