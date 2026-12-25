<?php
declare(strict_types=1);

namespace App\Services\Pdf;

/**
 * Minimal, dependency-free PDF 1.4 writer (A4, points, origin top-left for callers).
 *
 * - Standard Type1 fonts Helvetica / -Bold / -Oblique / -BoldOblique with WinAnsiEncoding (no embedding).
 *   Text is converted from UTF-8 to WinAnsi; characters outside it are transliterated (₹ → "Rs.", smart quotes →
 *   plain quotes) or replaced by "?", so any input produces a valid file.
 * - Word wrapping measured with the real Helvetica AFM glyph widths, rich text runs (regular / bold / italic),
 *   automatic page breaks (flow cursor), "Page x of y" footer.
 * - Lines, rectangles, RGB colours; PNG (8-bit grey / RGB / alpha, palette; non-interlaced) and JPEG images.
 *   PNG alpha becomes an SMask. Images it cannot handle are skipped (image() returns false), never fatal.
 * - Page content streams are left uncompressed (small, and text stays searchable in tests); images use FlateDecode.
 */
final class PdfWriter
{
    public const PAGE_W = 595.28;
    public const PAGE_H = 841.89;

    /** Font style => [resource name, BaseFont, width table key]. */
    private const FONTS = [
        'R' => ['F1', 'Helvetica', 'R'],
        'B' => ['F2', 'Helvetica-Bold', 'B'],
        'I' => ['F3', 'Helvetica-Oblique', 'R'],
        'BI' => ['F4', 'Helvetica-BoldOblique', 'B'],
    ];

    /** AFM advance widths (1/1000 em) of WinAnsi codes 32..255. Oblique variants share the upright widths. */
    private const WIDTHS_R = '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,'
        . '556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,'
        . '1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,'
        . '667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,'
        . '333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,'
        . '556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,350,'
        . '556,350,222,556,333,1000,556,556,333,1000,667,333,1000,350,611,350,'
        . '350,222,222,333,333,350,556,1000,333,1000,500,333,944,350,500,667,'
        . '278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,'
        . '400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,'
        . '667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,'
        . '722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,'
        . '556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,'
        . '556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500';
    private const WIDTHS_B = '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,'
        . '556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,'
        . '975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,'
        . '667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,'
        . '333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,'
        . '611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,350,'
        . '556,350,278,556,500,1000,556,556,333,1000,667,333,1000,350,611,350,'
        . '350,278,278,500,500,350,556,1000,333,1000,556,333,944,350,500,667,'
        . '278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,'
        . '400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,'
        . '722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,'
        . '722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,'
        . '556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,'
        . '611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556';

    /** Unicode code points of WinAnsi 0x80..0x9F (curly quotes deliberately excluded: they become plain quotes). */
    private const WIN_ANSI_HIGH = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87,
        0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2022 => 0x95,
        0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C,
        0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    /** Transliterations of common characters outside WinAnsi. */
    private const TRANSLIT = [
        0x20B9 => 'Rs.', 0x20A8 => 'Rs.', 0x20A6 => 'N', 0x20B1 => 'P', 0x20BD => 'RUB', 0x20A9 => 'W', 0x20BA => 'TL',
        0x2018 => "'", 0x2019 => "'", 0x201B => "'", 0x2032 => "'", 0x201C => '"', 0x201D => '"', 0x201F => '"', 0x2033 => '"',
        0x2212 => '-', 0x2010 => '-', 0x2011 => '-', 0x2012 => '-', 0x2015 => '-', 0x2043 => '-',
        0x2002 => ' ', 0x2003 => ' ', 0x2009 => ' ', 0x200A => ' ', 0x202F => ' ', 0x205F => ' ', 0x3000 => ' ',
        0x200B => '', 0x200C => '', 0x200D => '', 0xFEFF => '',
        0x2192 => '->', 0x2190 => '<-', 0x2194 => '<->', 0x21D2 => '=>', 0x2264 => '<=', 0x2265 => '>=', 0x2260 => '!=',
        0x2713 => 'v', 0x2714 => 'v', 0x2717 => 'x', 0x2718 => 'x', 0x2219 => "\xB7", 0x25CF => "\x95",
    ];

