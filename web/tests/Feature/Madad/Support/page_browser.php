<?php

declare(strict_types=1);

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/page_world.php';

/*
| A browser without a script, for the page after a call: it reads the forms of a page as they stand there and sends what a press on
| one of their buttons would send. A field, a button or a hidden value that is missing on the page is missing in the press too.
*/

function pageDocument(TestResponse $page): HTMLDocument
{
    return HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
}

/** The button [$name]=[$value] of [$page]. */
function pageButton(TestResponse $page, string $name, string $value): Element
{
    return pageDocument($page)->querySelector("button[name=\"{$name}\"][value=\"{$value}\"]") ?? throw new RuntimeException("There is no button {$name}={$value}.");
}

/** Whether somebody could press [$name]=[$value] there. */
function pageHas(TestResponse $page, string $name, string $value): bool
{
    return pageDocument($page)->querySelector("button[name=\"{$name}\"][value=\"{$value}\"]") !== null;
}

/**
 * Presses [$name]=[$value] on [$page], with [$typed] in its fields (by their name, a list for boxes).
 *
 * @param  array<string, string|list<string>>  $typed
 */
function pageTap(string $token, TestResponse $page, string $name, string $value, array $typed = [], array $cookies = []): TestResponse
{
    $button = pageButton($page, $name, $value);
    $document = $button->ownerDocument;
    $id = $button->getAttribute('form');
    $form = $id === null ? $button->closest('form') : $document->getElementById($id);
    expect($form)->not->toBeNull();
    $pairs = [];
    foreach ($document->querySelectorAll('input, textarea, select') as $field) {
        $of = $field->getAttribute('form');
        if (! $field->hasAttribute('name') || ($of === null ? $field->closest('form') !== $form : $of !== $form->id)) {
            continue;
        }
        $key = $field->getAttribute('name');
        $kind = $field->getAttribute('type') ?? 'text';
        if (array_key_exists($key, $typed)) {
            continue;
        }
        if (in_array($kind, ['radio', 'checkbox'], true) && ! $field->hasAttribute('checked')) {
            continue;
        }
        $pairs[] = [$key, match (strtolower($field->tagName)) {
            'textarea' => (string) $field->textContent,
            'select' => ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? '',
            default => $field->getAttribute('value') ?? '',
        }];
    }
    foreach ($typed as $key => $one) {
        expect($document->querySelector('[name="'.$key.'"]'))->not->toBeNull("There is no field {$key}.");
        foreach ((array) $one as $each) {
            $pairs[] = [$key, $each];
        }
    }
    $pairs[] = [$name, $value];
    parse_str(implode('&', array_map(static fn (array $pair): string => rawurlencode($pair[0]).'='.rawurlencode($pair[1]), $pairs)), $sent);
    $action = $button->getAttribute('formaction') ?? $form->getAttribute('action');
    if (strtolower((string) $form->getAttribute('method')) === 'get') {
        return pageGet($token, '?'.http_build_query($sent), $cookies);
    }

    return test()->call('POST', parse_url($action, PHP_URL_PATH).'?'.parse_url($action, PHP_URL_QUERY), $sent, $cookies);
}

/** What a person reads of [$answer] from top to bottom, without what is only drawn behind a sheet and without unseen signs. */
function pageText(TestResponse $answer): string
{
    $html = (string) preg_replace(['~<(style|script)\b.*?</\1>~s', '~<div class="behind".*?<!-- /behind -->~s'], '', (string) $answer->getContent());

    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5)));
}
