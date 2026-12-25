<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Generator;
use UnexpectedValueException;
use XMLReader;
use ZipArchive;

/**
 * The cells of an Excel file (.xlsx, .xlsm) with their places, so that a fact can say "Prices!B4". Code reads them alone:
 * a cell holds its number itself, so no model has to look. But a sheet can show something else than what stands in it (a
 * format that writes its own number, a formula that is worked out again when the file is opened), and it can hold what
 * nobody sees (hidden sheets, rows and columns, white letters, cells under a joined one). The first are not `exact`, the
 * second are `hidden` and not in the text.
 *
 * Files come from strangers, so this reads the few parts it needs itself, each up to a limit it measures: the library that
 * Filament brings (OpenSpout) makes a row as wide as the file says it is, and tells neither a cell's row nor what is hidden.
 *
 * Not read: notes, charts, text boxes, headers and footers. Not looked for: a picture that lies over cells, and what a rule
 * of the sheet ("conditional formatting") hides.
 */
final class SheetText
{
    /** More cells, words or bytes than this class reads. */
    public const TOO_LARGE = 'too_large';

    /** An Excel file from before 2007 (.xls): to be saved as .xlsx first. */
    public const OLD = 'old';

    private const PART_BYTES = 32 * 1024 * 1024;

    private const ALL_BYTES = 64 * 1024 * 1024;

    private const CELLS = 100_000;

    private const STRINGS = 250_000;

    private const SHEETS = 250;

    /** Excel's own limits: cell formats (fonts and fills are never more), columns, numbered colours. */
    private const FORMATS = 65_490;

    private const COLUMNS = 16_384;

    private const COLOURS = 256;

    private const JOINED = 100_000;

    /** What reading one file may take of PHP's memory: a server stops a request at 256 MB, and then nothing cleans up. */
    private const MEMORY = 96 * 1024 * 1024;

    /** All words together: as much as the text of a PDF may have. */
    private const WORDS_BYTES = 8 * 1024 * 1024;

    private const SECONDS = 8;

    /** Smaller letters (in points) are not for a person to read; a difference in red, green or blue (of 255) that an eye sees. */
    private const TINY = 3.0;

    /** Excel's largest letters, and the size of letters that nobody gave one. */
    private const HUGE = 409.0;

    private const SIZE = 11.0;

    /** The longest name of a part and the longest number format; Excel's own ones are shorter. */
    private const NAME_BYTES = 1024;

    private const CONTRAST = 20;

    /** A column narrower than this (in signs) shows nothing; what a column has when nobody says it, and its margin. */
    private const NARROW = 0.5;

    private const WIDTH = 9.14;

    private const MARGIN = 0.71;

    /** What the parts are written in (the usual form and the strict one); anything else in them is an addition, and skipped. */
    private const OWN = [
        'http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main',
        'http://schemas.openxmlformats.org/package/2006/relationships',
    ];

    /** The elements this class takes something from; found where it does not look, they make a part one with two ways. */
    private const READ = [
        'workbookPr', 'calcPr', 'sheets', 'sheet', 'Relationship', 'si', 'r', 't', 'rPr', 'color', 'sz', 'clrScheme', 'srgbClr', 'sysClr',
        'numFmts', 'numFmt', 'fonts', 'font', 'fills', 'fill', 'patternFill', 'fgColor', 'gradientFill', 'colors', 'indexedColors', 'rgbColor',
        'cellXfs', 'cellStyleXfs', 'xf', 'cellStyles', 'cellStyle', 'sheetView', 'sheetFormatPr', 'cols', 'col', 'sheetData', 'row', 'c', 'f', 'v', 'is',
        'mergeCells', 'mergeCell', 'conditionalFormatting', 'tableParts',
    ];

    /** What a sheet says of itself, in the order the format gives it. */
    private const TURNS = ['sheetViews/sheetView' => 1, 'worksheet/sheetFormatPr' => 2, 'cols/col' => 3, 'sheetData/row' => 4];

    /** What the look of a rule holds (`dxf`), and where newer rules bring theirs: it is no cell's own. */
    private const LOOK = ['font', 'fill', 'numFmt', 'color', 'sz', 'patternFill', 'fgColor', 'gradientFill'];

    private const NEWER = 'http://schemas.microsoft.com/office/spreadsheetml/2009/9/main';

    /** A part may ask here to take what stands in an unknown element as its own (`ProcessContent`). Excel writes none. */
    private const TWO_WAYS = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** What Excel itself writes in two ways, and what changes no cell: buttons and things from other programs. */
    private const BESIDE = ['controls', 'control', 'controlPr', 'oleObjects', 'oleObject', 'objectPr', 'anchor', 'drawing', 'legacyDrawing', 'picture'];

    /** The colours of a theme are drawings' own. */
    private const DRAWN = ['http://schemas.openxmlformats.org/drawingml/2006/main', 'http://purl.oclc.org/ooxml/drawingml/main'];

    private const BLACK = [0.0, 0.0, 0.0];

    private const WHITE = [255.0, 255.0, 255.0];