    /** @var array<string, int[]> */
    private static array $widths = [];

    private string $title;
    private float $margin = 45.0;
    private float $topMargin = 45.0;
    private float $bottomMargin = 55.0;

    /** @var string[] content stream of each page */
    private array $pages = [];
    private int $page = -1;
    /** @var array<int, array{w: int, h: int, dict: string, data: string, smask: ?string}> */
    private array $images = [];
    /** @var array<int, int[]> images used per page */
    private array $pageImages = [];

    private string $font = 'R';
    private float $size = 10.0;
    private array $textColor = [0.1, 0.1, 0.1];

    /** Flow cursor (distance from the top of the page, points). */
    public float $y = 45.0;

    /** @var null|callable(PdfWriter): void runs after an automatic page break (e.g. repeat a table header) */
    private $onPageBreak = null;
    private string $footerLeft = '';
    private bool $pageNumbers = true;

    public function __construct(string $title = '', float $margin = 45.0)
    {
        $this->title = $title;
        $this->margin = $margin;
        $this->topMargin = $margin;
    }

    // ------------------------------------------------------------------ page & state

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->page = count($this->pages) - 1;
        $this->pageImages[$this->page] = [];
        $this->y = $this->topMargin;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function margin(): float
    {
        return $this->margin;
    }

    /** Usable width between the left and right margins. */
    public function contentWidth(): float
    {
        return self::PAGE_W - 2 * $this->margin;
    }

    public function bottom(): float
    {
        return self::PAGE_H - $this->bottomMargin;
    }

    public function setFooter(string $left, bool $pageNumbers = true): void
    {
        $this->footerLeft = $left;
        $this->pageNumbers = $pageNumbers;
    }

    public function onPageBreak(?callable $fn): void
    {
        $this->onPageBreak = $fn;
    }

    /** Start a new page when $height more points would not fit above the bottom margin. Returns true if it broke. */
    public function need(float $height): bool
    {
        if ($this->page < 0) {
            $this->addPage();
        }
        if ($this->y + $height <= $this->bottom() || $this->y <= $this->topMargin + 0.01) {
            return false;
        }
        $this->addPage();
        if ($this->onPageBreak) {
            ($this->onPageBreak)($this);
        }
        return true;
    }

    public function setFont(string $style = 'R', ?float $size = null): void
    {
        $this->font = isset(self::FONTS[$style]) ? $style : 'R';
        if ($size !== null) {
            $this->size = $size;
        }
    }

    public function fontSize(): float
    {
        return $this->size;
    }

    /** @param string|int[]|float[] $color "#rrggbb" or [r, g, b] 0..255 */
    public function setTextColor(string|array $color): void
    {
        $this->textColor = self::rgb($color);
    }

    // ------------------------------------------------------------------ drawing

    /** Draw $text with its baseline at ($x, $y) (y measured from the top). */
    public function text(float $x, float $y, string $text, ?string $style = null, ?float $size = null, string|array|null $color = null): void
    {
        $style = $style !== null && isset(self::FONTS[$style]) ? $style : $this->font;
        $size ??= $this->size;
        $enc = self::encode($text);
        if ($enc === '') {
            return;
        }
        [$r, $g, $b] = $color !== null ? self::rgb($color) : $this->textColor;
        $this->out(sprintf('BT /%s %s Tf %s %s %s rg %s %s Td (%s) Tj ET',
            self::FONTS[$style][0], self::n($size), self::n($r), self::n($g), self::n($b),
            self::n($x), self::n(self::PAGE_H - $y), self::escape($enc)));
    }

    public function textRight(float $right, float $y, string $text, ?string $style = null, ?float $size = null, string|array|null $color = null): void
    {
        $this->text($right - $this->width($text, $style, $size), $y, $text, $style, $size, $color);
    }

