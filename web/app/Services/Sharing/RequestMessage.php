<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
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

    /**
     * The most elements a stored message may have, counted as a page's HTML is (storable()). Each view cleans a stored
     * message again (shown()), so this bounds what a view costs: at this many the worst case, nested as deep as it goes
     * or side by side, is cleaned again in well under a second, with room for a slower server. Cleaning at most doubles
     * the elements of a page's HTML (a paragraph's end tag), so any message a page may send fits, unless its tables are
     * odd (a body and a row made again for each cell).
     */
    public const MAX_STORED_ELEMENTS = 10_000;

    /** The most tags of any kind a stored message may have, as MAX_TAGS for a page's HTML. */
    public const MAX_STORED_TAGS = 2 * self::MAX_STORED_ELEMENTS;

    /** The elements that may carry `dir` (Urdu and Arabic read right to left in their own blocks). */
    private const WITH_DIR = ['p', 'h2', 'h3', 'li', 'blockquote', 'td', 'th'];

    /**
     * What has a side: numbers, columns, a bar. Each can hold parts with a `dir` of their own, which a browser's `auto`
     * looks past, so a list in Urdu had its numbers on the left. sided() reads their words instead.
     */
    private const SIDED = ['ul', 'ol', 'table', 'blockquote'];

    /** A letter of a script that reads right to left. */
    private const RIGHT_TO_LEFT = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}]/u';

    /** Removed with everything inside them; any other element not allowed goes and keeps its text. */
    private const DROPPED = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math', 'img',
        'picture', 'video', 'audio', 'canvas', 'form', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base'];

    /** How many levels in the readable copy sets out a nested list item at most (two spaces each). */
    private const MAX_INDENT = 4;

    /** Blocks the plain-text copy puts on lines of their own. */
    private const BLOCKS = ['p', 'h2', 'h3', 'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr'];

    /** Direction controls (embeddings, overrides, isolates) that make text read as something else; `dir` does their honest work. */
    private const BIDI_CONTROLS = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** The blocks a box of text may hold, which make it no paragraph itself (shape()). */
    private const SHAPE_BLOCKS = [...self::BOXES, ...self::BLOCKS, 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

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

        return $this->cleaned($html);
    }

    /**
     * Whether cleaned HTML may be stored (else `422 message_too_long`): no more bytes than a page may send, so cleaning
     * it again never cuts it short, and no more elements and tags than MAX_STORED_ELEMENTS and MAX_STORED_TAGS, so
     * each view of it (shown()) takes a bounded time.
     */
    public function storable(string $clean): bool
    {
        return strlen($clean) <= self::MAX_HTML_BYTES && substr_count($clean, '<') <= self::MAX_STORED_TAGS
            && preg_match_all(self::ELEMENT_TAGS, $clean) <= self::MAX_STORED_ELEMENTS;
    }

    /**
     * A stored message cleaned again as it is shown (the console, a ZIP's message.html), so nothing but the allow-list
     * ever reaches a page. Cleaning can make HTML larger than a page may send (end tags, a table's body), so it is held
     * to what a stored message may be (storable()), as it was when it was sent; anything larger is refused, never cut
     * short.
     */
    public function shown(string $stored): string
    {
        $readable = self::readable($stored);
        if (! $this->storable($readable)) {
            throw new \InvalidArgumentException('The stored message is too large to show.');
        }

        return $this->cleaned($readable);
    }

    private function cleaned(string $readable): string
    {
        // Character references are read by the sanitizer, so the direction controls go from its output as well.
        $clean = trim(self::spaced((string) preg_replace(self::BIDI_CONTROLS, '', $this->sanitizer()->sanitize($readable))));
        $has = static fn (array $elements): bool => preg_match('~<(?:'.implode('|', $elements).')[\s>]~', $clean) === 1;
        $shaped = $has(['a', ...self::BOXES, ...array_keys(self::HEADINGS)]);
        $sided = $has(self::SIDED) && preg_match(self::RIGHT_TO_LEFT, $clean) === 1;
        if (! $shaped && ! $sided) {
            return $clean;
        }

        // Only the sanitizer's own output is read again here: whole, closed elements.
        $body = self::body($clean);
        if ($shaped) {
            self::shape($body);
        }
        if ($sided) {
            /** @var \SplObjectStorage<Element, null> $begins the elements whose first letter reads right to left */
            $begins = new \SplObjectStorage;
            self::begins($body, $begins);
            self::sided($body, $begins);
        }

        return trim($body->innerHTML);
    }

    /**
     * Puts what has a side and begins with a letter that reads right to left into [$begins], each node looked at once.
     *
     * @param  \SplObjectStorage<Element, null>  $begins
     * @return bool|null whether the first letter in [$node] reads right to left; null when it has no letter
     */
    private static function begins(Node $node, \SplObjectStorage $begins): ?bool
    {
        if ($node instanceof Text) {
            return preg_match('/\p{L}/u', $node->data, $letter) === 1 ? preg_match(self::RIGHT_TO_LEFT, $letter[0]) === 1 : null;
        }
        $first = null;
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            $side = self::begins($child, $begins);
            $first ??= $side;
        }
        if ($first === true && $node instanceof Element && in_array(strtolower($node->localName), self::SIDED, true)) {
            $begins->attach($node);
        }

        return $first;
    }

    /**
     * `dir="rtl"` on every list, table and quote that begins right to left, and on all items, cells and lists in it,
     * whatever their own first word: else the number of "Homepage کا متن" hangs out of an Urdu list on the left. So has a
     * paragraph there with such a letter; one in English only keeps its own direction (its full stop stays at its end).
     *
     * @param  \SplObjectStorage<Element, null>  $begins
     */
    private static function sided(Element $in, \SplObjectStorage $begins, bool $right = false): void
    {
        for ($node = $in->firstElementChild; $node !== null; $node = $node->nextElementSibling) {
            $name = strtolower($node->localName);
            $here = $right || $begins->contains($node);
            if ($here && (in_array($name, [...self::SIDED, 'li', 'td', 'th'], true)
                || (in_array($name, ['p', 'h2', 'h3'], true) && preg_match(self::RIGHT_TO_LEFT, (string) $node->textContent) === 1))) {
                $node->setAttribute('dir', 'rtl');
            }
            self::sided($node, $begins, $here);
        }
    }

    /**
     * The editor's shapes: other heading levels become its two, a box of text (div, section …) a paragraph, or nothing
     * when it holds blocks itself, and a link that lost its address (anything but http, https or mailto) keeps its
     * words, not the link. Only renames and unwraps.
     */
    private static function shape(Element $body): Element
    {
        $shaped = [];
        self::shapeInto($body, $shaped);
        foreach ($shaped as $node) {
            $body->appendChild($node);
        }

        return $body;
    }

    /**
     * What is in [$parent], shaped, into [$into], in order; whether one of the nodes put there is a block. Built from the
     * deepest up, each node is taken out once and put into an element that is not in the document yet, so a message
     * nested thousands deep is shaped as fast as a flat one (moving a node within the document checks every element
     * it sits in).
     *
     * @param  list<Node>  $into
     */
    private static function shapeInto(Node $parent, array &$into): bool
    {
        $children = [];
        while ($parent->firstChild !== null) {
            $children[] = $parent->removeChild($parent->firstChild);
        }
        $holdsBlock = false;
        foreach ($children as $child) {
            if (! $child instanceof Element) {
                $into[] = $child;

                continue;
            }
            $inner = [];
            $innerBlock = self::shapeInto($child, $inner);
            $name = strtolower($child->localName);
            $to = match (true) {
                isset(self::HEADINGS[$name]) => self::HEADINGS[$name],
                in_array($name, self::BOXES, true) => $innerBlock ? null : 'p',
                $name === 'a' && ! $child->hasAttribute('href') => null,
                default => false,
            };
            if ($to === null) {
                // Unwrapped: what it held is the parent's now.
                array_push($into, ...$inner);
                $holdsBlock = $holdsBlock || $innerBlock;

                continue;
            }
            $element = $to === false ? $child : ($child->ownerDocument?->createElement($to) ?? $child);
            foreach ($inner as $node) {
                $element->appendChild($node);
            }
            $into[] = $element;
            $holdsBlock = $holdsBlock || in_array(strtolower($element->localName), self::SHAPE_BLOCKS, true);
        }

        return $holdsBlock;
    }

    /**
     * The cleaned message as plain text, in the lines the page's editor counts (message-core.js countedText): one per
     * paragraph and heading, a table row's cells on one line split by tabs (a cell's own lines by line breaks), lists
     * and quotes as the paragraphs in them. With $markers (the copy people read): `- ` or `1. ` before a list item's
     * first line, a nested item two spaces further in, a link's address after its words, and at most one blank line in
     * a row. Without them, exactly what length() counts.
     */
    public function plainText(string $clean, bool $markers = true): string
    {
        if (trim($clean) === '') {
            return '';
        }
        $lines = $this->lines(self::body($clean), $markers);
        // The editor leaves out empty paragraphs at the start and the end.
        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }
        while ($lines !== [] && $lines[count($lines) - 1] === '') {
            array_pop($lines);
        }
        $text = implode("\n", $lines);

        return $markers ? trim((string) preg_replace("/\n{3,}/", "\n\n", $text)) : $text;
    }

    /** The message's characters, as the page counts them: code points of its text, one for each line break. */
    public function length(string $clean): int
    {
        return mb_strlen($this->plainText($clean, false));
    }

    /**
     * The lines of what is in [$box], [$depth] list items in. Text and inline elements outside a paragraph make one, as
     * the editor reads them; white space between blocks makes none.
     *
     * @return list<string>
     */
    private function lines(Node $box, bool $markers, int $depth = 0): array
    {
        $lines = [];
        foreach ($this->parts($box, $markers) as [$text, $block]) {
            if ($block === null) {
                $lines[] = $text;
            } else {
                array_push($lines, ...$this->blockLines($block, $text, $markers, $depth));
            }
        }

        return $lines;
    }

    /**
     * What is in [$box], in order: a line of inline content (with no element), or a block element with its name.
     *
     * @return list<array{0: string, 1: ?Element}>
     */
    private function parts(Node $box, bool $markers): array
    {
        $parts = [];
        $inline = '';
        foreach ($box->childNodes as $child) {
            $name = $child instanceof Element ? strtolower($child->localName) : null;
            if (! $child instanceof Element || ! in_array($name, self::BLOCKS, true)) {
                $inline .= $this->inline($child, $markers);

                continue;
            }
            if (trim($inline) !== '') {
                $parts[] = [self::tidy($inline), null];
            }
            $inline = '';
            $parts[] = [(string) $name, $child];
        }
        if (trim($inline) !== '') {
            $parts[] = [self::tidy($inline), null];
        }

        return $parts;
    }

    /** @return list<string> */
    private function blockLines(Element $block, string $name, bool $markers, int $depth): array
    {
        if (in_array($name, ['p', 'h2', 'h3'], true)) {
            $text = '';
            foreach ($block->childNodes as $child) {
                $text .= $this->inline($child, $markers);
            }

            return [self::tidy($text)];
        }
        if ($name === 'tr') {
            $cells = [];
            for ($cell = $block->firstElementChild; $cell !== null; $cell = $cell->nextElementSibling) {
                if (in_array(strtolower($cell->localName), ['td', 'th'], true)) {
                    $cells[] = implode("\n", $this->lines($cell, $markers, $depth));
                }
            }

            return [implode("\t", $cells)];
        }
        if ($name !== 'li' || ! $markers) {
            return $this->lines($block, $markers, $name === 'li' ? $depth + 1 : $depth);
        }
        // A list item's own lines get its marker (the first) or line up under its words, each once, at its own depth;
        // a list or quote inside it brings its lines already set out a level further in.
        $list = $block->parentElement;
        $marker = $list !== null && strtolower($list->localName) === 'ol' ? self::position($block).'. ' : '- ';
        $pad = str_repeat('  ', min($depth, self::MAX_INDENT));
        $lines = [];
        foreach ($this->parts($block, $markers) as [$text, $child]) {
            if ($child !== null && ! in_array($text, ['p', 'h2', 'h3', 'tr'], true)) {
                array_push($lines, ...$this->blockLines($child, $text, $markers, $depth + 1));

                continue;
            }
            foreach ($child === null ? [$text] : $this->blockLines($child, $text, $markers, $depth) as $line) {
                $lines[] = $pad.($marker ?? '  ').$line;
                $marker = null;
            }
        }

        return $lines;
    }

    /** The text of an inline node: a run of white space as one space (as a browser shows it), a line break as one. */
    private function inline(Node $node, bool $markers): string
    {
        if ($node instanceof Text) {
            return (string) preg_replace('/[ \t\n\r\f]+/', ' ', $node->data);
        }
        if (! $node instanceof Element) {
            return '';
        }
        if (strtolower($node->localName) === 'br') {
            return "\n";
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->inline($child, $markers);
        }
        if ($markers && strtolower($node->localName) === 'a') {
            $href = (string) $node->getAttribute('href');
            $address = str_starts_with(strtolower($href), 'mailto:') ? substr($href, 7) : $href;
            if ($address !== '' && trim($text) !== $address) {
                $text .= ' ('.$address.')';
            }
        }

        return $text;
    }

    /** A line without the spaces HTML leaves around its words and line breaks (never more than the page counts). */
    private static function tidy(string $line): string
    {
        return implode("\n", array_map(static fn (string $part): string => trim((string) preg_replace('/ {2,}/', ' ', $part), ' '), explode("\n", $line)));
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

    /**
     * Each run of white space between tags as one space: what a browser shows and length() counts, so what is kept is
     * no larger than what was counted. No-break spaces are characters of the message and stay.
     */
    private static function spaced(string $clean): string
    {
        return preg_replace('/<[^>]*+>(*SKIP)(*FAIL)|[ \t\n\r\f]++/', ' ', $clean) ?? $clean;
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
