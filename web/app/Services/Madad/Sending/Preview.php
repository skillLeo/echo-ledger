<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Services\Madad\Agreed\Page;
use App\Support\ServerNames;

/**
 * The card a chat app draws for the link of a page after a call. Whoever looks over a shoulder reads it, and a whole group does: it
 * holds the owner's first name and nothing of the page, in the language its owner chose for this person. The picture is one of three
 * that are the same for everybody (public/images).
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

        return [
            'title' => $name === null ? SendWords::say($language, 'preview_title_plain') : SendWords::say($language, 'preview_title', ['name' => $name]),
            'text' => SendWords::say($language, 'preview_text'),
            'image' => ServerNames::onMain(static fn (): string => asset("images/page-preview-{$language}.png")),
        ];
    }
}