    public function textCenter(float $center, float $y, string $text, ?string $style = null, ?float $size = null, string|array|null $color = null): void
    {
        $this->text($center - $this->width($text, $style, $size) / 2, $y, $text, $style, $size, $color);
    }

    /** Largest font size (down to $min) at which $text fits in $maxWidth. */
    public function fitSize(string $text, float $maxWidth, ?string $style = null, ?float $size = null, float $min = 6.0): float
    {
        $size ??= $this->size;
        while ($size > $min && $this->width($text, $style, $size) > $maxWidth) {
            $size -= 0.5;
        }
        return $size;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string|array $color = '#d9dbd6', float $width = 0.5): void
    {
        [$r, $g, $b] = self::rgb($color);
        $this->out(sprintf('q %s %s %s RG %s w %s %s m %s %s l S Q', self::n($r), self::n($g), self::n($b), self::n($width),
            self::n($x1), self::n(self::PAGE_H - $y1), self::n($x2), self::n(self::PAGE_H - $y2)));
    }

    /** Rectangle with its top-left corner at ($x, $y). $mode: 'F' fill, 'S' stroke, 'FS' both. */
    public function rect(float $x, float $y, float $w, float $h, string|array $fill = '#f1f2ef', string $mode = 'F', string|array|null $stroke = null, float $lineWidth = 0.5): void
    {
        [$r, $g, $b] = self::rgb($fill);
        [$sr, $sg, $sb] = self::rgb($stroke ?? $fill);
        $op = match ($mode) { 'S' => 'S', 'FS', 'B' => 'B', default => 'f' };
        $this->out(sprintf('q %s %s %s rg %s %s %s RG %s w %s %s %s %s re %s Q',
            self::n($r), self::n($g), self::n($b), self::n($sr), self::n($sg), self::n($sb), self::n($lineWidth),
            self::n($x), self::n(self::PAGE_H - $y - $h), self::n($w), self::n($h), $op));
    }

    /**
     * Draw a PNG or JPEG (raw file bytes) fitted inside the box at ($x, $y) keeping its aspect ratio.
     * Returns the drawn [width, height], or null when the image is not supported (nothing is drawn).
     */
    public function image(string $bytes, float $x, float $y, float $maxW, float $maxH): ?array
    {
        if ($this->page < 0) {
            $this->addPage();
        }
        try {
            $img = str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? self::parsePng($bytes)
                : (str_starts_with($bytes, "\xFF\xD8") ? self::parseJpeg($bytes) : null);
        } catch (\Throwable) {
            $img = null;
        }
        if (!$img || $img['w'] < 1 || $img['h'] < 1) {
            return null;
        }
        $scale = min($maxW / $img['w'], $maxH / $img['h']);
        $w = $img['w'] * $scale;
        $h = $img['h'] * $scale;
        $this->images[] = $img;
        $idx = count($this->images) - 1;
        $this->pageImages[$this->page][] = $idx;
        $this->out(sprintf('q %s 0 0 %s %s %s cm /Im%d Do Q', self::n($w), self::n($h), self::n($x), self::n(self::PAGE_H - $y - $h), $idx + 1));
        return [$w, $h];
    }

    // ------------------------------------------------------------------ measuring & wrapping

    /** Width in points of $text in the given (or current) font. */
    public function width(string $text, ?string $style = null, ?float $size = null): float
    {
        return self::measure(self::encode($text), $style ?? $this->font, $size ?? $this->size);
    }

