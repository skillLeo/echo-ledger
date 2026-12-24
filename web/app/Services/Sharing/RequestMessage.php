<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Parser\NativeParser;
use Symfony\Component\HtmlSanitizer\Parser\ParserInterface;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * The message a sender writes on a request link's page (docs/API.md "Request messages", since 2.0.0-cc). The browser's
 * HTML is never trusted: clean() keeps only the allow-listed elements and attribute values, plainText() is the copy
 * Ask, AI notes, search, the bell and the email read, and length() counts a message as the page's counter does.
 */
final class RequestMessage implements AttributeSanitizerInterface
{
    /** The editor's six text colours, kept as `data-color`. */
    public const COLORS = ['gray', 'red', 'amber', 'green', 'blue', 'purple'];

    /** The editor's text sizes besides Normal, kept as `data-size`. */
    public const SIZES = ['small', 'large'];

    /** The most HTML a page may send for one message, in bytes. */
    public const MAX_HTML_BYTES = 1_000_000;

    /**
     * The most elements a message may have. Reading HTML takes longer the deeper it nests, and nesting is never deeper
     * than the elements there are: at this many the worst case is under a second.
     */
    public const MAX_ELEMENTS = 5000;

    /**
     * What makes an element: a start tag, and the two end tags HTML reads as one when nothing is open for them (a stray
     * `</p>` makes an empty paragraph, `</br>` a line break).
     */
    private const ELEMENT_TAGS = '~<[a-z]|</(?:p|br)[\s/>]~i';

    /**
     * The most tags of any kind: an element has two at most, and comments and other markup that make no element would
     * otherwise still give the reader a node each.
     */
    public const MAX_TAGS = 2 * self::MAX_ELEMENTS;

    /** The elements that may carry `dir` (Urdu and Arabic read right to left in their own blocks). */
    private const WITH_DIR = ['p', 'h2', 'h3', 'li', 'blockquote', 'td', 'th'];

    /** Removed with everything inside them; any other element not allowed goes and keeps its text. */
    private const DROPPED = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math', 'img',
        'picture', 'video', 'audio', 'canvas', 'form', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base'];

    /** Blocks the plain-text copy puts on lines of their own. */
    private const BLOCKS = ['p', 'h2', 'h3', 'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr'];

    /** Direction controls (embeddings, overrides, isolates) that make text read as something else; `dir` does their honest work. */
    private const BIDI_CONTROLS = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** Other heading levels, made the editor's two after the sanitizer has read them. */
    private const HEADINGS = ['h1' => 'h2', 'h4' => 'h3', 'h5' => 'h3', 'h6' => 'h3'];