    /** Excel's 56 numbered colours; the first is number 8 in a file, and "Color 1" in a format. */
    private const PALETTE = '000000FFFFFFFF000000FF000000FFFFFF00FF00FF00FFFF800000008000000080808000800080008080C0C0C08080809999FF993366FFFFCCCCFFFF660066FF80800066CCCCCCFF'
        .'000080FF00FFFFFF0000FFFF8000808000000080800000FF00CCFFCCFFFFCCFFCCFFFF9999CCFFFF99CCCC99FFFFCC993366FF33CCCC99CC00FFCC00FF9900FF6600666699969696003366339966003300333300993300993366333399333333';

    private const NAMED = ['black' => 1, 'white' => 2, 'red' => 3, 'green' => 4, 'blue' => 5, 'yellow' => 6, 'magenta' => 7, 'cyan' => 8];

    /** A theme's colours in the order cells count them. */
    private const THEME = ['lt1', 'dk1', 'lt2', 'dk2', 'accent1', 'accent2', 'accent3', 'accent4', 'accent5', 'accent6', 'hlink', 'folHlink'];

    private const LINKS = ['http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'http://purl.oclc.org/ooxml/officeDocument/relationships'];

    private ZipArchive $zip;

    private float $end;

    private int $bytes = 0;

    private int $count = 0;

    private int $words = 0;

    private int $memory;

    /** @var list<string|array{text: string, inks: list<array{float, float, float}|null>, tiny: bool}> most have no colours of their own */
    private array $strings = [];

    /** @var list<array{code: string|null, ink: array{float, float, float}|null, paper: array{float, float, float}|null, tiny: bool, size: float}> */
    private array $styles = [];

    /** @var array<int, array{float, float, float}> the file's theme, by its number in a cell */
    private array $theme = [self::WHITE, self::BLACK];

    /** @var array<int, array{float, float, float}> the numbered colours */
    private array $palette = [];

    private bool $since1904 = false;

    /** Excel works every formula out again when it opens the file: what stands there may be old, or never was true. */
    private bool $worksOut = false;

    /** A part says something in two ways (mc:AlternateContent), and which one Excel takes, this class does not know. */
    private bool $twoWays = false;

    private function __construct()
    {
        foreach (str_split(self::PALETTE, 6) as $i => $colour) {
            $this->palette[$i + 8] = self::hex($colour);
        }
        // 0 to 7 are the first eight again; 64 and 65 are the letters' and the paper's own.
        $this->palette += array_combine(range(0, 7), array_slice($this->palette, 0, 8)) + [64 => self::BLACK, 65 => self::WHITE];
    }

    public static function read(string $bytes): SheetFile
    {
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            // One kind of box for two things: a file from before 2007, and a new one that is locked.
            return new SheetFile(str_contains($bytes, (string) mb_convert_encoding('EncryptedPackage', 'UTF-16LE')) ? PopplerTool::PASSWORD : self::OLD);
        }
        $path = str_starts_with($bytes, "PK\x03\x04") ? tempnam(sys_get_temp_dir(), 'el-xlsx-') : false;
        if ($path === false) {
            return new SheetFile(PopplerTool::BROKEN);
        }
        $errors = libxml_use_internal_errors(true);
        $reader = new self;
        $reader->zip = new ZipArchive;
        $reader->end = microtime(true) + self::SECONDS;
        $reader->memory = memory_get_usage() + self::MEMORY;
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes) || $reader->zip->open($path, ZipArchive::RDONLY) !== true) {
                return new SheetFile(PopplerTool::BROKEN);
            }
            // Open, it stays readable without its name: so nothing that stops PHP can leave the customer's file behind.
            unlink($path);
            try {
                return new SheetFile(PopplerTool::OK, $reader->cells());
            } finally {
                $reader->zip->close();
            }
        } catch (UnexpectedValueException $stopped) {
            return new SheetFile($stopped->getMessage());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    /** A cell's words in one line, without a sign that is not to be seen, and without the mark of a page or a sheet. */
    public static function line(string $text): string
    {
        $text = (string) preg_replace('/[\p{Cc}\s\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', mb_scrub($text, 'UTF-8'));

        return trim((string) preg_replace('/={2,}(\s*(?:Page|Sheet)\b)/iu', '=$1', $text));
    }

    /** Looked at again and again while something is read: the time and the memory. */
    private function inLimits(): void
    {
        if (microtime(true) > $this->end) {
            self::stop(PopplerTool::TOO_SLOW);
        }
        if (memory_get_usage() > $this->memory) {
            self::stop(self::TOO_LARGE);
        }
    }

    private static function stop(string $state): never
    {
        throw new UnexpectedValueException($state);
    }

    /** @return list<SheetCell> */
    private function cells(): array
    {
        $book = self::only($this->links('_rels/.rels', ''), 'officeDocument') ?? self::stop(PopplerTool::BROKEN);
        $links = $this->links(dirname($book).'/_rels/'.basename($book).'.rels', dirname($book));
        $sheets = [];
        foreach ($this->elements($this->part($book)) as $parent => $xml) {
            if ($xml->localName === 'workbookPr') {
                $this->since1904 = self::yes($xml->getAttribute('date1904'));
            } elseif ($xml->localName === 'calcPr') {
                $this->worksOut = self::yes($xml->getAttribute('fullCalcOnLoad'));
            } elseif ($xml->localName === 'sheet' && $parent === 'sheets') {
                $link = $links[$xml->getAttributeNs('id', self::LINKS[0]) ?? $xml->getAttributeNs('id', self::LINKS[1]) ?? ''] ?? null;
                $name = (string) $xml->getAttribute('name');
                $key = mb_strtolower($name);
                if ($link === null || $name === '' || isset($sheets[$key]) || count($sheets) === self::SHEETS) {
                    self::stop(PopplerTool::BROKEN);
                }
                // A sheet that is one chart has no cells.
                $sheets[$key] = $link['type'] !== 'worksheet' ? null
                    : ['name' => $name, 'part' => $link['part'], 'hidden' => ! in_array($xml->getAttribute('state'), [null, '', 'visible'], true)];
            }
        }
        // In this order: styles count the theme's colours, and words the styles' own numbered ones.
        if (($part = self::only($links, 'theme')) !== null) {
            $this->theme($part);
        }
        if (($part = self::only($links, 'styles')) !== null) {
            $this->styles = $this->styles($part);
        }
        if (($part = self::only($links, 'sharedStrings')) !== null) {
            $this->strings = $this->strings($part);
        }
        $cells = [];
        $twoWays = $this->twoWays;
        foreach (array_filter($sheets) as $sheet) {
            $this->twoWays = $twoWays;
            $rows = $this->sheet($sheet['part'], $sheet['hidden']);
            foreach ($rows as $row => $columns) {
                foreach ($columns as $column => $cell) {
                    $cells[] = new SheetCell($sheet['name'], self::columnName($column).$row, $cell['kind'], $cell['text'], $cell['value'], $cell['exact'] && ! $this->twoWays, $cell['hidden']);
                }
                unset($rows[$row]);
            }
            $this->inLimits();
        }

        return $cells;
    }

    /**
     * The one part of a kind. With two of them nobody knows which one Excel takes.
     *
     * @param  array<string, array{type: string, part: string}>  $links
     */
    private static function only(array $links, string $type): ?string
    {
        $parts = array_values(array_filter($links, fn (array $link): bool => $link['type'] === $type));
        if (count($parts) > 1) {
            self::stop(PopplerTool::BROKEN);
        }

        return $parts[0]['part'] ?? null;
    }

    /** One part of the file, unpacked; never more of it than the limits, whatever size it says it has. */
    private function part(string $name): string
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
            self::stop(self::TOO_LARGE);
        }

        return $part;
    }

    /**
     * The elements of a part in their order, each with the name of the one around it.
     *
     * @param  list<string>  $own  what the part is written in
     * @return Generator<string, XMLReader>
     */
    private function elements(string $part, array $own = self::OWN): Generator
    {
        $xml = $part === '' ? false : XMLReader::XML($part, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $xml instanceof XMLReader) {
            self::stop(PopplerTool::BROKEN);
        }
        $names = [];
        $more = $xml->read();
        for ($n = 1; $more; $n++) {
            // No Excel file has one; it could make words out of nothing.
            if ($xml->nodeType === XMLReader::DOC_TYPE) {
                self::stop(PopplerTool::BROKEN);
            }
            if ($n % 500 === 0) {
                $this->inLimits();
            }
            if ($xml->nodeType === XMLReader::ELEMENT) {
                $this->asked($xml);
                if (! in_array($xml->namespaceURI, $own, true)) {
                    $this->pass($xml, $own, ($names[$xml->depth - 1] ?? '') === 'ext' && ($names[$xml->depth - 2] ?? '') === 'extLst');
                    $more = $xml->read();

                    continue;
                }
                $names[$xml->depth] = $xml->localName;
                yield $xml->depth === 0 ? '' : $names[$xml->depth - 1] => $xml;
            }
            $more = $xml->read();
        }
        $bad = array_filter(libxml_get_errors(), fn ($error): bool => $error->level >= LIBXML_ERR_ERROR);
        $xml->close();
        if ($bad !== []) {
            self::stop(PopplerTool::BROKEN);
        }
    }

    /**
     * Goes behind an element that is not written in the part's own language. What stands in it can still count for Excel
     * (mc:AlternateContent holds the same thing in two ways): then `twoWays`.
     *
     * @param  list<string>  $own
     * @param  bool  $added  it stands where Excel puts what newer versions bring (extLst/ext)
     */
    private function pass(XMLReader $xml, array $own, bool $added): void
    {
        $depth = $xml->depth;
        if ($xml->isEmptyElement) {
            return;
        }
        $either = $xml->localName === 'AlternateContent';
        $look = null;
        for ($n = 1; $xml->read() && $xml->depth > $depth; $n++) {
            if ($n % 500 === 0) {
                $this->inLimits();
            }
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $this->asked($xml);
            $either = $either || $xml->localName === 'AlternateContent';
            $look = $look !== null && $xml->depth > $look ? $look : null;
            $mine = in_array($xml->namespaceURI, $own, true);
            if ($mine && ($either ? ! in_array($xml->localName, self::BESIDE, true)
                : in_array($xml->localName, self::READ, true) && ! ($look !== null && in_array($xml->localName, self::LOOK, true)))) {
                $this->twoWays = true;
            }
            // The look a newer rule gives (its font, its fill) is no cell's own.
            if ($added && $xml->localName === 'dxf' && ($mine || $xml->namespaceURI === self::NEWER)) {
                $look ??= $xml->depth;
            }
        }
    }

    /** With `mc:ProcessContent` an unknown element counts by what stands in it, wherever it is: nothing is sure then. */
    private function asked(XMLReader $xml): void
    {
        if ($xml->hasAttributes && $xml->getAttributeNs('ProcessContent', self::TWO_WAYS) !== null) {
            $this->twoWays = true;
        }
    }

    /** The words of an element that holds nothing but words, and no more of them than one file may have. */
    private function said(XMLReader $xml): string
    {
        if ($xml->isEmptyElement) {
            return '';
        }
        $said = '';
        $depth = $xml->depth;
        while ($xml->read() && $xml->depth > $depth) {
            if ($xml->nodeType === XMLReader::ELEMENT) {
                self::stop(PopplerTool::BROKEN);
            }
            if (in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                if (strlen($said) + strlen($xml->value) > self::WORDS_BYTES) {
                    self::stop(self::TOO_LARGE);
                }
                $said .= $xml->value;
            }
        }

        return $said;
    }

    /**
     * What a part points to: by the name of the link, its kind and the part.
     *
     * @return array<string, array{type: string, part: string}>
     */
    private function links(string $name, string $folder): array
    {
        $links = [];
        foreach ($this->elements($this->part(ltrim($name, './'))) as $xml) {
            if ($xml->localName !== 'Relationship' || $xml->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $target = (string) $xml->getAttribute('Target');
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
            $id = (string) $xml->getAttribute('Id');
            if (isset($links[$id])) {
                self::stop(PopplerTool::BROKEN);
            }
            $links[$id] = ['type' => basename((string) $xml->getAttribute('Type')), 'part' => implode('/', $steps)];
        }

        return $links;
    }

    /**
     * The words that cells share, each as one line (once here, not for each cell that has them).
     *
     * @return list<string|array{text: string, inks: list<array{float, float, float}|null>, tiny: bool}>
     */
    private function strings(string $name): array
    {
        $strings = [];
        $none = ['text' => '', 'inks' => [], 'tiny' => false];
        $string = null;
        $bytes = 0;
        $keep = function () use (&$strings, &$string): void {
            if ($string !== null) {
                $words = self::unescaped($string['text']);
                if (self::turns($words)) {
                    $string['inks'][] = null;
                }
                $string['text'] = self::line($words);
                $strings[] = $string['inks'] === [] && ! $string['tiny'] ? $string['text'] : $string;
            }
        };
        foreach ($this->elements($this->part($name)) as $parent => $xml) {
            if ($xml->localName === 'si' && $parent === 'sst') {
                $keep();
                if (count($strings) === self::STRINGS) {
                    self::stop(self::TOO_LARGE);
                }
                $string = $none;
            } elseif ($string !== null && $xml->localName === 't' && ($parent === 'si' || $parent === 'r')) {
                // (rPh holds how a word is spoken: no part of it.)
                $words = $this->said($xml);
                if (($bytes += strlen($words)) > self::WORDS_BYTES) {
                    self::stop(self::TOO_LARGE);
                }
                $string['text'] .= $words;
            } elseif ($string !== null && $parent === 'rPr') {
                $this->letters($xml, $string);
            }
        }
        $keep();

        return $strings;
    }

    /** Words as they are meant in the file: _x000A_ is an end of line. */
    private static function unescaped(string $text): string
    {
        return (string) preg_replace_callback('/_x([0-9a-f]{4})_/i', fn (array $m): string => (string) mb_chr((int) hexdec($m[1]), 'UTF-8'), $text);
    }

    /** One of the two signs that force the order of what follows: 1005 is drawn as 5001. line() takes them away, so this is asked before. */
    private static function turns(string $words): bool
    {
        return preg_match('/[\x{202D}\x{202E}]/u', $words) !== 0;
    }

    /**
     * What a mark of some letters inside a cell says of their colour and size, added to the cell's.
     *
     * @param  array{inks: list<array{float, float, float}|null>, tiny: bool, ...}  $cell
     */
    private function letters(XMLReader $xml, array &$cell): void
    {
        if ($xml->localName === 'color') {
            $ink = $this->colour(self::told($xml), self::BLACK);
            // One colour that is not known, or a few that are: more of them change nothing (`null` makes a cell not exact).
            if (! in_array($ink, $cell['inks'], true)) {
                count($cell['inks']) < self::COLOURS ? $cell['inks'][] = $ink : $cell['inks'][0] = null;
            }
        } elseif ($xml->localName === 'sz' && (float) $xml->getAttribute('val') < self::TINY) {
            $cell['tiny'] = true;
        }
    }

    /** The colours of the file's theme. */
    private function theme(string $name): void
    {
        $at = false;
        foreach ($this->elements($this->part($name), self::DRAWN) as $parent => $xml) {
            if ($parent === 'clrScheme') {
                $at = array_search($xml->localName, self::THEME, true);
            } elseif ($at !== false && $parent === self::THEME[$at] && in_array($xml->localName, ['srgbClr', 'sysClr'], true)) {
                $system = ['window' => 'FFFFFF', 'windowText' => '000000'][(string) $xml->getAttribute('val')] ?? null;
                $hex = $xml->localName === 'srgbClr' ? $xml->getAttribute('val') : ($system ?? $xml->getAttribute('lastClr'));
                unset($this->theme[$at]);
                if (preg_match('/^[0-9a-f]{6}$/i', (string) $hex) === 1) {
                    $this->theme[$at] = self::hex((string) $hex);
                }
            }
        }
    }

    /**
     * What the cells' styles say about their number format, and the colour of letters and paper (null: not known).
     *
     * @return list<array{code: string|null, ink: array{float, float, float}|null, paper: array{float, float, float}|null, tiny: bool, size: float}>
     */
    private function styles(string $name): array
    {
        $codes = $fonts = $fills = $cells = $own = $bases = $normals = [];
        $solid = false;
        $in = '';
        foreach ($this->elements($this->part($name)) as $parent => $xml) {
            $is = $parent.'/'.$xml->localName;
            $in = $parent === 'styleSheet' ? $xml->localName : $in;
            // The part of the rules and the tables (dxfs) has fonts and fills too: they are no cell's.
            if (! in_array($in, ['numFmts', 'fonts', 'fills', 'cellStyleXfs', 'cellXfs', 'cellStyles', 'colors'], true)) {
                continue;
            }
            if (max(count($codes), count($fonts), count($fills), count($cells), count($bases), count($normals)) > self::FORMATS || count($own) > self::COLOURS) {
                self::stop(self::TOO_LARGE);
            }
            if ($is === 'numFmts/numFmt') {
                $code = (string) $xml->getAttribute('formatCode');
                if (strlen($code) > self::NAME_BYTES) {
                    self::stop(PopplerTool::BROKEN);
                }
                $codes[(int) $xml->getAttribute('numFmtId')] = $code;
            } elseif ($is === 'fonts/font') {
                $fonts[] = ['ink' => null, 'size' => null];
            } elseif ($is === 'font/color' && $fonts !== []) {
                $fonts[array_key_last($fonts)]['ink'] = self::told($xml);
            } elseif ($is === 'font/sz' && $fonts !== []) {
                $fonts[array_key_last($fonts)]['size'] = (float) $xml->getAttribute('val');
            } elseif ($is === 'fills/fill') {
                $fills[] = ['known' => true, 'told' => null];
            } elseif ($is === 'fill/patternFill' && $fills !== []) {
                // A pattern of two colours: nobody knows how it looks behind letters.
                $solid = $xml->getAttribute('patternType') === 'solid';
                $fills[array_key_last($fills)]['known'] = in_array($xml->getAttribute('patternType'), [null, 'none'], true);
            } elseif ($is === 'patternFill/fgColor' && $fills !== [] && $solid) {
                $fills[array_key_last($fills)] = ['known' => true, 'told' => self::told($xml)];
            } elseif ($is === 'fill/gradientFill' && $fills !== []) {
                $fills[array_key_last($fills)]['known'] = false;
            } elseif ($is === 'cellXfs/xf') {
                $cells[] = [(int) $xml->getAttribute('numFmtId'), (int) $xml->getAttribute('fontId'), (int) $xml->getAttribute('fillId')];
            } elseif ($is === 'cellStyleXfs/xf') {
                $bases[] = (int) $xml->getAttribute('fontId');
            } elseif ($is === 'cellStyles/cellStyle' && $xml->getAttribute('builtinId') === '0') {
                $normals[] = (int) $xml->getAttribute('xfId');
            } elseif ($is === 'indexedColors/rgbColor') {
                $own[] = self::told($xml);
            }
        }
        foreach ($own as $i => $told) {
            $this->palette[$i] = $this->colour($told, self::BLACK) ?? self::BLACK;
        }
        $styles = [];
        // A column's width counts the signs of the "Normal" style's font. Not told which one that is: the smallest, so that
        // a number needs rather too much room than too little.
        $sizes = array_filter(array_column($fonts, 'size'), fn (?float $size): bool => $size !== null && $size >= 1 && $size <= self::HUGE);
        $normal = count($normals) === 1 ? ($fonts[$bases[$normals[0]] ?? -1]['size'] ?? null) : null;
        $normal = in_array($normal, $sizes, true) ? $normal : min([self::SIZE, ...$sizes]);
        foreach ($cells as [$format, $font, $fill]) {
            $font = $fonts[$font] ?? ['ink' => null, 'size' => null];
            $fill = $fills[$fill] ?? ['known' => true, 'told' => null];
            $styles[] = [
                'code' => $codes[$format] ?? SheetFormat::builtIn($format),
                'ink' => $this->colour($font['ink'], self::BLACK),
                'paper' => $fill['known'] ? $this->colour($fill['told'], self::WHITE) : null,
                'tiny' => $font['size'] !== null && ! ($font['size'] >= self::TINY && $font['size'] <= self::HUGE),
                'size' => ($font['size'] ?? max(self::SIZE, $normal)) / $normal,
            ];
        }

        return $styles;
    }

    /** @return array{string, string, float} how a colour is told (rgb, theme, indexed, auto), its value and its tint */
    private static function told(XMLReader $xml): array
    {
        foreach (['rgb', 'theme', 'indexed'] as $way) {
            if ($xml->getAttribute($way) !== null) {
                return [$way, (string) $xml->getAttribute($way), max(-1.0, min(1.0, (float) $xml->getAttribute('tint')))];
            }
        }

        return ['auto', '', 0.0];
    }

    /**
     * A colour as red, green and blue (0 to 255); null when it is one nobody told us.
     *
     * @param  array{string, string, float}|null  $told
     * @param  array{float, float, float}  $auto
     * @return array{float, float, float}|null
     */
    private function colour(?array $told, array $auto): ?array
    {
        [$way, $value, $tint] = $told ?? ['auto', '', 0.0];
        $colour = match ($way) {
            'rgb' => preg_match('/^(?:[0-9a-f]{2})?[0-9a-f]{6}$/i', $value) === 1 ? self::hex(substr($value, -6)) : null,
            'theme' => $this->theme[(int) $value] ?? null,
            'indexed' => $this->palette[(int) $value] ?? null,
            default => $auto,
        };

        return $colour === null || $tint === 0.0 ? $colour
            : array_map(fn (float $part): float => $tint < 0 ? $part * (1 + $tint) : $part + (255 - $part) * $tint, $colour);
    }

    /** @return array{float, float, float} */
    private static function hex(string $hex): array
    {
        return [(float) hexdec(substr($hex, 0, 2)), (float) hexdec(substr($hex, 2, 2)), (float) hexdec(substr($hex, 4, 2))];
    }

    /**
     * Whether an eye can not tell two colours apart; null when one of them is not known.
     *
     * @param  array{float, float, float}|null  $ink
     * @param  array{float, float, float}|null  $paper
     */
    private static function same(?array $ink, ?array $paper): ?bool
    {
        return $ink === null || $paper === null ? null : max(abs($ink[0] - $paper[0]), abs($ink[1] - $paper[1]), abs($ink[2] - $paper[2])) < self::CONTRAST;
    }

    /**
     * A sheet's cells by row and column (1-based).
     *
     * @return array<int, array<int, array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool}>>
     */
    private function sheet(string $name, bool $hidden): array
    {
        $rows = $joined = $doubts = $needs = [];
        // The columns' widths as the sheet gives them, 0 for a hidden one; the others have the sheet's own.
        $widths = [];
        [$width, $height] = [self::WIDTH, null];
        [$row, $column] = [0, 0];
        $rowAway = $allAway = $formulas = $rules = false;
        $cell = null;
        $keep = function () use (&$rows, &$row, &$column, &$cell, &$doubts, &$needs, &$widths, &$width, &$rowAway, &$formulas, $hidden): void {
            // Most cells of a sheet are empty: a colour, a border.
            if ($cell === null || ($cell['value'] ?? '') === '' && ($cell['words'] ?? '') === '' && ! $cell['formula']) {
                $cell = null;

                return;
            }
            // Counted before anything is done with it.
            $this->words += strlen((string) $cell['value']) + strlen((string) $cell['words']);
            if (++$this->count > self::CELLS || $this->words > self::WORDS_BYTES) {
                self::stop(self::TOO_LARGE);
            }
            $read = $this->cell($cell, $formulas);
            $cell = null;
            if ($read === null) {
                return;
            }
            if (($this->words += strlen($read['text'])) > self::WORDS_BYTES) {
                self::stop(self::TOO_LARGE);
            }
            if ($read['white']) {
                $doubts[] = [$row, $column];
            }
            $room = $widths[$column] ?? $width;
            if (in_array($read['kind'], [SheetCell::NUMBER, SheetCell::DATE], true) && $read['wide'] > $room - self::MARGIN) {
                $needs[$row][$column] = $read['wide'];
            }
            unset($read['white'], $read['wide']);
            $read['hidden'] = $read['hidden'] || $hidden || $rowAway || $room < self::NARROW;
            $rows[$row][$column] = $read;
        };
        $told = 0;
        foreach ($this->elements($this->part($name)) as $parent => $xml) {
            $place = $parent.'/'.$xml->localName;
            // The format has one order: how the sheet looks, its sizes (once), its columns, its rows. A setting that comes
            // after its turn would be too late for what was read before it.
            $turn = self::TURNS[$place] ?? $told;
            if ($turn < $told || ($turn === $told && $place === 'worksheet/sheetFormatPr')) {
                self::stop(PopplerTool::BROKEN);
            }
            $told = $turn;
            switch ($place) {
                case 'sheetViews/sheetView':
                    // A sheet that is open in two windows has two of these.
                    $formulas = $formulas || self::yes($xml->getAttribute('showFormulas'));
                    break;
                case 'worksheet/sheetFormatPr':
                    $allAway = self::yes($xml->getAttribute('zeroHeight'));
                    $height = $xml->getAttribute('defaultRowHeight');
                    $width = self::size($xml->getAttribute('defaultColWidth')) ?? (self::size($xml->getAttribute('baseColWidth')) ?? self::WIDTH - self::MARGIN) + self::MARGIN;
                    break;
                case 'cols/col':
                    [$from, $to] = [(int) $xml->getAttribute('min'), (int) $xml->getAttribute('max')];
                    if ($from < 1 || $to < $from || $to > self::COLUMNS) {
                        self::stop(PopplerTool::BROKEN);
                    }
                    $wide = self::yes($xml->getAttribute('hidden')) ? 0.0 : (self::size($xml->getAttribute('width')) ?? $width);
                    for ($c = $from; $c <= $to; $c++) {
                        // A column told twice: which one Excel takes, nobody knows. (It also ends this list.)
                        isset($widths[$c]) ? self::stop(PopplerTool::BROKEN) : $widths[$c] = $wide;
                    }
                    break;
                case 'sheetData/row':
                    $keep();
                    $next = $xml->getAttribute('r') === null ? $row + 1 : (int) $xml->getAttribute('r');
                    if ($next <= $row || $next > 1_048_576) {
                        self::stop(PopplerTool::BROKEN);
                    }
                    [$row, $column] = [$next, 0];
                    $shown = $xml->getAttribute('hidden');
                    $tall = self::size($xml->getAttribute('ht') ?? $height);
                    $rowAway = self::yes($shown) || ($tall !== null && $tall < self::TINY) || ($allAway && $shown === null);
                    break;
                case 'row/c':
                    $keep();
                    $at = $xml->getAttribute('r');
                    [$inRow, $next] = $at === null ? [$row, $column + 1] : self::at($at);
                    // Two cells in one place, or a cell in another row than its own: which one Excel shows, nobody knows.
                    if ($inRow !== $row || $next <= $column || $next > self::COLUMNS) {
                        self::stop(PopplerTool::BROKEN);
                    }
                    $column = $next;
                    $cell = ['type' => $xml->getAttribute('t') ?? 'n', 'style' => (int) $xml->getAttribute('s'), 'formula' => false, 'value' => null, 'words' => null, 'inks' => [], 'tiny' => false];
                    break;
                case 'c/f':
                    $cell === null ?: $cell['formula'] = true;
                    break;
                case 'c/v':
                    $cell === null ?: $cell['value'] = $this->said($xml);
                    break;
                case 'is/t':
                case 'r/t':
                    $words = $this->said($xml);
                    if ($cell !== null) {
                        if (strlen($words) + strlen((string) $cell['words']) > self::WORDS_BYTES) {
                            self::stop(self::TOO_LARGE);
                        }
                        $cell['words'] .= $words;
                    }
                    break;
                case 'rPr/color':
                case 'rPr/sz':
                    if ($cell !== null) {
                        $this->letters($xml, $cell);
                    }
                    break;
                case 'mergeCells/mergeCell':
                    $ends = explode(':', (string) $xml->getAttribute('ref'), 3);
                    if (count($ends) > 2) {
                        self::stop(PopplerTool::BROKEN);
                    }
                    $joined[] = [...self::at($ends[0]), ...self::at($ends[1] ?? $ends[0])];
                    if (count($joined) > self::JOINED) {
                        self::stop(self::TOO_LARGE);
                    }
                    break;
                case 'worksheet/conditionalFormatting':
                case 'worksheet/tableParts':
                    $rules = true;
                    break;
            }
        }
        $keep();
        foreach ($doubts as [$r, $c]) {
            // White letters without a colour behind them: a table's own band or a rule may still make them seen.
            $rows[$r][$c][$rules ? 'exact' : 'hidden'] = ! $rules;
        }

        foreach ($joined as [$top, $left, $bottom, $right]) {
            $this->inLimits();
            // A joined cell has the width of all its columns.
            if (isset($needs[$top][$left])) {
                for ([$room, $c] = [-self::MARGIN, $left]; $c <= min($right, self::COLUMNS); $c++) {
                    $room += $widths[$c] ?? $width;
                }
                if ($needs[$top][$left] <= $room) {
                    unset($needs[$top][$left]);
                }
            }
            $this->cover($rows, $top, $left, $bottom, $right);
        }
        // A number that does not fit shows as ####, or with fewer digits.
        foreach ($needs as $r => $columns) {
            foreach (array_keys($columns) as $c) {
                $rows[$r][$c]['exact'] = false;
            }
        }

        return $rows;
    }

    /**
     * Hides the cells that lie under a joined one: only its first cell is seen.
     *
     * @param  array<int, array<int, array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool}>>  $rows
     */
    private function cover(array &$rows, int $top, int $left, int $bottom, int $right): void
    {
        foreach ($bottom - $top < count($rows) ? range($top, max($top, $bottom)) : array_keys($rows) as $r) {
            foreach ($r < $top || $r > $bottom ? [] : ($rows[$r] ?? []) as $c => $cell) {
                if ($c >= $left && $c <= $right && ($r !== $top || $c !== $left)) {
                    $rows[$r][$c]['hidden'] = true;
                }
            }
        }
    }

    /**
     * What a cell shows, null for an empty one; `white` when its letters have the colour of paper that no style coloured,
     * `wide` how many signs of room it takes.
     *
     * @param  array{type: string, style: int, formula: bool, value: string|null, words: string|null, inks: list<array{float, float, float}|null>, tiny: bool}  $cell
     * @return array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool, white: bool, wide: float}|null
     */
    private function cell(array $cell, bool $formulas): ?array
    {
        $style = $this->styles[$cell['style']] ?? ['code' => 'General', 'ink' => self::BLACK, 'paper' => self::WHITE, 'tiny' => false, 'size' => 1.0];
        $raw = $cell['value'];
        $marks = $cell;
        if ($cell['type'] === 's' && $raw !== null) {
            $marks = $this->strings[(int) $raw] ?? self::stop(PopplerTool::BROKEN);
            $marks = is_string($marks) ? ['text' => $marks, 'inks' => [], 'tiny' => false] : $marks;
            $words = $marks['text'];
        } else {
            $words = $cell['type'] === 'inlineStr' ? $cell['words'] : ($cell['type'] === 'str' ? $raw : null);
            if ($words !== null) {
                $words = self::unescaped($words);
                if (self::turns($words)) {
                    $marks['inks'][] = null;
                }
                $words = self::line($words);
            }
        }
        $other = fn (string $kind, string $text, bool $exact = true): array => ['kind' => $kind, 'text' => $text, 'value' => null, 'exact' => $exact, 'hidden' => false, 'colour' => null];
        if ($words !== null) {
            $shows = SheetFormat::forWords($style['code']);
            $read = $words === '' ? null : ['colour' => $shows['colour']] + $other(SheetCell::TEXT, $words, $shows['exact']);
        } elseif ($raw === null || $raw === '') {
            $read = $cell['formula'] ? $other(SheetCell::OTHER, '?', false) : null;
        } else {
            $read = match ($cell['type']) {
                'b' => $other(SheetCell::OTHER, self::yes($raw) ? 'TRUE' : 'FALSE'),
                'e' => $other(SheetCell::OTHER, self::line($raw), false),
                'd' => preg_match('/^(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d)(?::\d\d(?:\.\d+)?)?Z?)?$/', $raw, $m) === 1
                    ? $other(SheetCell::DATE, $m[1].(in_array($m[2] ?? '00:00', ['', '00:00'], true) ? '' : ' '.$m[2])) : self::stop(PopplerTool::BROKEN),
                default => is_numeric($raw) && is_finite((float) $raw) ? SheetFormat::show((float) $raw, $style['code'], $this->since1904) : self::stop(PopplerTool::BROKEN),
            };
        }
        if ($read === null) {
            return null;
        }
        // A format can give a number its own colour: [White], [Color 12].
        $ink = $read['colour'] === null ? $style['ink'] : ($this->palette[7 + (self::NAMED[$read['colour']] ?? (int) substr($read['colour'], 5))] ?? null);
        $same = self::same($ink, $style['paper']);
        $white = $same === true && $style['paper'] === self::WHITE;
        // Some letters of the cell in the paper's colour or tiny: what the person reads is less than what stands there.
        $part = $marks['tiny'] || array_filter($marks['inks'], fn (?array $ink): bool => self::same($ink, $style['paper']) !== false) !== [];
        // A colour nobody told us (`same` is null) can be the paper's: then the person looks.
        $exact = $read['exact'] && $same !== null && ! $part && ! self::turns(self::unescaped((string) $style['code'])) && ! ($cell['formula'] && ($formulas || $this->worksOut));
        $wide = $read['signs'] ?? self::wide($read['text']);
        unset($read['colour'], $read['signs']);

        return ['exact' => $exact, 'hidden' => $read['hidden'] || $style['tiny'] || ($same === true && ! $white), 'white' => $white, 'wide' => $wide * $style['size']] + $read;
    }

    /** About how many digits wide a text is: a comma and a space are half a digit, a capital letter is a little more. */
    private static function wide(string $text): float
    {
        return mb_strlen($text) - 0.5 * preg_match_all('/[.,:;\' ]/', $text) + 0.1 * preg_match_all('/[A-Z]/', $text);
    }

    private static function yes(?string $value): bool
    {
        return $value === '1' || $value === 'true';
    }

    /** A width or a height; null when the file does not say it. */
    private static function size(?string $size): ?float
    {
        return $size === null ? null : (float) $size;
    }

    /** @return array{int, int} the row and the column (1-based) of a place such as B4 */
    private static function at(string $place): array
    {
        if (preg_match('/^([A-Z]{1,3})([1-9]\d{0,6})$/', $place, $m) !== 1) {
            self::stop(PopplerTool::BROKEN);
        }
        $column = 0;
        foreach (str_split($m[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }

        return [(int) $m[2], $column];
    }

    private static function columnName(int $column): string
    {
        for ($out = ''; $column > 0; $column = intdiv($column - 1, 26)) {
            $out = chr(65 + ($column - 1) % 26).$out;
        }

        return $out;
    }
}
