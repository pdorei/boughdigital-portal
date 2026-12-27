<?php

namespace App\Support;

/** The text of a piece (resources/js/editor/format.js) as HTML for Google Docs and WordPress. Everything else in the text stays text. */
class PieceHtml
{
    public static function from(string $text): string
    {
        $html = '';
        $open = [];
        $close = function (int $to) use (&$html, &$open): void {
            while (count($open) > $to) {
                $html .= '</li></'.array_pop($open).'>';
            }
        };
        foreach (preg_split('/\R/u', $text) as $line) {
            if (preg_match('/^((?: {2})*)(-|(\d{1,9})\.) (.*)$/u', $line, $match)) {
                $depth = min(intdiv(strlen($match[1]), 2) + 1, count($open) + 1);
                $tag = $match[2] === '-' ? 'ul' : 'ol';
                $close($depth);
                if (count($open) === $depth && $open[$depth - 1] !== $tag) {
                    $close($depth - 1);
                }
                if (count($open) === $depth) {
                    $html .= '</li><li>';
                } else {
                    $html .= "<$tag".($tag === 'ol' && (int) $match[3] !== 1 ? ' start="'.(int) $match[3].'"' : '').'><li>';
                    $open[] = $tag;
                }
                $html .= self::inline($match[4]);

                continue;
            }
            $close(0);
            if (preg_match('/^(#{1,3}) (.+)$/u', $line, $match)) {
                $level = strlen($match[1]);
                $html .= "<h$level>".self::inline($match[2])."</h$level>";
            } elseif (trim($line) !== '') {
                $html .= '<p>'.self::inline($line).'</p>';
            }
        }
        $close(0);

        return $html;
    }

    private static function inline(string $text): string
    {
        $out = '';
        while ($text !== '') {
            if (! preg_match('/\[([^\[\]]+)\]\((https?:\/\/[^\s()]+|mailto:[^\s()]+)\)|\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)|\*(?=[^\s*])([^*]+?)(?<=[^\s*])\*(?!\*)/u', $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
                return $out.e($text);
            }
            [$all, $at] = $match[0];
            $out .= e(substr($text, 0, $at));
            $out .= match (true) {
                $match[2][0] !== null => '<a href="'.e($match[2][0]).'">'.self::inline($match[1][0]).'</a>',
                ($match[3][0] ?? null) !== null => '<strong>'.self::inline($match[3][0]).'</strong>',
                default => '<em>'.self::inline($match[4][0]).'</em>',
            };
            $text = substr($text, $at + strlen($all));
        }

        return $out;
    }
}
