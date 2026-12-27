<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Support\ServerNames;

/**
 * The card a chat app draws for the link of a page after a call. Whoever looks over a shoulder reads it, and a whole group does: it
 * holds the owner's first name and nothing of the page, in the language its owner chose for this person. The picture is one of six,
 * three for a summary and three for an agreement to sign, that are the same for everybody (public/images).
 */
final class Preview
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    /** @return array{title: string, text: string, image: string} */
    public static function of(Page $page, ?string $language): array
    {
        $language = in_array($language, SendWords::LANGUAGES, true) ? $language : 'en';
        $name = FirstName::of(FirstName::onPage($page, $page->owner, $language));

        $word = static fn (string $key, array $with = []): string => SendWords::say($language, SendWords::of($page->kind, $key), $with);

        return [
            'title' => $name === null ? $word('preview_title_plain') : $word('preview_title', ['name' => $name]),
            'text' => $word('preview_text'),
            'image' => ServerNames::onMain(static fn (): string => asset(self::picture($page->kind, $language))),
        ];
    }

    /** Where the picture stands under public/. */
    public static function picture(Kind $kind, string $language): string
    {
        return 'images/page-preview-'.($kind === Kind::Agreement ? 'sign-' : '')."{$language}.png";
    }
}
