<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/**
 * "We pay the delivery" is not أنتم تدفعون التوصيل. Only where one language says one of the two and the other language the other one: in Arabic
 * and Urdu the word itself is often left out, and "for you" beside a "we" is no other person who does it.
 */
final class WeOrYou
{
    private const WE = ['en' => "/\\b(?:we|we'll|we're)\\b/ui", 'ar' => '/(?<!\p{L})[وف]?(?:نحن|إحنا|احنا|علينا)(?!\p{L})/u', 'ur' => '/(?<!\p{L})ہم(?!\p{L})(?!\s+(?:کو|سے|پر|تک)(?!\p{L}))/u'];

    private const YOU = ['en' => "/\\b(?:you|you'll|you're)\\b/ui", 'ar' => '/(?<!\p{L})[وف]?(?:[أا]نتم?|[أا]نتو|عليكم|عليك)(?!\p{L})/u', 'ur' => '/(?<!\p{L})آپ(?!\p{L})(?!\s+(?:کو|سے|پر|تک|کا|کی|کے)(?!\p{L}))/u'];

    public static function differ(string $first, string $firstLang, string $second, string $secondLang): bool
    {
        [$one, $other] = [self::of($first, $firstLang), self::of($second, $secondLang)];

        return $one !== null && $other !== null && $one !== $other;
    }

    /** @return 'we'|'you'|null null: neither, or both */
    private static function of(string $text, string $lang): ?string
    {
        [$we, $you] = [preg_match(self::WE[$lang] ?? self::WE['en'], $text) === 1, preg_match(self::YOU[$lang] ?? self::YOU['en'], $text) === 1];

        return $we === $you ? null : ($we ? 'we' : 'you');
    }
}
