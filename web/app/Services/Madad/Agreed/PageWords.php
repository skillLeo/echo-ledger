<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;

/** The words for a page after a call, in all its languages: the shared table page_words.json. Read once per process. */
final class PageWords
{
    /** @var array<string, mixed>|null */
    private static ?array $table = null;

    /** @var array<string, Phrases> by language */
    private static array $never = [];

    /** @return array<string, mixed> */
    public static function table(): array
    {
        return self::$table ??= Book::table('page_words');
    }

    /**
     * What a text says that no page may say: whether it is binding, or a contract. That is a question for a lawyer, and each
     * country answers it in its own way. Every list is looked for in every text: an Arabic page can hold an English sentence.
     *
     * @return list<string> the phrases of the lists; empty: nothing
     */
    public static function forbidden(string $text): array
    {
        $found = [];
        foreach (array_filter(self::table()['never_on_a_page'], is_array(...)) as $lang => $phrases) {
            self::$never[$lang] ??= new Phrases(array_combine($phrases, $phrases), $lang, Book::data()['not_in']);
            $words = Text::tokens($text, $lang);
            foreach (array_keys($words) as $at) {
                $hit = self::$never[$lang]->at($words, $at) ?? ($lang === 'ar' ? self::$never[$lang]->at($words, $at, strip: true) : null);
                $found[] = $hit[0] ?? null;
            }
        }

        return array_values(array_unique(array_filter($found)));
    }
}
