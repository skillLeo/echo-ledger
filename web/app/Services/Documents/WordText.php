<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Generator;
use UnexpectedValueException;
use XMLReader;
use ZipArchive;

/**
 * The lines of a Word file (.docx) as a person sees them on the page. A file can hold more words than its page shows:
 * hidden, struck out or deleted ones, white ones, tiny ones. Those are left out. And a page can show other words than the
 * file holds: a field that is worked out anew, a picture on top, letters of a font that draws other signs. Then the line
 * is not `sure`, and so is every line with something in it this class does not know: a person looks before a value counts.
 *
 * (DocumentText::docxText gives all words of a file, for a person's own notes; use this one where a number becomes a fact.)
 */
final class WordText
{
    /** What one part may unpack to, all parts together, all words, and the lines of one file. */
    private const PART_BYTES = DocumentText::MAX_WORD_BODY_BYTES;

    private const ALL_BYTES = 40 * 1024 * 1024;

    private const WORDS_BYTES = 8 * 1024 * 1024;

    private const LINES = 100_000;

    private const NAME_BYTES = 1024;

    /** What reading one file may take of PHP's memory, and how long. */
    private const MEMORY = 96 * 1024 * 1024;

    private const SECONDS = 8.0;

    /** Styles that build on each other, and columns of a table: Word allows no more. */
    private const DEEP = 50;

    private const COLUMNS = 63;

    /** Smaller letters (in points) are not for a person to read, nor ones this narrow (in percent) or this close (in points). */
    private const TINY = 3.0;

    private const NARROW = 33.0;

    private const CLOSE = -1.0;

    /** Lines lower than this share of their letters cut them off. */
    private const LOW = 0.7;

    /** Words this far (in points) out of their place, to the left or to the right, may be off the paper. */
    private const LEFT = -72.0;

    private const RIGHT = 500.0;

    /** A page this narrow or this low (in points) shows its words to nobody. */
    private const STAMP = 144.0;

    /** A difference in red, green or blue (of 255) that an eye sees, and the contrast (1 to 21) that is easy to read. */
    private const CONTRAST = 20;

    private const EASY = 1.5;

    /** What becomes of a piece of text: not on the page, on it for nobody's eye, perhaps to be seen, to be seen. */
    private const OUT = 0;

    private const GONE = 1;

    private const DOUBT = 2;

    private const SEEN = 3;

    private const WHITE = [255.0, 255.0, 255.0];

    /** The languages of the parts (the usual form and the strict one), each with the short name used here. */
    private const OWN = [
        'http://schemas.openxmlformats.org/wordprocessingml/2006/main' => '', 'http://purl.oclc.org/ooxml/wordprocessingml/main' => '',
        'http://schemas.openxmlformats.org/markup-compatibility/2006' => 'mc:', 'http://schemas.openxmlformats.org/package/2006/relationships' => 'rel:',
        'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing' => 'wp:', 'http://purl.oclc.org/ooxml/drawingml/wordprocessingDrawing' => 'wp:',
        'http://schemas.openxmlformats.org/drawingml/2006/main' => 'a:', 'http://purl.oclc.org/ooxml/drawingml/main' => 'a:',
        'urn:schemas-microsoft-com:vml' => 'v:', 'urn:schemas-microsoft-com:office:word' => 'w10:',
        'http://schemas.microsoft.com/office/word/2010/wordml' => 'w14:', 'http://schemas.microsoft.com/office/word/2012/wordml' => 'w15:',
    ];

    private const TWO_WAYS = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** Elements that only hold others. */
    private const THROUGH = ['body', 'hyperlink', 'ins', 'moveTo', 'smartTag', 'customXml', 'sdtContent'];

    /** Elements that show nothing, or nothing a line needs: marks, notes at the foot of a page, words that were taken out. */
    private const NOTHING = [
        'del', 'moveFrom', 'delText', 'delInstrText', 'bookmarkStart', 'bookmarkEnd', 'proofErr', 'permStart', 'permEnd', 'lastRenderedPageBreak', 'softHyphen',
        'commentRangeStart', 'commentRangeEnd', 'commentReference', 'annotationRef', 'footnoteReference', 'endnoteReference', 'footnoteRef', 'endnoteRef',
        'moveFromRangeStart', 'moveFromRangeEnd', 'moveToRangeStart', 'moveToRangeEnd', 'customXmlInsRangeStart', 'customXmlInsRangeEnd', 'customXmlDelRangeStart',
        'customXmlDelRangeEnd', 'customXmlMoveFromRangeStart', 'customXmlMoveFromRangeEnd', 'customXmlMoveToRangeStart', 'customXmlMoveToRangeEnd',
        'tblGrid', 'smartTagPr', 'customXmlPr', 'sdtEndPr',
    ];

    /** What this class knows about the look of letters (`sz-cs` is TextEdit's, and nothing to Word). Anything else, and they may look different. */
    private const LETTERS = [
        'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike', 'outline', 'shadow', 'emboss', 'imprint', 'noProof', 'snapToGrid',
        'vanish', 'webHidden', 'specVanish', 'color', 'spacing', 'w', 'kern', 'position', 'sz', 'szCs', 'sz-cs', 'highlight', 'u', 'effect', 'bdr', 'shd', 'vertAlign',
        'rtl', 'cs', 'em', 'lang', 'ins', 'del', 'moveFrom', 'moveTo', 'w14:textFill', 'w14:ligatures', 'w14:numForm', 'w14:numSpacing', 'w14:stylisticSets', 'w14:cntxtAlts',
    ];

    /** The same for paragraphs. */
    private const PARAGRAPH = [
        'pStyle', 'keepNext', 'keepLines', 'pageBreakBefore', 'framePr', 'widowControl', 'numPr', 'suppressLineNumbers', 'pBdr', 'shd', 'tabs', 'suppressAutoHyphens', 'kinsoku',
        'wordWrap', 'overflowPunct', 'topLinePunct', 'autoSpaceDE', 'autoSpaceDN', 'bidi', 'adjustRightInd', 'snapToGrid', 'spacing', 'ind', 'contextualSpacing', 'mirrorIndents',
        'suppressOverlap', 'jc', 'textDirection', 'textAlignment', 'textboxTightWrap', 'outlineLvl', 'divId', 'cnfStyle', 'w15:collapsed',
    ];

    /** And for lists: what a list may hold, and what one of its levels may. */
    private const LISTS = ['numPicBullet', 'abstractNum', 'num', 'numIdMacAtCleanup', 'nsid', 'multiLevelType', 'tmpl', 'name', 'styleLink', 'numStyleLink', 'lvl', 'abstractNumId', 'lvlOverride', 'startOverride'];

    private const LEVEL = ['start', 'numFmt', 'lvlRestart', 'pStyle', 'isLgl', 'suff', 'lvlText', 'lvlJc', 'pPr', 'rPr'];

    /** Signs before a paragraph that say nothing, alone; and those of a font of signs, by their place in it. */
    private const DOTS = ['', 'o', '*', '-', '–', '—', '•', '·', '∙', '●', '○', '◦', '■', '□', '▪', '▫', '◆', '◇', '❖', '➢', '➤', '►', '▶', '▸', '‣', '⁃', '→', '✓', '✔'];

    private const SIGN_DOTS = [
        'symbol' => [0x2D, 0xA8, 0xAE, 0xB7],
        'wingdings' => [0x6C, 0x6E, 0x6F, 0x70, 0x71, 0x72, 0x73, 0x74, 0x75, 0x76, 0x77, 0x9F, 0xA7, 0xA8, 0xD8, 0xE0, 0xE8, 0xF0, 0xFC],
    ];

    /** How a list may count, "1.", "(a)" or "1.2.3", and how far: "5000." would be read with the words. */
    private const COUNTS = ['decimal', 'decimalZero', 'lowerLetter', 'upperLetter', 'lowerRoman', 'upperRoman', 'arabicAlpha', 'arabicAbjad', 'none'];

    private const COUNTED = '/^[(\[]?%[1-9](?:[.\-–\/]%[1-9])*[.:)\]]{0,2} ?$/u';

    private const FIRST = 100;