    /** Boxes of text from pasted pages: a paragraph, or nothing when they hold blocks themselves. */
    private const BOXES = ['div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'address', 'figure', 'figcaption', 'pre', 'dl', 'dt', 'dd'];

    private ?HtmlSanitizer $sanitizer = null;

    /** Whether the page's HTML is small enough to be read at all (else `422 message_too_long`). */
    public function fits(string $html): bool
    {
        return strlen($html) <= self::MAX_HTML_BYTES && self::countsFit(self::readable($html));
    }

    /** The message as it is stored and shown: only the allow-listed elements, attributes and values. */
    public function clean(string $html): string
    {
        // Counted on what the parser reads: a direction control taken out could otherwise turn "<" and a letter into a tag.
        if (strlen($html) > self::MAX_HTML_BYTES || ! self::countsFit($html = self::readable($html))) {
            throw new \InvalidArgumentException('The message is too large to read.');
        }
        // Character references are read by the sanitizer, so the direction controls go from its output as well.
        $clean = trim((string) preg_replace(self::BIDI_CONTROLS, '', $this->sanitizer()->sanitize($html)));
        $boxes = implode('|', [...self::BOXES, ...array_keys(self::HEADINGS)]);
        if ($clean === '' || preg_match('~<(?:a|'.$boxes.')[\s>]~', $clean) !== 1) {
            return $clean;
        }

        // Only the sanitizer's own output is read again here: whole, closed elements.
        return trim(self::shape(self::body($clean))->innerHTML);
    }

    /**
     * The editor's shapes: other heading levels become its two, a box of text (div, section …) a paragraph, or nothing
     * when it holds blocks itself, and a link that lost its address (anything but http, https or mailto) keeps its
     * words, not the link. Only renames and unwraps.
     */
    private static function shape(Element $body): Element
    {
        $blocks = [...self::BOXES, ...self::BLOCKS, 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
        // The deepest first, so a box is looked at once its own boxes are paragraphs.
        foreach (array_reverse(iterator_to_array($body->getElementsByTagName('*'))) as $element) {
            $name = strtolower($element->localName);
            $to = match (true) {
                isset(self::HEADINGS[$name]) => self::HEADINGS[$name],
                in_array($name, self::BOXES, true) => self::holds($element, $blocks) ? null : 'p',
                $name === 'a' && ! $element->hasAttribute('href') => null,
                default => false,
            };
            if ($to === false) {
                continue;
            }
            $replacement = $to === null ? null : $element->ownerDocument?->createElement($to);
            while ($element->firstChild !== null) {
                $replacement !== null ? $replacement->appendChild($element->firstChild) : $element->parentNode?->insertBefore($element->firstChild, $element);
            }
            $replacement !== null ? $element->replaceWith($replacement) : $element->remove();
        }

        return $body;
    }

    /** @param  list<string>  $blocks */
    private static function holds(Element $box, array $blocks): bool
    {
        for ($child = $box->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if (in_array(strtolower($child->localName), $blocks, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cleaned message as plain text: a line per paragraph, heading, list item and table row (cells split by a tab),
     * `- ` or `1. ` before list items and a link's address after its words. Without $markers, those two are left out:
     * what length() counts.
     */
    public function plainText(string $clean, bool $markers = true): string
    {
        if (trim($clean) === '') {
            return '';
        }
        $lines = [''];
        $this->walk(self::body($clean), $lines, $markers);
        $text = implode("\n", array_map(static fn (string $line): string => trim((string) preg_replace('/[ \t]+$/', '', $line), ' '), $lines));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** The message's characters, as the page counts them: code points of its text, one for each line break. */
    public function length(string $clean): int
    {
        return mb_strlen($this->plainText($clean, false));
    }

    /** @param  array<int, string>  $lines */
    private function walk(Node $node, array &$lines, bool $markers): void
    {
        foreach ($node->childNodes as $child) {
            if (! $child instanceof Element) {
                // The page's spaces as a browser shows them: a run of white space is one space.
                $lines[count($lines) - 1] .= (string) preg_replace('/[ \t\n\r\f]+/', ' ', (string) $child->textContent);

                continue;
            }
            $name = strtolower($child->localName);
            if ($name === 'br') {
                $lines[] = '';

                continue;
            }
            if (in_array($name, self::BLOCKS, true)) {
                self::newLine($lines);
            }
            if ($name === 'li' && $markers) {
                $list = $child->parentElement;
                $lines[count($lines) - 1] .= $list !== null && strtolower($list->localName) === 'ol'
                    ? (self::position($child).'. ') : '- ';
            }
            if (in_array($name, ['td', 'th'], true) && $child->previousElementSibling !== null) {
                $lines[count($lines) - 1] .= "\t";
            }
            $this->walk($child, $lines, $markers);
            if ($name === 'a' && $markers) {
                $href = (string) $child->getAttribute('href');
                $address = str_starts_with(strtolower($href), 'mailto:') ? substr($href, 7) : $href;
                if ($address !== '' && trim((string) $child->textContent) !== $address) {
                    $lines[count($lines) - 1] .= ' ('.$address.')';
                }
            }
            if (in_array($name, self::BLOCKS, true)) {
                // An empty paragraph is the blank line the sender left.
                if ($name === 'p' && trim((string) $child->textContent) === '' && $child->getElementsByTagName('br')->length === 0) {
                    $lines[] = '';
                } else {
                    self::newLine($lines);
                }
            }
        }
    }

    /** @param  array<int, string>  $lines */
    private static function newLine(array &$lines): void
    {
        if (trim($lines[count($lines) - 1]) !== '') {
            $lines[] = '';
        }
    }

    private static function position(Element $item): int
    {
        $n = 1;
        for ($sibling = $item->previousElementSibling; $sibling !== null; $sibling = $sibling->previousElementSibling) {
            $n++;
        }

        return $n;
    }

    /** The body of a document made of already cleaned HTML. */
    private static function body(string $clean): Element
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$clean.'</body></html>', LIBXML_NOERROR, 'UTF-8');

        return $document->body ?? throw new \RuntimeException('No body.');
    }

    /** The HTML as the parser gets it: valid UTF-8, without direction controls. */
    private static function readable(string $html): string
    {
        return (string) preg_replace(self::BIDI_CONTROLS, '', mb_scrub($html, 'UTF-8'));
    }

    private static function countsFit(string $readable): bool
    {
        return substr_count($readable, '<') <= self::MAX_TAGS && preg_match_all(self::ELEMENT_TAGS, $readable) <= self::MAX_ELEMENTS;
    }

    /**
     * The sanitizer's parser, without its warnings: it reports each mistake in the HTML as one (a stray end tag, an
     * unclosed element), and a message can hold thousands, each of which would otherwise go through the error handlers.
     */
    private static function quietParser(): ParserInterface
    {
        return new class implements ParserInterface
        {
            private NativeParser $parser;

            public function __construct()
            {
                $this->parser = new NativeParser;
            }

            public function parse(string $html, string $context = 'body'): ?Node
            {
                set_error_handler(static fn (): bool => true, E_WARNING);
                try {
                    return $this->parser->parse($html, $context);
                } finally {
                    restore_error_handler();
                }
            }
        };
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer instanceof HtmlSanitizer) {
            return $this->sanitizer;
        }
        $config = (new HtmlSanitizerConfig)
            ->defaultAction(HtmlSanitizerAction::Block)
            ->withMaxInputLength(self::MAX_HTML_BYTES)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->allowElement('a', ['href'])
            ->forceAttribute('a', 'rel', 'noopener nofollow')
            ->forceAttribute('a', 'target', '_blank')
            ->allowElement('span', ['data-size', 'data-color'])
            ->withAttributeSanitizer($this);
        foreach (['br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'table', 'thead', 'tbody', 'tr', ...self::BOXES, ...array_keys(self::HEADINGS)] as $element) {
            $config = $config->allowElement($element);
        }
        foreach (self::WITH_DIR as $element) {
            $config = $config->allowElement($element, in_array($element, ['td', 'th'], true) ? ['dir', 'colspan', 'rowspan'] : ['dir']);
        }
        foreach (self::DROPPED as $element) {
            $config = $config->dropElement($element);
        }

        return $this->sanitizer = new HtmlSanitizer($config, self::quietParser());
    }

    // ---- The allowed attribute values (AttributeSanitizerInterface) -----------------------------------------------

    public function getSupportedElements(): ?array
    {
        return null;
    }

    /** @return list<string> */
    public function getSupportedAttributes(): array
    {
        return ['data-size', 'data-color', 'dir', 'colspan', 'rowspan'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        $value = strtolower(trim($value));

        return match ($attribute) {
            'data-size' => in_array($value, self::SIZES, true) ? $value : null,
            'data-color' => in_array($value, self::COLORS, true) ? $value : null,
            'dir' => in_array($value, ['auto', 'ltr', 'rtl'], true) ? $value : null,
            'colspan', 'rowspan' => preg_match('/^(?:[1-9]|1\d|20)$/', $value) === 1 ? $value : null,
            default => null,
        };
    }
}