    /** Width of an already WinAnsi-encoded string. */
    private static function measure(string $enc, string $style, float $size): float
    {
        $table = self::table(self::FONTS[$style][2] ?? 'R');
        $w = 0;
        $len = strlen($enc);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($enc[$i]);
            $w += $c >= 32 ? $table[$c - 32] : 0;
        }
        return $w * $size / 1000;
    }

    /** Plain text wrapped to $maxWidth: list of UTF-8 lines (already transliterated). A newline forces a break. */
    public function wrap(string $text, float $maxWidth, ?string $style = null, ?float $size = null): array
    {
        $lines = [];
        foreach ($this->layoutRuns([[$text, $style ?? $this->font]], $maxWidth, $size ?? $this->size) as $line) {
            // Back to UTF-8 so the lines can be passed to text() (every byte encode() produces is valid CP1252).
            $lines[] = mb_convert_encoding(implode('', array_column($line, 0)), 'UTF-8', 'Windows-1252');
        }
        return $lines;
    }

    /**
     * Lay out styled runs ([[text, style], ...]) into lines no wider than $maxWidth. Each line is a list of
     * [encodedText, style] segments. Words longer than a line are broken between characters.
     *
     * @return array<int, array<int, array{0: string, 1: string}>>
     */
    public function layoutRuns(array $runs, float $maxWidth, float $size): array
    {
        $lines = [];
        $line = [];
        $lineW = 0.0;
        $pendingSpace = null; // [text, style, width] of a space waiting for the next word

        $push = function (string $text, string $style) use (&$line): void {
            $last = count($line) - 1;
            if ($last >= 0 && $line[$last][1] === $style) {
                $line[$last][0] .= $text;
            } else {
                $line[] = [$text, $style];
            }
        };
        $breakLine = function () use (&$lines, &$line, &$lineW, &$pendingSpace): void {
            $lines[] = $line;
            $line = [];
            $lineW = 0.0;
            $pendingSpace = null;
        };

        foreach ($runs as $run) {
            $style = isset(self::FONTS[$run[1] ?? 'R']) ? $run[1] : 'R';
            $enc = self::encode(str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], (string) $run[0]), true);
            $parts = preg_split('/(\n| +)/', $enc, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($parts as $part) {
                if ($part === "\n") {
                    $breakLine();
                    continue;
                }
                if ($part[0] === ' ') {
                    if ($line) {
                        $pendingSpace = [' ', $style, self::measure(' ', $style, $size)];
                    }
                    continue;
                }
                $w = self::measure($part, $style, $size);
                $spaceW = $pendingSpace ? $pendingSpace[2] : 0.0;
                if ($line && $lineW + $spaceW + $w > $maxWidth + 0.001) {
                    $breakLine();
                    $spaceW = 0.0;
                }
                if ($pendingSpace) {
                    $push(' ', $pendingSpace[1]);
                    $lineW += $spaceW;
                    $pendingSpace = null;
                }
                if ($w <= $maxWidth + 0.001) {
                    $push($part, $style);
                    $lineW += $w;
                    continue;
                }
                // A single word wider than the line: break it between characters.
                $chunk = '';
                $len = strlen($part);
                for ($i = 0; $i < $len; $i++) {
                    $cw = self::measure($part[$i], $style, $size);
                    if ($lineW + $cw > $maxWidth + 0.001 && ($chunk !== '' || $line)) {
                        if ($chunk !== '') {
                            $push($chunk, $style);
                        }
                        $breakLine();
                        $chunk = '';
                    }
                    $chunk .= $part[$i];
                    $lineW += $cw;
                }
                if ($chunk !== '') {
                    $push($chunk, $style);
                }
            }
        }
        if ($line || !$lines) {
            $lines[] = $line;
        }
        return $lines;
    }

    // ------------------------------------------------------------------ flow helpers

    /**
     * Write wrapped text at the cursor, breaking pages as needed. $align: 'L' | 'R' | 'C'.
     * Returns the number of lines written.
     */
    public function paragraph(string $text, float $x, float $width, ?string $style = null, ?float $size = null, string|array|null $color = null, float $lineHeight = 1.4, string $align = 'L'): int
    {
        return $this->richParagraph([[$text, $style ?? $this->font]], $x, $width, $size, $color, $lineHeight, $align);
    }

    /** Like paragraph() for styled runs [[text, 'R'|'B'|'I'|'BI'], ...]. */
    public function richParagraph(array $runs, float $x, float $width, ?float $size = null, string|array|null $color = null, float $lineHeight = 1.4, string $align = 'L'): int
    {
        $size ??= $this->size;
        $lh = $size * $lineHeight;
        $lines = $this->layoutRuns($runs, $width, $size);
        foreach ($lines as $line) {
            $this->need($lh);
            $baseline = $this->y + $size * 0.95;
            $lineW = 0.0;
            foreach ($line as [$enc, $st]) {
                $lineW += self::measure($enc, $st, $size);
            }
            $cx = match ($align) { 'R' => $x + $width - $lineW, 'C' => $x + ($width - $lineW) / 2, default => $x };
            [$r, $g, $b] = $color !== null ? self::rgb($color) : $this->textColor;
            foreach ($line as [$enc, $st]) {
                if ($enc !== '') {
                    $this->out(sprintf('BT /%s %s Tf %s %s %s rg %s %s Td (%s) Tj ET', self::FONTS[$st][0], self::n($size),
                        self::n($r), self::n($g), self::n($b), self::n($cx), self::n(self::PAGE_H - $baseline), self::escape($enc)));
                }
                $cx += self::measure($enc, $st, $size);
            }
            $this->y += $lh;
        }
        return count($lines);
    }

    // ------------------------------------------------------------------ text encoding

    /**
     * UTF-8 → WinAnsi (CP1252) bytes. Characters outside WinAnsi are transliterated or become "?".
     * Control characters are dropped ($keepNewlines keeps "\n").
     */
    public static function encode(string $text, bool $keepNewlines = false): string
    {
        if ($text === '') {
            return '';
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8'); // replaces invalid sequences
        }
        if (!preg_match('/[^\x20-\x7E]/', $text)) {
            return $text;
        }
        $out = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp === false) {
                $out .= '?';
            } elseif ($cp === 10) {
                $out .= $keepNewlines ? "\n" : ' ';
            } elseif ($cp === 9) {
                $out .= ' ';
            } elseif ($cp < 32 || $cp === 127 || ($cp >= 0x80 && $cp < 0xA0)) {
                continue;
            } elseif ($cp < 0x80) {
                $out .= $ch;
            } elseif ($cp === 0xA0) {
                $out .= ' ';
            } elseif ($cp <= 0xFF) {
                $out .= chr($cp);
            } elseif (isset(self::TRANSLIT[$cp])) {
                $out .= self::TRANSLIT[$cp];
            } elseif (isset(self::WIN_ANSI_HIGH[$cp])) {
                $out .= chr(self::WIN_ANSI_HIGH[$cp]);
            } else {
                $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ch);
                $out .= is_string($t) && $t !== '' && preg_match('/^[\x20-\x7E]{1,4}$/', $t) && $t !== '?' ? $t : '?';
            }
        }
        return $out;
    }

    /** Escape an encoded string for a PDF literal string "( ... )". */
    public static function escape(string $enc): string
    {
        return strtr($enc, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r', "\n" => '\\n']);
    }

    // ------------------------------------------------------------------ output

    /** The complete PDF file. */
    public function output(): string
    {
        if ($this->page < 0) {
            $this->addPage();
        }
        $total = count($this->pages);
        $objects = []; // object number => body (without "n 0 obj")
        $next = 1;
        $alloc = function () use (&$next): int {
            return $next++;
        };

        $catalogId = $alloc();
        $pagesId = $alloc();
        $fontIds = [];
        foreach (self::FONTS as $style => [$res, $base]) {
            $id = $alloc();
            $fontIds[$res] = $id;
            $objects[$id] = "<< /Type /Font /Subtype /Type1 /BaseFont /$base /Encoding /WinAnsiEncoding >>";
        }
        $imageIds = [];
        foreach ($this->images as $i => $img) {
            $smaskRef = '';
            if (!empty($img['smask'])) {
                $sid = $alloc();
                $objects[$sid] = [sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length %d >>',
                    $img['w'], $img['h'], strlen($img['smask'])), $img['smask']];
                $smaskRef = " /SMask $sid 0 R";
            }
            $id = $alloc();
            $imageIds[$i] = $id;
            $objects[$id] = [sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d %s%s /Length %d >>',
                $img['w'], $img['h'], $img['dict'], $smaskRef, strlen($img['data'])), $img['data']];
        }
        $fontDict = '';
        foreach ($fontIds as $res => $id) {
            $fontDict .= "/$res $id 0 R ";
        }
        $kids = [];
        foreach ($this->pages as $p => $content) {
            $content .= $this->footer($p + 1, $total);
            $cid = $alloc();
            $objects[$cid] = ['<< /Length ' . strlen($content) . ' >>', $content];
            $pid = $alloc();
            $kids[] = "$pid 0 R";
            $xobj = '';
            foreach (array_unique($this->pageImages[$p] ?? []) as $i) {
                $xobj .= '/Im' . ($i + 1) . ' ' . $imageIds[$i] . ' 0 R ';
            }
            $objects[$pid] = "<< /Type /Page /Parent $pagesId 0 R /Contents $cid 0 R /Resources << /ProcSet [/PDF /Text /ImageB /ImageC /ImageI] /Font << $fontDict>>"
                . ($xobj !== '' ? " /XObject << $xobj>>" : '') . ' >> >>';
        }
        $objects[$catalogId] = "<< /Type /Catalog /Pages $pagesId 0 R >>";
        $objects[$pagesId] = sprintf('<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 %s %s] >>', implode(' ', $kids), $total, self::n(self::PAGE_W), self::n(self::PAGE_H));
        $infoId = $alloc();
        $objects[$infoId] = '<< /Title ' . self::textString($this->title) . ' /Producer (NexaCRM PdfWriter) /CreationDate (D:' . gmdate('YmdHis') . "Z) >>";

        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n";
            $pdf .= is_array($body) ? $body[0] . "\nstream\n" . $body[1] . "\nendstream\n" : $body . "\n";
            $pdf .= "endobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($id = 1; $id < $count; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= "trailer\n<< /Size $count /Root $catalogId 0 R /Info $infoId 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }

    private function footer(int $page, int $total): string
    {
        $y = self::PAGE_H - 30;
        $s = '';
        $color = '0.56 0.58 0.55 rg';
        if ($this->footerLeft !== '') {
            $s .= sprintf("\nBT /F1 8 Tf %s %s %s Td (%s) Tj ET", $color, self::n($this->margin), self::n(self::PAGE_H - $y), self::escape(self::encode($this->footerLeft)));
        }
        if ($this->pageNumbers) {
            $label = "Page $page of $total";
            $x = self::PAGE_W - $this->margin - self::measure($label, 'R', 8);
            $s .= sprintf("\nBT /F1 8 Tf %s %s %s Td (%s) Tj ET", $color, self::n($x), self::n(self::PAGE_H - $y), $label);
        }
        return $s;
    }

    private function out(string $op): void
    {
        if ($this->page < 0) {
            $this->addPage();
        }
        $this->pages[$this->page] .= $op . "\n";
    }

    // ------------------------------------------------------------------ helpers

    /** Number formatting for content streams (no exponent, no trailing zeros, "." decimal separator). */
    private static function n(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
        return $s === '-0' || $s === '' ? '0' : $s;
    }

    /** @return float[] [r, g, b] in 0..1 */
    private static function rgb(string|array $color): array
    {
        if (is_array($color)) {
            $c = array_values($color) + [0, 0, 0];
            return [max(0, min(255, (float) $c[0])) / 255, max(0, min(255, (float) $c[1])) / 255, max(0, min(255, (float) $c[2])) / 255];
        }
        $hex = ltrim(trim($color), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            return [0.0, 0.0, 0.0];
        }
        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    /** A PDF text string (UTF-16BE with BOM, hex) so document info shows any Unicode correctly. */
    private static function textString(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($s, 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /** @return int[] widths of codes 32..255 */
    private static function table(string $key): array
    {
        return self::$widths[$key] ??= array_map('intval', explode(',', $key === 'B' ? self::WIDTHS_B : self::WIDTHS_R));
    }

    // ------------------------------------------------------------------ images

    /** JPEG: embedded as-is (DCTDecode). */
    private static function parseJpeg(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) {
            return null;
        }
        $channels = (int) ($info['channels'] ?? 3);
        $cs = match ($channels) { 1 => '/DeviceGray', 4 => '/DeviceCMYK', default => '/DeviceRGB' };
        $decode = $channels === 4 ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
        return ['w' => (int) $info[0], 'h' => (int) $info[1], 'dict' => "/ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode$decode", 'data' => $bytes, 'smask' => null];
    }

    /**
     * PNG: non-interlaced. Grey / RGB / palette without transparency pass the zlib data straight through with the PNG
     * predictor; 8-bit images with an alpha channel (grey+alpha, RGBA, palette+tRNS) are decoded and split into colour
     * data plus an SMask. 16-bit and interlaced images are not supported (null).
     */
    private static function parsePng(string $bytes): ?array
    {
        $pos = 8;
        $len = strlen($bytes);
        $ihdr = null;
        $plte = '';
        $trns = '';
        $idat = '';
        while ($pos + 8 <= $len) {
            $n = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);
            if ($n < 0 || $pos + 12 + $n > $len) {
                return null;
            }
            $data = substr($bytes, $pos + 8, $n);
            $pos += 12 + $n;
            if ($type === 'IHDR') {
                $ihdr = unpack('Nw/Nh/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $data);
            } elseif ($type === 'PLTE') {
                $plte = $data;
            } elseif ($type === 'tRNS') {
                $trns = $data;
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            } elseif ($type === 'IEND') {
                break;
            }
        }
        if (!$ihdr || $idat === '' || $ihdr['interlace'] !== 0 || $ihdr['comp'] !== 0 || $ihdr['filter'] !== 0) {
            return null;
        }
        $w = $ihdr['w'];
        $h = $ihdr['h'];
        $depth = $ihdr['depth'];
        $color = $ihdr['color'];
        if ($w < 1 || $h < 1 || $w * $h > 6_000_000 || $depth > 8) {
            return null;
        }
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$color] ?? 0;
        if ($channels === 0 || ($color !== 0 && $color !== 3 && $depth !== 8) || ($color === 3 && $plte === '')) {
            return null;
        }
        // Simple transparency (tRNS) as a PDF colour-key /Mask: palette entries that are fully transparent, or the
        // single transparent grey / RGB value. Partially transparent palettes (8-bit) are decoded into an SMask below.
        $mask = '';
        $binaryTrns = $color === 3 && $trns !== '' && strspn($trns, "\x00\xFF") === strlen($trns);
        if ($binaryTrns) {
            foreach (array_values(unpack('C*', $trns) ?: []) as $i => $a) {
                if ($a === 0) {
                    $mask .= "$i $i ";
                }
            }
        } elseif (($color === 0 && strlen($trns) >= 2) || ($color === 2 && strlen($trns) >= 6)) {
            $max = (1 << $depth) - 1;
            foreach (array_values(unpack('n*', $trns) ?: []) as $v) {
                $v = min($v, $max);
                $mask .= "$v $v ";
            }
        }
        $hasAlpha = $color === 4 || $color === 6 || ($color === 3 && $trns !== '' && !$binaryTrns && $depth === 8);

        if (!$hasAlpha) {
            $cs = match ($color) {
                0 => '/DeviceGray',
                2 => '/DeviceRGB',
                3 => '[/Indexed /DeviceRGB ' . (intdiv(strlen($plte), 3) - 1) . ' <' . bin2hex($plte) . '>]',
            };
            $dict = sprintf('/ColorSpace %s /BitsPerComponent %d /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors %d /BitsPerComponent %d /Columns %d >>%s',
                $cs, $depth, $channels, $depth, $w, $mask !== '' ? ' /Mask [' . rtrim($mask) . ']' : '');
            return ['w' => $w, 'h' => $h, 'dict' => $dict, 'data' => $idat, 'smask' => null];
        }

        if ($w * $h > 2_000_000) {
            return null; // decoding alpha byte by byte in PHP would be too slow
        }
        $raw = @gzuncompress($idat);
        $stride = $w * $channels;
        if (!is_string($raw) || strlen($raw) < ($stride + 1) * $h) {
            return null;
        }
        $pixels = self::unfilter($raw, $w, $h, $channels);
        $colorData = '';
        $alphaData = '';
        if ($color === 3) {
            $alphaMap = array_values(unpack('C*', $trns) ?: []);
            $rgb = str_split($plte, 3);
            $map = [];
            $amap = [];
            for ($i = 0; $i < 256; $i++) {
                $map[$i] = $rgb[$i] ?? "\0\0\0";
                $amap[$i] = chr($alphaMap[$i] ?? 255);
            }
            $plen = strlen($pixels);
            for ($i = 0; $i < $plen; $i++) {
                $o = ord($pixels[$i]);
                $colorData .= $map[$o];
                $alphaData .= $amap[$o];
            }
            $cs = '/DeviceRGB';
        } else {
            $cc = $channels - 1;
            $plen = strlen($pixels);
            for ($i = 0; $i < $plen; $i += $channels) {
                $colorData .= substr($pixels, $i, $cc);
                $alphaData .= $pixels[$i + $cc];
            }
            $cs = $cc === 1 ? '/DeviceGray' : '/DeviceRGB';
        }
        $opaque = strspn($alphaData, "\xFF") === strlen($alphaData);
        return [
            'w' => $w, 'h' => $h, 'dict' => "/ColorSpace $cs /BitsPerComponent 8 /Filter /FlateDecode",
            'data' => gzcompress($colorData, 6), 'smask' => $opaque ? null : gzcompress($alphaData, 6),
        ];
    }

    /** Undo PNG scanline filters (8-bit samples, $bpp bytes per pixel). Returns the raw pixel bytes. */
    private static function unfilter(string $raw, int $w, int $h, int $bpp): string
    {
        $stride = $w * $bpp;
        $out = '';
        $prev = array_fill(0, $stride, 0);
        $pos = 0;
        for ($y = 0; $y < $h; $y++) {
            $filter = ord($raw[$pos]);
            $line = array_values(unpack('C*', substr($raw, $pos + 1, $stride)));
            $pos += $stride + 1;
            switch ($filter) {
                case 1: // Sub
                    for ($i = $bpp; $i < $stride; $i++) {
                        $line[$i] = ($line[$i] + $line[$i - $bpp]) & 0xFF;
                    }
                    break;
                case 2: // Up
                    for ($i = 0; $i < $stride; $i++) {
                        $line[$i] = ($line[$i] + $prev[$i]) & 0xFF;
                    }
                    break;
                case 3: // Average
                    for ($i = 0; $i < $stride; $i++) {
                        $left = $i >= $bpp ? $line[$i - $bpp] : 0;
                        $line[$i] = ($line[$i] + (($left + $prev[$i]) >> 1)) & 0xFF;
                    }
                    break;
                case 4: // Paeth
                    for ($i = 0; $i < $stride; $i++) {
                        $a = $i >= $bpp ? $line[$i - $bpp] : 0;
                        $b = $prev[$i];
                        $c = $i >= $bpp ? $prev[$i - $bpp] : 0;
                        $p = $a + $b - $c;
                        $pa = abs($p - $a);
                        $pb = abs($p - $b);
                        $pc = abs($p - $c);
                        $line[$i] = ($line[$i] + (($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c))) & 0xFF;
                    }
                    break;
            }
            $out .= pack('C*', ...$line);
            $prev = $line;
        }
        return $out;
    }
}