    /** Fields that show what stands in the file. Word works out the others anew each time it opens one (a date, a page). */
    private const STAYS = ['HYPERLINK', 'FORMTEXT', 'MERGEFIELD', 'REF', 'PAGEREF', 'NOTEREF', 'TOC', 'SEQ', '='];

    /** Fonts that draw signs in the place of letters and digits. */
    private const SIGNS = ['symbol', 'wingdings', 'wingdings 2', 'wingdings 3', 'webdings', 'zapf dingbats', 'zapfdingbats', 'marlett', 'mt extra', 'bookshelf symbol 7'];

    private const HIGHLIGHTS = [
        'black' => '000000', 'blue' => '0000FF', 'cyan' => '00FFFF', 'green' => '00FF00', 'magenta' => 'FF00FF', 'red' => 'FF0000', 'yellow' => 'FFFF00', 'white' => 'FFFFFF',
        'darkBlue' => '000080', 'darkCyan' => '008080', 'darkGreen' => '008000', 'darkMagenta' => '800080', 'darkRed' => '800000', 'darkYellow' => '808000', 'darkGray' => '808080',
        'lightGray' => 'C0C0C0',
    ];

    /** The names a colour of the theme goes by, in the letters' look and in newer ones. */
    private const THEME = [
        'background1' => 'lt1', 'light1' => 'lt1', 'bg1' => 'lt1', 'text1' => 'dk1', 'dark1' => 'dk1', 'tx1' => 'dk1', 'background2' => 'lt2', 'light2' => 'lt2', 'bg2' => 'lt2',
        'text2' => 'dk2', 'dark2' => 'dk2', 'tx2' => 'dk2', 'hyperlink' => 'hlink', 'followedHyperlink' => 'folHlink', 'lt1' => 'lt1', 'dk1' => 'dk1', 'lt2' => 'lt2', 'dk2' => 'dk2',
        'hlink' => 'hlink', 'folHlink' => 'folHlink', 'accent1' => 'accent1', 'accent2' => 'accent2', 'accent3' => 'accent3', 'accent4' => 'accent4', 'accent5' => 'accent5', 'accent6' => 'accent6',
    ];

    /** Which name stands for which colour, unless a file changes them round. */
    private const MAPPED = [
        'bg1' => 'light1', 't1' => 'dark1', 'bg2' => 'light2', 't2' => 'dark2', 'accent1' => 'accent1', 'accent2' => 'accent2', 'accent3' => 'accent3', 'accent4' => 'accent4',
        'accent5' => 'accent5', 'accent6' => 'accent6', 'hyperlink' => 'hyperlink', 'followedHyperlink' => 'followedHyperlink',
    ];

    /** The parts of a table a style can give a look of their own; a later one goes over an earlier one. */
    private const BLOCKS = ['wholeTable', 'band1Vert', 'band2Vert', 'band1Horz', 'band2Horz', 'firstCol', 'lastCol', 'firstRow', 'lastRow', 'neCell', 'nwCell', 'seCell', 'swCell'];

    private const PLAIN = ['on' => null, 'run' => [], 'par' => [], 'blocks' => []];

    private ZipArchive $zip;

    private float $end;

    private int $memory;

    private int $bytes = 0;

    private int $words = 0;

    private int $count = 0;

    /** Whether anything in this file can be taken as it stands. */
    private bool $sure = true;

    /** @var list<WordLine> */
    private array $lines = [];

    /** @var array<string, array{float, float, float}> */
    private array $theme = [];

    /** @var array<string, true> fonts of this file that draw signs, by their names in small letters */
    private array $signs = [];

    /** @var array<string, array<string, array{on: string|null, run: array<string, array<string, string>>, par: array<string, array<string, string>>, blocks: array<string, array{run: array<string, array<string, string>>, shd: array<string, string>|null}>}>> by kind and name */
    private array $styles = [];

    /** @var array<string, string> the style of a kind that counts when none is named */
    private array $usual = [];

    /** @var array{run: array<string, array<string, string>>, par: array<string, array<string, string>>} */
    private array $defaults = ['run' => [], 'par' => []];

    /** Word asks to work out all fields when it opens the file. */
    private bool $worksOut = false;

    private bool $showsBackground = false;

    /** Whether the numbers and dots Word puts before a paragraph are only that, and cannot be read with its words. */
    private bool $plainNumbers = true;

    /** @var array{text: string, sure: bool, raised: bool}|null the paragraph that is being read */
    private ?array $line = null;

    /** @var array{run: array<string, array<string, string>>, paper: array{}|array{float, float, float}|null, low: float|null, framed: bool} what its style and its place give its letters */
    private array $par = ['run' => [], 'paper' => null, 'low' => null, 'framed' => false];

    /** The words of a page make room for a frame and a table that float in them; for those of a header they do not. */
    private bool $isEdge = false;

    /** How many tables of this file float. */
    private int $floating = 0;

    /** The mark at the end of the last paragraph is not to be seen: the next one goes on in the same line. */
    private bool $joined = false;

    private int $tables = 0;

    /** @var array{id: int, sure: bool, told: bool}|null `told`: its style has been looked at */
    private ?array $table = null;

    /** @var array{cells: list<string>, sure: bool, out: bool}|null */
    private ?array $row = null;

    /** @var array{text: string, sure: bool, span: int, under: bool}|null */
    private ?array $cell = null;

    /** @var array{papers: list<array{}|array{float, float, float}>, inks: list<array{}|array{float, float, float}>, paper: array{}|array{float, float, float}|null} the colours that can lie under a word, those its table can give its letters, and its cell's own */
    private array $around = ['papers' => [self::WHITE], 'inks' => [], 'paper' => null];

    /** @var list<array{code: string, shows: bool, stays: bool}> the fields around the present place */
    private array $fields = [];

    /** How many things around the present place make it one that nobody can be sure of. */
    private int $odd = 0;

    private function __construct() {}

