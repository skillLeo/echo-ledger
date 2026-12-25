<?php

declare(strict_types=1);

namespace App\Services\Assist;

/**
 * The model list of config/assist.php by exact name. A model's name may hold dots ("gemini-3.8-flash"), which config()
 * reads as steps into the list: asked for as `assist.models.<name>` such a model is not found, and costs nothing.
 */
final class AssistModels
{
    /** @return array<string, mixed>|null null for a model the list doesn't know */
    public static function spec(string $model): ?array
    {
        $spec = ((array) config('assist.models', []))[$model] ?? null;

        return is_array($spec) ? $spec : null;
    }
}
