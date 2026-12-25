<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Tiny, safe "Markdown-lite" renderer for document bodies. Every line is HTML-escaped FIRST and only then a fixed
 * set of tags is added, so user-supplied HTML can never reach the page (no raw HTML, no links, no attributes).
 *
 * Supported: "# " / "## " / "### " headings, **bold**, *italic*, "- " / "* " bullet lists, "1. " numbered lists,
 * "---" horizontal rule, blank line = new paragraph, single line break = <br>. {{placeholders}} stay as text
 * (optionally highlighted for previews).
 */
final class DocMarkdown
{
    public static function render(string $text, bool $highlightPlaceholders = false): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $out = [];
        $para = [];
        $list = null; // 'ul' | 'ol' | null

        $flushPara = function () use (&$para, &$out): void {
            if ($para) {
                $out[] = '<p>' . implode("<br>\n", $para) . '</p>';
                $para = [];
            }
        };
        $closeList = function () use (&$list, &$out): void {
            if ($list !== null) {
                $out[] = '</' . $list . '>';
                $list = null;
            }
        };
        $openList = function (string $type) use (&$list, &$out, $closeList, $flushPara): void {
            $flushPara();
            if ($list !== $type) {
                $closeList();
                $out[] = '<' . $type . '>';
                $list = $type;
            }
        };

        foreach ($lines as $line) {
            $line = rtrim($line);
            if (trim($line) === '') {
                $flushPara();
                $closeList();
                continue;
            }
            if (preg_match('/^\s{0,3}(#{1,3})\s+(.+)$/u', $line, $m)) {
                $flushPara();
                $closeList();
                $tag = 'h' . (strlen($m[1]) + 1); // "#" => h2 (the page keeps its own h1)
                $out[] = '<' . $tag . '>' . self::inline(rtrim($m[2], " #"), $highlightPlaceholders) . '</' . $tag . '>';
                continue;
            }
            if (preg_match('/^\s{0,3}(-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
                $flushPara();
                $closeList();
                $out[] = '<hr>';
                continue;
            }
            if (preg_match('/^\s*[-*+]\s+(.+)$/u', $line, $m)) {
                $openList('ul');
                $out[] = '<li>' . self::inline($m[1], $highlightPlaceholders) . '</li>';
                continue;
            }
            if (preg_match('/^\s*\d{1,3}[.)]\s+(.+)$/u', $line, $m)) {
                $openList('ol');
                $out[] = '<li>' . self::inline($m[1], $highlightPlaceholders) . '</li>';
                continue;
            }
            $closeList();
            $para[] = self::inline(trim($line), $highlightPlaceholders);
        }
        $flushPara();
        $closeList();
        return implode("\n", $out);
    }

    /** Escape one line of text, then apply **bold** / *italic* (and placeholder highlighting). */
    public static function inline(string $text, bool $highlightPlaceholders = false): string
    {
        $s = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $s = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $s);
        $s = (string) preg_replace('/(?<![*\w])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![*\w])/u', '<em>$1</em>', $s);
        if ($highlightPlaceholders) {
            $s = (string) preg_replace('/\{\{\s*([a-z_]{1,40})\s*\}\}/', '<span class="doc-ph">{{$1}}</span>', $s);
        }
        return $s;
    }
}