    public static function read(string $bytes, float $seconds = self::SECONDS): WordFile
    {
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            // One kind of box for two things: a file from before 2007, and a new one that is locked.
            return new WordFile(str_contains($bytes, (string) mb_convert_encoding('EncryptedPackage', 'UTF-16LE')) ? PopplerTool::PASSWORD : SheetText::OLD);
        }
        $path = str_starts_with($bytes, "PK\x03\x04") ? tempnam(sys_get_temp_dir(), 'el-docx-') : false;
        if ($path === false) {
            return new WordFile(PopplerTool::BROKEN);
        }
        $errors = libxml_use_internal_errors(true);
        $reader = new self;
        $reader->zip = new ZipArchive;
        $reader->end = microtime(true) + $seconds;
        $reader->memory = memory_get_usage() + self::MEMORY;
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes) || $reader->zip->open($path, ZipArchive::RDONLY) !== true) {
                return new WordFile(PopplerTool::BROKEN);
            }
            // Open, it stays readable without its name: so nothing that stops PHP can leave the customer's file behind.
            unlink($path);
            try {
                return new WordFile(PopplerTool::OK, $reader->lines());
            } finally {
                $reader->zip->close();
            }
        } catch (UnexpectedValueException $stopped) {
            return new WordFile($stopped->getMessage());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    /** @return list<WordLine> */
    private function lines(): array
    {
        $body = self::only($this->links('_rels/.rels', ''), 'officeDocument') ?? self::stop(PopplerTool::BROKEN);
        $links = $this->links((dirname($body) === '.' ? '' : dirname($body).'/').'_rels/'.basename($body).'.rels', dirname($body));
        // In this order: styles count the theme's colours.
        foreach (['settings' => $this->settings(...), 'theme' => $this->theme(...), 'fontTable' => $this->fonts(...), 'styles' => $this->styles(...), 'numbering' => $this->numbering(...)] as $type => $read) {
            if (($part = self::only($links, $type)) !== null) {
                $this->whole($part, $read);
            }
        }
        // Not read, but what floats in them lies under or over the whole page.
        foreach ($links as $link) {
            if ($link['type'] === 'header' || $link['type'] === 'footer') {
                $this->isEdge = true;
                $this->whole($link['part'], $this->walk(...));
                [$this->lines, $this->fields, $this->joined, $this->isEdge] = [[], [], false, false];
            }
        }
        $this->whole($body, function (XMLReader $xml): void {
            foreach ($this->children($xml) as $name) {
                if ($name === 'background' && $this->showsBackground) {
                    $this->around['papers'][] = $this->colour($this->values($xml), 'color') ?? [];
                } elseif ($name === 'body') {
                    $this->walk($xml);
                }
            }
        });
        // A field without an end: nobody knows what Word shows from there on.
        $sure = $this->sure && $this->fields === [];

        return $sure ? $this->lines : array_map(static fn (WordLine $line): WordLine => new WordLine($line->text, $line->cells, $line->table, false), $this->lines);
    }

    // ---- The parts of the file ------------------------------------------------------------------------------------

    /** Looked at again and again while something is read: the time and the memory. */
    private function inLimits(): void
    {
        if (microtime(true) > $this->end) {
            self::stop(PopplerTool::TOO_SLOW);
        }
        if (memory_get_usage() > $this->memory) {
            self::stop(SheetText::TOO_LARGE);
        }
    }

    private static function stop(string $state): never
    {
        throw new UnexpectedValueException($state);
    }

    /**
     * What a part points to: the kind of each link and its part.
     *
     * @return list<array{type: string, part: string}>
     */
    private function links(string $name, string $folder): array
    {
        $links = [];
        $this->whole($name, function (XMLReader $xml) use (&$links, $folder): void {
            foreach ($this->children($xml) as $element) {
                $target = (string) $xml->getAttribute('Target');
                if ($element !== 'rel:Relationship' || $xml->getAttribute('TargetMode') === 'External') {
                    continue;
                }
                if (strlen($target) > self::NAME_BYTES) {
                    self::stop(PopplerTool::BROKEN);
                }
                $steps = [];
                foreach (explode('/', str_starts_with($target, '/') ? $target : $folder.'/'.$target) as $step) {
                    if ($step === '..') {
                        array_pop($steps);
                    } elseif ($step !== '' && $step !== '.') {
                        $steps[] = $step;
                    }
                }
                $links[] = ['type' => basename((string) $xml->getAttribute('Type')), 'part' => implode('/', $steps)];
            }
        });

        return $links;
    }

    /**
     * The one part of a kind. With two of them nobody knows which one Word takes.
     *
     * @param  list<array{type: string, part: string}>  $links
     */
    private static function only(array $links, string $type): ?string
    {
        $parts = array_values(array_filter($links, static fn (array $link): bool => $link['type'] === $type));
        if (count($parts) > 1) {
            self::stop(PopplerTool::BROKEN);
        }

        return $parts[0]['part'] ?? null;
    }

    /**
     * Reads a part from its first element to its end; never more of it than the limits, whatever size it says it has.
     *
     * @param  callable(XMLReader): void  $read
     */
    private function whole(string $name, callable $read): void
    {
        $stream = $this->zip->getStream($name);
        if ($stream === false) {
            self::stop(PopplerTool::BROKEN);
        }
        $room = min(self::PART_BYTES, self::ALL_BYTES - $this->bytes);
        $part = (string) @stream_get_contents($stream, $room + 1);
        fclose($stream);
        $this->bytes += strlen($part);
        if (strlen($part) > $room) {
            self::stop(SheetText::TOO_LARGE);
        }
        $xml = $part === '' ? false : XMLReader::XML($part, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $xml instanceof XMLReader) {
            self::stop(PopplerTool::BROKEN);
        }
        while (($more = $xml->read()) && $xml->nodeType !== XMLReader::ELEMENT) {
            // No Word file has one; it could make words out of nothing.
            if ($xml->nodeType === XMLReader::DOC_TYPE) {
                self::stop(PopplerTool::BROKEN);
            }
        }
        if ($more) {
            $this->asked($xml);
            $read($xml);
        }
        while ($xml->read());
        $bad = array_filter(libxml_get_errors(), static fn ($error): bool => $error->level >= LIBXML_ERR_ERROR);
        $xml->close();
        if (! $more || $bad !== []) {
            self::stop(PopplerTool::BROKEN);
        }
    }

    /**
     * The elements that stand directly in the present one, by their short names. What the caller does not read of one is
     * passed over; the reader stands at the end of the present one afterwards. Something told in two ways is one of them
     * too, and only the callers with [$both] look into it: anywhere else nobody knows what Word takes from it.
     *
     * @return Generator<int, string>
     */
    private function children(XMLReader $xml, bool $both = false): Generator
    {
        if ($xml->isEmptyElement) {
            return;
        }
        $depth = $xml->depth;
        $more = $xml->read();
        while ($more && $xml->depth > $depth) {
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                $more = $xml->read();

                continue;
            }
            if (++$this->count % 500 === 0) {
                $this->inLimits();
            }
            $this->asked($xml);
            $name = (self::OWN[$xml->namespaceURI] ?? 'other:').$xml->localName;
            if ($name === 'mc:AlternateContent' && ! $both) {
                $this->sure = false;
            }
            yield $name;
            $more = $xml->nodeType === XMLReader::ELEMENT && ! $xml->isEmptyElement ? $xml->next() : $xml->read();
        }
    }

    /** With `mc:ProcessContent` Word shows what stands in elements nobody knows, and this class passes over. */
    private function asked(XMLReader $xml): void
    {
        if ($xml->hasAttributes && $xml->getAttributeNs('ProcessContent', self::TWO_WAYS) !== null) {
            $this->sure = false;
        }
    }

    /** @return array<string, string> what an element says in its own language */
    private function values(XMLReader $xml): array
    {
        $values = [];
        $own = self::OWN[$xml->namespaceURI] ?? null;
        while ($xml->moveToNextAttribute()) {
            if ((self::OWN[$xml->namespaceURI] ?? null) === $own) {
                $values[$xml->localName] = $xml->value;
            }
        }
        $xml->moveToElement();

        return $values;
    }

    /**
     * What stands directly in a list of properties, by name. `odd` is among them when one of them is not in [$known], or
     * is there twice. How it was before somebody changed it is passed over.
     *
     * @param  list<string>|null  $known
     * @param  array<string, array<string, string>>  $mark  the look of the mark at the end of a paragraph
     * @return array<string, array<string, string>>
     */
    private function said(XMLReader $xml, ?array $known = null, array &$mark = []): array
    {
        $said = [];
        foreach ($this->children($xml) as $name) {
            if (str_ends_with($name, 'PrChange')) {
                continue;
            }
            if ($name === 'rPr') {
                $mark = $this->said($xml, self::LETTERS);
            } elseif ($name === 'sectPr') {
                $this->section($xml);
            } else {
                if (isset($said[$name]) || $known !== null && ! in_array($name, $known, true)) {
                    $said['odd'] = [];
                }
                $said[$name] = $name === 'w14:textFill' ? ['val' => $this->filled($xml)] : $this->values($xml);
            }
        }

        return $said;
    }

    /** The words of an element that holds nothing but words. */
    private function text(XMLReader $xml): string
    {
        $keeps = $xml->getAttribute('xml:space') === 'preserve';
        if ($xml->isEmptyElement) {
            return '';
        }
        $text = '';
        $depth = $xml->depth;
        while ($xml->read() && $xml->depth > $depth) {
            if ($xml->nodeType === XMLReader::ELEMENT) {
                self::stop(PopplerTool::BROKEN);
            }
            if (in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $this->words += strlen($xml->value);
                if ($this->words > self::WORDS_BYTES) {
                    self::stop(SheetText::TOO_LARGE);
                }
                $text .= $xml->value;
            }
        }

        // "5" and " 000" beside each other: without the word to keep it, Word shows no space.
        return (string) preg_replace('/\s/u', ' ', $keeps ? $text : trim($text, " \t\r\n"));
    }

    private function settings(XMLReader $xml): void
    {
        foreach ($this->children($xml) as $name) {
            $values = $this->values($xml);
            if ($name === 'updateFields') {
                $this->worksOut = self::on($values);
            } elseif ($name === 'displayBackgroundShape') {
                $this->showsBackground = self::on($values);
            } elseif ($name === 'linkStyles' && self::on($values)) {
                // Its styles are taken anew from another file.
                $this->sure = false;
            } elseif ($name === 'clrSchemeMapping' && array_diff_assoc(array_intersect_key($values, self::MAPPED), self::MAPPED) !== []) {
                $this->sure = false;
            }
        }
    }

    private function theme(XMLReader $xml): void
    {
        foreach ($this->children($xml) as $name) {
            foreach ($name === 'a:themeElements' ? $this->children($xml) : [] as $part) {
                foreach (in_array($part, ['a:clrScheme', 'a:fontScheme'], true) ? $this->children($xml) : [] as $what) {
                    foreach ($this->children($xml) as $of) {
                        $value = $xml->getAttribute($of === 'a:sysClr' ? 'lastClr' : ($part === 'a:clrScheme' ? 'val' : 'typeface')) ?? '';
                        if ($part === 'a:clrScheme' && preg_match('/^[0-9a-f]{6}$/i', $value) === 1) {
                            $this->theme[substr($what, 2)] = self::hex($value);
                        } elseif ($of === 'a:latin' && in_array(mb_strtolower($value), self::SIGNS, true)) {
                            $this->sure = false;
                        }
                    }
                }
            }
        }
    }

    private function fonts(XMLReader $xml): void
    {
        foreach ($this->children($xml) as $name) {
            $font = mb_strtolower($this->values($xml)['name'] ?? '');
            foreach ($name === 'font' ? $this->children($xml) : [] as $what) {
                $value = $this->values($xml)['val'] ?? '';
                if ($what === 'charset' && $value === '02' || $what === 'altName' && in_array(mb_strtolower($value), self::SIGNS, true)) {
                    $this->signs[$font] = true;
                } elseif (str_starts_with($what, 'embed')) {
                    // A font that comes in the file can draw a 1 for every 5.
                    $this->sure = false;
                }
            }
        }
    }

    private function styles(XMLReader $xml): void
    {
        foreach ($this->children($xml) as $name) {
            if ($name === 'docDefaults') {
                foreach ($this->children($xml) as $in) {
                    foreach ($in === 'rPrDefault' || $in === 'pPrDefault' ? $this->children($xml) : [] as $what) {
                        $this->defaults[$what === 'rPr' ? 'run' : 'par'] = $this->said($xml, $what === 'rPr' ? self::LETTERS : self::PARAGRAPH);
                    }
                }
            }
            if ($name !== 'style') {
                continue;
            }
            $values = $this->values($xml);
            [$kind, $id] = [$values['type'] ?? 'paragraph', mb_strtolower($values['styleId'] ?? '')];
            $style = self::PLAIN;
            foreach ($this->children($xml) as $what) {
                if ($what === 'basedOn') {
                    $style['on'] = mb_strtolower($this->values($xml)['val'] ?? '');
                } elseif ($what === 'rPr') {
                    $style['run'] = $this->said($xml, self::LETTERS);
                } elseif ($what === 'pPr') {
                    $style['par'] = $this->said($xml, self::PARAGRAPH);
                } elseif ($what === 'tcPr' || $what === 'tblPr') {
                    $style['blocks']['wholeTable'] = ['run' => [], 'shd' => $this->said($xml)['shd'] ?? $style['blocks']['wholeTable']['shd'] ?? null];
                } elseif ($what === 'tblStylePr') {
                    $block = ['run' => [], 'shd' => null];
                    $type = $this->values($xml)['type'] ?? '';
                    foreach ($this->children($xml) as $of) {
                        if ($of === 'rPr') {
                            $block['run'] = $this->said($xml, self::LETTERS);
                        } elseif ($of === 'tcPr' || $of === 'pPr') {
                            $block['shd'] = $this->said($xml)['shd'] ?? $block['shd'];
                        }
                    }
                    $style['blocks'][$type] = $block;
                }
            }
            if (isset($this->styles[$kind][$id])) {
                $this->sure = false;
            }
            $this->styles[$kind][$id] = $style;
            if (isset($values['default']) && self::on(['val' => $values['default']])) {
                $this->usual[$kind] = $id;
            }
        }
    }

    /** The lists, down to their levels. With anything in them this class does not know, no label is only a label. */
    private function numbering(XMLReader $xml, string $in = ''): void
    {
        foreach ($this->children($xml, true) as $name) {
            if (! in_array($name, self::LISTS, true) || $name === 'startOverride' && (int) ($this->values($xml)['val'] ?? 0) > self::FIRST) {
                $this->plainNumbers = false;
            } elseif ($name === 'lvl') {
                $this->level($xml, $in === 'abstractNum');
            } elseif ($name === 'abstractNum' || $name === 'num' || $name === 'lvlOverride') {
                $this->numbering($xml, $name);
            }
        }
    }

    /**
     * "1." and a dot say nothing. "Not:" does, and a 1 right before 5,000 makes 15,000 of it. LibreOffice writes a list that
     * counts with nothing into each of its files ("%1" and "none"): that shows nothing at all. [$isOwn]: the level stands in
     * its list and not in a change of one, which can be the change of another level.
     */
    private function level(XMLReader $xml, bool $isOwn): void
    {
        $at = $this->values($xml)['ilvl'] ?? '';
        $own = $isOwn && preg_match('/^[0-8]$/D', $at) === 1 ? '%'.((int) $at + 1) : null;
        $said = $par = $run = [];
        $isKnown = true;
        foreach ($this->children($xml, true) as $name) {
            $isKnown = $isKnown && in_array($name, self::LEVEL, true) && ! isset($said[$name]);
            $said[$name] = $this->values($xml);
            if ($name === 'pPr') {
                $par = $this->said($xml, self::PARAGRAPH);
            } elseif ($name === 'rPr') {
                $run = $this->said($xml, self::LETTERS);
            }
        }
        $text = $said['lvlText']['val'] ?? '';
        if ($text === $own && ($said['numFmt']['val'] ?? '') === 'none' && ! isset($said['isLgl'])) {
            $text = '';
        }
        $isPlain = in_array($text, self::DOTS, true) || self::isSignDot($text, $run['rFonts'] ?? [])
            || preg_match(self::COUNTED, $text) === 1 && in_array($said['numFmt']['val'] ?? 'decimal', self::COUNTS, true) && (int) ($said['start']['val'] ?? 0) <= self::FIRST;
        $isApart = match ($said['suff']['val'] ?? 'tab') {
            'tab' => true, 'space' => preg_match('/(?:^|[^\p{Nd}\d])$/u', $text) === 1, default => $text === '',
        };
        if (! $isKnown || ! $isPlain || ! $isApart || isset($par['odd']) || self::isIndentedFar($par['ind'] ?? [])) {
            $this->plainNumbers = false;
        }
    }

    /**
     * The arrow of Wingdings stands in a file as U+F0D8 or as the letter "Ø". In Symbol the same place is a "not".
     *
     * @param  array<string, string>  $fonts
     */
    private static function isSignDot(string $text, array $fonts): bool
    {
        $names = array_unique(array_map(mb_strtolower(...), array_values(array_intersect_key($fonts, ['ascii' => true, 'hAnsi' => true]))));
        if (mb_strlen($text) !== 1 || count($names) !== 1 || isset($fonts['asciiTheme']) || isset($fonts['hAnsiTheme'])) {
            return false;
        }
        $place = mb_ord($text);

        return in_array($place >= 0xF000 ? $place - 0xF000 : $place, self::SIGN_DOTS[$names[0]] ?? [], true);
    }

    // ---- What stands on the page ----------------------------------------------------------------------------------

    private function walk(XMLReader $xml): void
    {
        foreach ($this->children($xml, true) as $name) {
            $this->step($xml, $name);
        }
    }

    private function step(XMLReader $xml, string $name): void
    {
        if (in_array($name, self::THROUGH, true)) {
            $this->walk($xml);

            return;
        }
        match ($name) {
            'p' => $this->paragraph($xml),
            'r' => $this->run($xml),
            'tbl' => $this->table($xml),
            'tr' => $this->row($xml),
            'tc' => $this->cell($xml),
            'tblPrEx' => isset($this->said($xml)['shd']) ? $this->doubt() : null,
            'sdt' => $this->filledIn($xml),
            'sectPr' => $this->section($xml),
            'fldSimple' => $this->fieldInOne($xml),
            'bdo', 'dir' => $this->inDoubt(fn () => $this->walk($xml)),
            'mc:AlternateContent' => $this->eitherWay($xml),
            'drawing', 'pict', 'object' => $this->picture($xml),
            // Out of their place, where a table, a row and a cell read them.
            'tblPr', 'trPr', 'tcPr' => $this->sure = false,
            default => in_array($name, self::NOTHING, true) ? null : $this->strange(),
        };
    }

    /** The line that is being read, or the row around it, may look different to a person; with neither, the whole file. */
    private function doubt(): void
    {
        if ($this->line !== null) {
            $this->line['sure'] = false;
        } elseif ($this->cell !== null) {
            $this->cell['sure'] = false;
        } elseif ($this->row !== null) {
            $this->row['sure'] = false;
        } elseif ($this->table !== null) {
            $this->table['sure'] = false;
        } else {
            $this->sure = false;
        }
    }

    /** Something this class does not know, or a sign of a font of signs. In a frame it can lie on anything. */
    private function strange(): void
    {
        $this->sure = $this->sure && ! $this->par['framed'];
        $this->doubt();
    }

    /** @param  callable(): void  $read */
    private function inDoubt(callable $read): void
    {
        $this->odd++;
        $read();
        $this->odd--;
    }

    private function paragraph(XMLReader $xml): void
    {
        [$outer, $par, $joined] = [$this->line, $this->par, $this->joined];
        $this->line = ['text' => '', 'sure' => ! $joined, 'raised' => false];
        $this->joined = $joins = false;
        $this->parSays([]);
        foreach ($this->children($xml, true) as $n => $name) {
            if ($name !== 'pPr') {
                $this->step($xml, $name);

                continue;
            }
            // Its place is before the letters; behind them, nobody knows what Word makes of it.
            if ($n > 0) {
                $this->doubt();
            }
            $mark = [];
            $this->parSays($this->said($xml, self::PARAGRAPH, $mark));
            $joins = isset($mark['del']) || isset($mark['moveFrom']) || $this->isOut($mark, 'vanish');
        }
        ['text' => $text, 'sure' => $sure] = $this->line;
        // Hidden from its first letter to its end, a paragraph changes nothing for the next one.
        $isNothing = $joins && $text === '';
        [$this->line, $this->par, $this->joined] = [$outer, $par, $isNothing ? $joined : $joins];
        $sure = $isNothing || $sure && ! $joins;
        if ($this->cell !== null) {
            $words = trim((string) preg_replace('/\s+/u', ' ', $text));
            // "5" over "000", or a tab between them: two things to an eye, one number in a line.
            $sure = $sure && preg_match('/\p{Nd}[\t\n]+\p{Nd}/u', $text) !== 1 && ! (self::endsInDigit($this->cell['text']) && self::startsWithDigit($words));
            $this->cell['text'] = trim($this->cell['text'].' '.$words);
            $this->cell['sure'] = $this->cell['sure'] && $sure;

            return;
        }
        foreach (explode("\n", $text) as $line) {
            $this->add(new WordLine($line, sure: $sure));
        }
    }

    private function add(WordLine $line): void
    {
        if (count($this->lines) >= self::LINES) {
            self::stop(SheetText::TOO_LARGE);
        }
        $this->lines[] = $line;
    }

    /** @param  array<string, array<string, string>>  $said */
    private function parSays(array $said): void
    {
        $style = $this->style('paragraph', $said['pStyle']['val'] ?? null);
        $all = self::over($this->defaults['par'], $style['par'], $said);
        $low = ($all['spacing']['lineRule'] ?? '') === 'exact' ? self::points($all['spacing']['line'] ?? null, 20, 12.0) : null;
        $this->par = ['run' => $style['run'], 'paper' => $this->paper($all['shd'] ?? null), 'low' => $low, 'framed' => isset($all['framePr'])];
        if (isset($all['odd']) || isset($all['framePr']) || isset($all['numPr']) && ! $this->plainNumbers || self::isIndentedFar($all['ind'] ?? [])) {
            $this->doubt();
        }
        // A frame with a colour can lie anywhere on the page, and one of a header on its words.
        if ($this->par['framed'] && ($this->par['paper'] !== null || $this->isEdge)) {
            $this->sure = false;
        }
        // Folded under its heading: a person has to open it first.
        if (isset($all['w15:collapsed']) && self::on($all['w15:collapsed'])) {
            $this->sure = false;
        }
    }

    private function run(XMLReader $xml): void
    {
        $said = [];
        foreach ($this->children($xml, true) as $n => $name) {
            if ($name === 'rPr') {
                $said = $this->said($xml, self::LETTERS);
                if ($n > 0) {
                    $this->doubt();
                }

                continue;
            }
            match ($name) {
                't' => $this->letters($this->text($xml), $said),
                'tab', 'ptab' => $this->letters("\t", $said),
                'br', 'cr' => $this->letters("\n", $said),
                'noBreakHyphen' => $this->letters('-', $said),
                'fldChar' => $this->field($this->values($xml)),
                'instrText' => $this->code($this->text($xml)),
                default => $this->step($xml, $name),
            };
        }
    }

    /**
     * Puts letters into the line, when a person can see them there.
     *
     * @param  array<string, array<string, string>>  $said  what their run says about their look
     */
    private function letters(string $text, array $said): void
    {
        if ($this->line === null || $text === '' || array_filter($this->fields, static fn (array $field): bool => ! $field['shows']) !== []) {
            return;
        }
        $isWord = preg_match('/[\p{L}\p{N}]/u', $text) === 1;
        [$look, $raised] = $this->look($said, $text);
        if ($look === self::OUT) {
            return;
        }
        // Signs that turn round what comes after them have no colour and no size.
        if (preg_match('/[\x{202D}\x{202E}]/u', $text) === 1) {
            $this->doubt();
        }
        if ($isWord && ($look !== self::SEEN || $this->odd > 0 || array_filter($this->fields, static fn (array $field): bool => ! $field['stays']) !== [])) {
            $this->doubt();
        }
        if ($look === self::GONE && $isWord) {
            return;
        }
        // 10 and a small 2 above it is not 102.
        if (($raised || $this->line['raised']) && self::endsInDigit($this->line['text']) && self::startsWithDigit($text)) {
            $this->doubt();
        }
        $this->line['raised'] = $raised;
        $this->line['text'] .= $text;
    }

    // ---- Fields, boxes, pictures ------------------------------------------------------------------------------------

    /** @param  array<string, string>  $values */
    private function field(array $values): void
    {
        $type = $values['fldCharType'] ?? '';
        $last = array_key_last($this->fields);
        if ($type === 'begin') {
            $this->fields[] = ['code' => '', 'shows' => false, 'stays' => ! self::on(['val' => $values['dirty'] ?? '0'])];
        } elseif ($last === null) {
            $this->sure = false;
        } elseif ($type === 'separate') {
            $this->fields[$last]['shows'] = true;
            $this->fields[$last]['stays'] = $this->fields[$last]['stays'] && $this->stays($this->fields[$last]['code']);
        } elseif ($type === 'end') {
            // One without a result shows what Word makes of its code.
            if (! $this->fields[$last]['shows'] && ! $this->stays($this->fields[$last]['code'])) {
                $this->doubt();
            }
            unset($this->fields[$last]);
            $this->fields = array_values($this->fields);
        }
    }

    private function code(string $text): void
    {
        $last = array_key_last($this->fields);
        if ($last !== null && ! $this->fields[$last]['shows']) {
            $this->fields[$last]['code'] .= $text;
        }
    }

    private function fieldInOne(XMLReader $xml): void
    {
        $values = $this->values($xml);
        $stays = $this->stays($values['instr'] ?? '') && ! self::on(['val' => $values['dirty'] ?? '0']);
        $stays ? $this->walk($xml) : $this->inDoubt(fn () => $this->walk($xml));
    }

    private function stays(string $code): bool
    {
        $kind = preg_match('/^\s*(=|[\p{L}]+)/u', $code, $m) === 1 ? strtoupper($m[1]) : '';

        return in_array($kind, self::STAYS, true) && (! $this->worksOut || $kind === 'HYPERLINK');
    }

    /** A place to fill in. Tied to another part of the file, it shows what stands there. */
    private function filledIn(XMLReader $xml): void
    {
        $tied = false;
        foreach ($this->children($xml) as $name) {
            if ($name === 'sdtPr') {
                foreach ($this->children($xml) as $what) {
                    $tied = $tied || str_ends_with($what, ':dataBinding') || $what === 'dataBinding';
                }
            } elseif ($name === 'sdtContent') {
                $tied ? $this->inDoubt(fn () => $this->walk($xml)) : $this->walk($xml);
            }
        }
    }

    /**
     * The same thing in two ways, and nobody knows which one Word takes: the first is read. Pictures and boxes come so, and
     * of the others it is only looked whether they can lie on words; words in here make their line one to look at.
     */
    private function eitherWay(XMLReader $xml): void
    {
        $isRead = false;
        foreach ($this->children($xml) as $way) {
            foreach ($way === 'mc:Choice' || $way === 'mc:Fallback' ? $this->children($xml, true) : [] as $name) {
                if (! $isRead) {
                    $this->inDoubt(fn () => $this->step($xml, $name));
                } else {
                    $here = [$this->lines, $this->line, $this->par, $this->table, $this->row, $this->cell, $this->around, $this->joined, $this->fields];
                    $this->lines = [];
                    $this->inDoubt(fn () => $this->step($xml, $name));
                    [$this->lines, $this->line, $this->par, $this->table, $this->row, $this->cell, $this->around, $this->joined, $this->fields] = $here;
                }
                if (! in_array($name, ['drawing', 'pict', 'object'], true)) {
                    $this->doubt();
                }
            }
            $isRead = true;
        }
    }

    private function picture(XMLReader $xml): void
    {
        // A frame takes it with it, to anywhere on the page.
        if ($this->par['framed']) {
            $this->sure = false;
        }
        $this->drawn($xml);
    }

    /**
     * A picture, a shape or a box. The words in a box are lines of their own. One that text does not flow around can lie
     * on words of the page, or under them.
     *
     * @return bool whether text flows around it
     */
    private function drawn(XMLReader $xml): bool
    {
        $flows = false;
        foreach ($this->children($xml, true) as $name) {
            if ($name === 'txbxContent') {
                $this->box($xml);

                continue;
            }
            $floats = $name === 'wp:anchor'
                || str_starts_with($name, 'v:') && preg_match('/position\s*:\s*(?!static)/i', (string) $xml->getAttribute('style')) === 1;
            $flows = $flows || $name === 'wp:wrapSquare' || $name === 'wp:wrapTopAndBottom'
                || $name === 'w10:wrap' && in_array($xml->getAttribute('type'), ['square', 'topAndBottom'], true);
            if (! $this->drawn($xml) && $floats) {
                $this->sure = false;
            }
        }

        return $flows;
    }

    private function box(XMLReader $xml): void
    {
        $here = [$this->line, $this->par, $this->table, $this->row, $this->cell, $this->around, $this->joined, $this->fields];
        [$this->line, $this->table, $this->row, $this->cell, $this->joined, $this->fields] = [null, null, null, null, false, []];
        // Nobody told us what colour the box has.
        $this->around = ['papers' => [[]], 'inks' => [], 'paper' => null];
        $this->inDoubt(fn () => $this->walk($xml));
        [$this->line, $this->par, $this->table, $this->row, $this->cell, $this->around, $this->joined, $this->fields] = $here;
    }

    private function section(XMLReader $xml): void
    {
        $said = [];
        foreach ($this->children($xml) as $name) {
            $said[$name] = $this->values($xml);
        }
        $side = min(self::points($said['pgSz']['w'] ?? null, 20, 600.0), self::points($said['pgSz']['h'] ?? null, 20, 800.0));
        // Above 0, the words of a page make room for its header and its footer. Below, they lie on them.
        $isOver = min(self::points($said['pgMar']['top'] ?? null, 20, 0.0), self::points($said['pgMar']['bottom'] ?? null, 20, 0.0)) < 0;
        if ($side < self::STAMP || $isOver || self::isFar($said['pgMar'] ?? [], ['left', 'right', 'top', 'bottom', 'gutter'])) {
            $this->sure = false;
        }
    }

    // ---- Tables -----------------------------------------------------------------------------------------------------

    private function table(XMLReader $xml): void
    {
        // In a row nobody sees: neither is this one to be seen.
        if ($this->row['out'] ?? false) {
            return;
        }
        $here = [$this->line, $this->table, $this->row, $this->cell, $this->around];
        $isSure = ($this->table['sure'] ?? true) && ($this->row['sure'] ?? true) && ($this->cell['sure'] ?? true) && ! ($this->cell['under'] ?? false);
        [$this->line, $this->row, $this->cell] = [null, null, null];
        $this->table = ['id' => ++$this->tables, 'sure' => $isSure, 'told' => false];
        if ($this->around['paper'] !== null) {
            $this->around = ['papers' => [$this->around['paper']], 'inks' => $this->around['inks'], 'paper' => null];
        }
        foreach ($this->children($xml, true) as $name) {
            $name === 'tblPr' ? $this->tableSays($this->said($xml)) : $this->step($xml, $name);
        }
        [$this->line, $this->table, $this->row, $this->cell, $this->around] = $here;
    }

    /** @param  array<string, array<string, string>>  $said */
    private function tableSays(array $said): void
    {
        if ($this->table !== null) {
            // Told behind a row, or twice.
            $this->sure = $this->sure && ! $this->table['told'];
            $this->table['told'] = true;
        }
        // Words make room for a table that floats, but two of them can lie on each other.
        if (isset($said['tblpPr']) && (++$this->floating > 1 || $this->isEdge)) {
            $this->sure = false;
        }
        $look = $this->tableLook($said['tblStyle']['val'] ?? null);
        $paper = $this->paper($said['shd'] ?? null);
        $this->around['papers'] = [...$this->around['papers'], ...$look['papers'], ...($paper === null ? [] : [$paper])];
        $this->around['inks'] = [...$this->around['inks'], ...$look['inks']];
        if (! $look['sure'] || self::isFar($said['tblInd'] ?? [], ['w']) || self::isFar($said['tblpPr'] ?? [], ['tblpX', 'tblpY'])) {
            $this->doubt();
        }
    }

    private function row(XMLReader $xml): void
    {
        if ($this->table !== null && ! $this->table['told']) {
            $this->tableSays([]);
        }
        $this->row = ['cells' => [], 'sure' => $this->table['sure'] ?? false, 'out' => false];
        $isTold = false;
        foreach ($this->children($xml, true) as $name) {
            if ($name !== 'trPr') {
                $this->step($xml, $name);

                continue;
            }
            // Told behind a cell, or twice.
            $this->sure = $this->sure && ! $isTold && $this->row['cells'] === [];
            $isTold = true;
            $this->rowSays($this->said($xml));
        }
        ['cells' => $cells, 'sure' => $sure, 'out' => $out] = $this->row;
        $this->row = null;
        if (! $out && $cells !== []) {
            $this->add(new WordLine(implode("\t", $cells), $cells, $this->table['id'] ?? 0, $sure));
        }
    }

    /** @param  array<string, array<string, string>>  $said */
    private function rowSays(array $said): void
    {
        if ($this->row === null) {
            return;
        }
        $this->row['out'] = isset($said['del']) || isset($said['hidden']) && self::on($said['hidden']);
        $this->row['cells'] = array_fill(0, max(0, min(self::COLUMNS, (int) ($said['gridBefore']['val'] ?? 0))), '');
        // Of a row that may not grow, only the first line may be there.
        if (($said['trHeight']['hRule'] ?? '') === 'exact') {
            $this->row['sure'] = false;
        }
    }

    private function cell(XMLReader $xml): void
    {
        $around = $this->around;
        $this->cell = ['text' => '', 'sure' => true, 'span' => 1, 'under' => false];
        foreach ($this->children($xml, true) as $n => $name) {
            if ($name !== 'tcPr') {
                $this->step($xml, $name);

                continue;
            }
            // Told behind anything else, or twice.
            $this->sure = $this->sure && $n === 0;
            $this->cellSays($this->said($xml));
        }
        $cell = $this->cell;
        [$this->cell, $this->around] = [null, $around];
        if ($this->row === null) {
            return;
        }
        // A cell that is one with the one above it shows nothing of its own.
        $this->row['sure'] = $this->row['sure'] && $cell['sure'] && ! ($cell['under'] && $cell['text'] !== '');
        $this->row['cells'] = [...$this->row['cells'], $cell['under'] ? '' : $cell['text'], ...array_fill(0, $cell['span'] - 1, '')];
        if (count($this->row['cells']) > 2 * self::COLUMNS) {
            self::stop(PopplerTool::BROKEN);
        }
    }

    /** @param  array<string, array<string, string>>  $said */
    private function cellSays(array $said): void
    {
        if ($this->cell === null) {
            return;
        }
        $this->cell['span'] = max(1, min(self::COLUMNS, (int) ($said['gridSpan']['val'] ?? 1)));
        $this->cell['under'] = isset($said['vMerge']) && ($said['vMerge']['val'] ?? '') !== 'restart';
        $this->around['paper'] = $this->paper($said['shd'] ?? null);
        $width = ($said['tcW']['type'] ?? '') === 'dxa' ? self::points($said['tcW']['w'] ?? null, 20, 0.0) : 0.0;
        if ($width > 0 && $width < 10 || isset($said['tcFitText']) || isset($said['cellDel']) || isset($said['cellMerge'])) {
            $this->cell['sure'] = false;
        }
    }

    /**
     * What a style can do to the letters of its table: the colours it lays under them and gives them, and whether all of
     * them stay readable.
     *
     * @return array{papers: list<array{}|array{float, float, float}>, inks: list<array{}|array{float, float, float}>, sure: bool}
     */
    private function tableLook(?string $id): array
    {
        $style = $this->style('table', $id);
        $style['blocks']['wholeTable']['run'] = $style['run'];
        $sure = array_diff(array_keys($style['blocks']), self::BLOCKS) === [];
        $papers = $inks = [];
        foreach (self::BLOCKS as $n => $name) {
            $said = $style['blocks'][$name]['run'] ?? [];
            $sure = $sure && ! isset($said['odd']) && array_filter(['vanish', 'strike', 'dstrike'], static fn (string $what): bool => isset($said[$what]) && self::on($said[$what])) === []
                && ! $this->isSmall($said) && ! $this->drawsSigns($said);
            $papers[$n] = $this->paper($style['blocks'][$name]['shd'] ?? $style['par']['shd'] ?? null);
            $inks[$n] = $this->colour($said['color'] ?? null);
        }
        foreach ($inks as $n => $ink) {
            // On its own paper; without one, on all that lie under it; and on those of a later block that has no ink of its own.
            $under = $papers[$n] !== null ? [$papers[$n]] : [self::WHITE, ...array_filter(array_slice($papers, 0, $n), static fn (?array $paper): bool => $paper !== null)];
            $over = array_filter($papers, static fn (?array $paper, int $later): bool => $later > $n && $paper !== null && $inks[$later] === null, ARRAY_FILTER_USE_BOTH);
            foreach ($ink === null ? [] : [...$under, ...$over] as $paper) {
                $sure = $sure && self::onPaper($ink, $paper) === self::SEEN;
            }
        }

        return ['papers' => array_values(array_filter($papers, static fn (?array $paper): bool => $paper !== null)),
            'inks' => array_values(array_filter($inks, static fn (?array $ink): bool => $ink !== null)), 'sure' => $sure];
    }

    // ---- How letters look -------------------------------------------------------------------------------------------

    /**
     * @param  array<string, array<string, string>>  $said
     * @return array{int, bool} what a person sees of [$text], and whether it stands above or below its line
     */
    private function look(array $said, string $text): array
    {
        if ($this->isOut($said, 'vanish') || $this->isOut($said, 'strike') || $this->isOut($said, 'dstrike')) {
            return [self::OUT, false];
        }
        $all = self::over($this->defaults['run'], $this->par['run'], $this->style('character', $said['rStyle']['val'] ?? null)['run'], $said);
        $up = abs(self::points($all['position']['val'] ?? null, 2, 0.0));
        $raised = $up > 0 || in_array($all['vertAlign']['val'] ?? '', ['superscript', 'subscript'], true);

        // Arabic letters have a size of their own, and so has all of a run that is set from right to left.
        [$size, $other] = [self::points($all['sz']['val'] ?? null, 2, 10.0), self::points($all['szCs']['val'] ?? null, 2, 10.0)];
        $isOther = isset($all['rtl']) && self::on($all['rtl']) || isset($all['cs']) && self::on($all['cs']);
        $sizes = $isOther ? [$other] : (preg_match('/\p{Arabic}/u', $text) === 1 ? [$size, $other] : [$size]);
        $looks = array_map(static fn (float $size): int => $size < self::TINY ? self::GONE : self::SEEN, $sizes);

        $own = $this->paper($all['highlight'] ?? null, true) ?? $this->paper($all['shd'] ?? null);
        if ($this->par['framed'] && ($own !== null || isset($all['bdr']))) {
            $this->sure = false;
        }
        $paper = $own ?? $this->par['paper'] ?? $this->around['paper'];
        $papers = $paper === null ? $this->around['papers'] : [$paper];
        $inks = array_map($this->colour(...), isset($all['w14:textFill']) ? [$all['w14:textFill'], $all['color'] ?? $all['w14:textFill']] : [$all['color'] ?? null]);
        foreach ($inks as $ink) {
            // The reader's own black turns white on dark paper; but letters without a colour can get one from their table.
            foreach ($ink === null ? ($paper === null ? [] : $this->around['inks']) : [$ink] as $one) {
                $onAll = array_map(static fn (array $paper): int => self::onPaper($one, $paper), $papers);
                $looks = [...$looks, ...($ink === null ? array_map(static fn (int $look): int => max($look, self::DOUBT), $onAll) : $onAll)];
            }
        }
        if (isset($all['odd']) || $up > 12 || $this->isSmall($all, false) || $this->drawsSigns($all) || $this->par['low'] !== null && $this->par['low'] < self::LOW * max($sizes)) {
            $looks[] = self::DOUBT;
        }

        return [count(array_unique($looks)) === 1 ? $looks[0] : ($this->isGone($looks, count($sizes), count($papers)) ? self::GONE : self::DOUBT), $raised];
    }

    /**
     * Tiny in all sizes, or without contrast on every paper: then nothing else about the letters matters.
     *
     * @param  list<int>  $looks  first the sizes, then the inks on each paper
     */
    private function isGone(array $looks, int $sizes, int $papers): bool
    {
        $isAll = static fn (array $some): bool => $some !== [] && array_unique($some) === [self::GONE];

        return $isAll(array_slice($looks, 0, $sizes)) || count($looks) >= $sizes + $papers && $isAll(array_slice($looks, $sizes, $papers));
    }

    /**
     * Whether letters are taken off the page: hidden, or struck out. In a style of a paragraph and in one of its letters
     * too, they take each other away.
     *
     * @param  array<string, array<string, string>>  $said
     */
    private function isOut(array $said, string $what): bool
    {
        if (isset($said[$what])) {
            return self::on($said[$what]);
        }
        $letters = $this->style('character', $said['rStyle']['val'] ?? null)['run'][$what] ?? null;
        $default = $this->defaults['run'][$what] ?? null;
        $par = $this->par['run'][$what] ?? null;
        if ($what === 'dstrike') {
            return ($last = $letters ?? $par ?? $default) !== null && self::on($last);
        }

        return $default !== null && self::on($default) || ($letters !== null && self::on($letters)) !== ($par !== null && self::on($par));
    }

    /** @param  array<string, array<string, string>>  $said */
    private function isSmall(array $said, bool $sizes = true): bool
    {
        return self::points($said['w']['val'] ?? null, 1, 100.0) < self::NARROW || self::points($said['spacing']['val'] ?? null, 20, 0.0) <= self::CLOSE
            || $sizes && min(self::points($said['sz']['val'] ?? null, 2, 10.0), self::points($said['szCs']['val'] ?? null, 2, 10.0)) < self::TINY;
    }

    /** @param  array<string, array<string, string>>  $said */
    private function drawsSigns(array $said): bool
    {
        foreach ($said['rFonts'] ?? [] as $font) {
            if (in_array(mb_strtolower($font), self::SIGNS, true) || isset($this->signs[mb_strtolower($font)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A style with all it builds on; the usual one of its kind when there is none by that name.
     *
     * @return array{on: string|null, run: array<string, array<string, string>>, par: array<string, array<string, string>>, blocks: array<string, array{run: array<string, array<string, string>>, shd: array<string, string>|null}>}
     */
    private function style(string $kind, ?string $id): array
    {
        $id = $id !== null && isset($this->styles[$kind][mb_strtolower($id)]) ? mb_strtolower($id) : $this->usual[$kind] ?? null;
        if ($id === null) {
            return self::PLAIN;
        }
        // Once worked out, it stands on nothing any more.
        $style = $this->styles[$kind][$id];
        $chain = [$id];
        for ($on = $style['on']; $on !== null && isset($this->styles[$kind][$on]); $on = $below['on']) {
            if (count($chain) >= self::DEEP || in_array($on, $chain, true)) {
                $this->sure = false;
                break;
            }
            $chain[] = $on;
            $below = $this->styles[$kind][$on];
            $style['run'] = self::over($below['run'], $style['run']);
            $style['par'] = self::over($below['par'], $style['par']);
            foreach ($below['blocks'] as $name => $block) {
                $style['blocks'][$name] = ['run' => self::over($block['run'], $style['blocks'][$name]['run'] ?? []), 'shd' => $style['blocks'][$name]['shd'] ?? $block['shd']];
            }
        }
        $style['on'] = null;

        return $this->styles[$kind][$id] = $style;
    }

    /**
     * Properties one over the other. Of most, the last one counts as a whole; these are told value by value.
     *
     * @param  array<string, array<string, string>>  ...$levels
     * @return array<string, array<string, string>>
     */
    private static function over(array ...$levels): array
    {
        $all = array_replace(...$levels);
        foreach (['rFonts', 'spacing', 'ind'] as $name) {
            if (isset($all[$name])) {
                $all[$name] = array_replace(...array_map(static fn (array $level): array => $level[$name] ?? [], $levels));
            }
        }

        return $all;
    }

    /**
     * What lies under letters; null when nothing does, and [] when the file does not tell its colour.
     *
     * @param  array<string, string>|null  $said
     * @return array{}|array{float, float, float}|null
     */
    private function paper(?array $said, bool $isHighlight = false): ?array
    {
        $kind = $said['val'] ?? 'nil';
        if ($isHighlight) {
            return $kind === 'nil' || $kind === 'none' ? null : (isset(self::HIGHLIGHTS[$kind]) ? self::hex(self::HIGHLIGHTS[$kind]) : []);
        }

        return match ($kind) {
            'nil' => null,
            'clear' => $this->colour($said, 'fill', 'themeFill'),
            'solid' => $this->colour($said, 'color') ?? [],
            default => [],
        };
    }

    /**
     * A colour as red, green and blue (0 to 255); null for the one the reader chooses, [] for one the file does not tell.
     *
     * @param  array<string, string>|null  $said
     * @return array{}|array{float, float, float}|null
     */
    private function colour(?array $said, string $value = 'val', string $theme = 'themeColor'): ?array
    {
        $hex = $said[$value] ?? 'auto';
        $name = $said[$theme] ?? 'none';
        if ($name === 'none') {
            return $hex === 'auto' ? null : (preg_match('/^[0-9a-f]{6}$/i', $hex) === 1 ? self::hex($hex) : []);
        }
        $colour = $this->theme[self::THEME[$name] ?? ''] ?? null;
        if ($colour === null) {
            return [];
        }
        $share = static fn (string $what): float => min(255, (int) hexdec(substr((string) preg_replace('/[^0-9a-f]/i', '', $said[$theme === 'themeColor' ? 'theme'.$what : $theme.$what] ?? 'FF'), 0, 2))) / 255;
        [$shade, $tint] = [$share('Shade'), $share('Tint')];

        return array_map(static fn (float $part): float => 255 - (255 - $part * $shade) * $tint, $colour);
    }

    /** The colour newer versions give letters (`w14:textFill`), as six digits; '?' when it is none this class can tell. */
    private function filled(XMLReader $xml): string
    {
        $colour = null;
        foreach ($this->children($xml) as $name) {
            foreach ($name === 'w14:solidFill' ? $this->children($xml) : ['' => ''] as $kind) {
                $value = $this->values($xml)['val'] ?? '';
                $colour = match ($kind) {
                    'w14:schemeClr' => $this->theme[self::THEME[$value] ?? ''] ?? [],
                    'w14:srgbClr' => preg_match('/^[0-9a-f]{6}$/i', $value) === 1 ? self::hex($value) : [],
                    default => [],
                };
                foreach ($kind === '' ? [] : $this->children($xml) as $change) {
                    $share = (float) ($this->values($xml)['val'] ?? 0) / 100_000;
                    $colour = match ($change) {
                        'w14:lumMod' => array_map(static fn (float $part): float => $part * $share, $colour),
                        'w14:lumOff' => array_map(static fn (float $part): float => min(255.0, $part + 255 * $share), $colour),
                        default => [],
                    };
                }
            }
        }

        return $colour === null || $colour === [] ? '?' : vsprintf('%02X%02X%02X', array_map(static fn (float $part): int => (int) max(0, min(255, round($part))), $colour));
    }

    /**
     * @param  array{}|array{float, float, float}  $ink
     * @param  array{}|array{float, float, float}  $paper
     */
    private static function onPaper(array $ink, array $paper): int
    {
        if ($ink === [] || $paper === []) {
            return self::DOUBT;
        }
        if (max(abs($ink[0] - $paper[0]), abs($ink[1] - $paper[1]), abs($ink[2] - $paper[2])) < self::CONTRAST) {
            return self::GONE;
        }
        $light = static fn (array $colour): float => array_sum(array_map(
            static fn (float $part, float $share): float => $share * ($part <= 10 ? $part / 3294 : (($part / 255 + 0.055) / 1.055) ** 2.4), $colour, [0.2126, 0.7152, 0.0722]));
        [$one, $other] = [$light($ink), $light($paper)];

        return (max($one, $other) + 0.05) / (min($one, $other) + 0.05) < self::EASY ? self::DOUBT : self::SEEN;
    }

    /** @return array{float, float, float} */
    private static function hex(string $hex): array
    {
        return [(float) hexdec(substr($hex, 0, 2)), (float) hexdec(substr($hex, 2, 2)), (float) hexdec(substr($hex, 4, 2))];
    }

    /** @param  array<string, string>  $values */
    private static function on(array $values): bool
    {
        return ! in_array(strtolower($values['val'] ?? '1'), ['0', 'false', 'off'], true);
    }

    /** A measure in points. A plain number counts in parts of a point; the strict form can bring its unit. Nonsense is 0. */
    private static function points(?string $said, int $parts, float $else): float
    {
        if ($said === null) {
            return $else;
        }
        if (preg_match('/^\s*([+-]?\d+(?:\.\d+)?)\s*(mm|cm|in|pt|pc|pi|%)?\s*$/', $said, $m) !== 1) {
            return 0.0;
        }

        return (float) $m[1] * match ($m[2] ?? '') {
            'mm' => 72 / 25.4, 'cm' => 72 / 2.54, 'in' => 72, 'pt', '%' => 1, 'pc', 'pi' => 12, default => 1 / $parts
        };
    }

    /** @param  array<string, string>  $said  in points, or in parts of a letter (about ten points wide), which count more */
    private static function isIndentedFar(array $said): bool
    {
        $names = ['left', 'start', 'right', 'end', 'firstLine', 'hanging'];

        return self::isFar($said, $names) || self::isFar($said, array_map(static fn (string $name): string => $name.'Chars', $names), 10);
    }

    /**
     * @param  array<string, string>  $said
     * @param  list<string>  $names
     */
    private static function isFar(array $said, array $names, int $parts = 20): bool
    {
        foreach ($names as $name) {
            $at = self::points($said[$name] ?? null, $parts, 0.0);
            if ($at < self::LEFT || $at > self::RIGHT) {
                return true;
            }
        }

        return false;
    }

    private static function endsInDigit(string $text): bool
    {
        return preg_match('/\p{Nd}$/u', $text) === 1;
    }

    private static function startsWithDigit(string $text): bool
    {
        return preg_match('/^\p{Nd}/u', $text) === 1;
    }
}
