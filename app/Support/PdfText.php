<?php

namespace App\Support;

/** Measures, wraps and encodes text for the two accountability PDFs, which use PDF's built-in Helvetica. */
final class PdfText
{
    /** Helvetica advance widths (1/1000 em) for ASCII 32..126. */
    private const HELVETICA = [
        278, 278, 355, 556, 556, 889, 667, 222, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** As Windows-1252, the only letters the built-in fonts have. The peso sign is not among them. */
    public static function latin(string $text): string
    {
        $text = str_replace('₱', 'PHP ', preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    /** Latin text, escaped for a PDF literal string. */
    public static function escape(string $text): string
    {
        return preg_replace_callback('/[()\\\\]|[^\x20-\x7E]/', fn ($match) => match (true) {
            ord($match[0]) < 32 => ' ',
            ord($match[0]) > 126 => sprintf('\\%03o', ord($match[0])),
            default => '\\'.$match[0],
        }, self::latin($text));
    }

    public static function width(string $text, float $size, bool $bold = false): float
    {
        $sum = 0;
        foreach (str_split(self::latin($text)) as $letter) {
            $sum += self::HELVETICA[ord($letter) - 32] ?? 556;
        }

        return $text === '' ? 0 : $sum / 1000 * $size * ($bold ? 1.07 : 1);
    }

    /**
     * Lines that fit the width. Line breaks that were typed stay, and a word that is too long is cut.
     *
     * @return list<string>
     */
    public static function wrap(string $text, float $maxWidth, float $size): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [$text] as $typed) {
            $line = '';
            foreach (preg_split('/\s+/u', $typed, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if (self::width($candidate, $size) <= $maxWidth) {
                    $line = $candidate;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while (self::width($word, $size) > $maxWidth && mb_strlen($word) > 1) {
                    $cut = 1;
                    while (self::width(mb_substr($word, 0, $cut + 1), $size) <= $maxWidth) {
                        $cut++;
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines ?: [''];
    }
}
