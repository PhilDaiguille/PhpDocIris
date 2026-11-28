<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/** Models drop leading whitespace and join wrapped lines: give the output the layout of the source block back. */
final class Indentation
{
    public static function match(string $source, string $output): string
    {
        $missing = self::common($source) - self::common($output);
        if ($missing > 0) {
            $pad = str_repeat(' ', $missing);
            $output = implode("\n", array_map(
                static fn (string $line): string => '' === trim($line) || strlen($line) - strlen(ltrim($line)) >= self::common($source) ? $line : $pad.$line,
                explode("\n", $output),
            ));
        }

        // php/doc-* wrap prose around 80 columns; a wider source line raises the limit.
        return self::wrap($output, max(80, ...array_map(mb_strlen(...), explode("\n", $source))));
    }

    /** Re-wraps lines longer than the source's widest line, at spaces outside tags, keeping each line's indentation. */
    private static function wrap(string $text, int $width): string
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (mb_strlen($line) <= $width) {
                $lines[] = $line;
                continue;
            }
            $indent = substr($line, 0, strlen($line) - strlen(ltrim($line)));
            // Words = runs of non-space chars, a tag (with its attributes) never split.
            preg_match_all('/(?:<[^>]*>|[^\s<])+/u', $line, $words);
            if (implode(' ', $words[0]) !== preg_replace('/\s+/', ' ', trim($line))) {
                $lines[] = $line; // something the tokenizer would lose (stray `<`, odd spacing in a tag): leave as is

                continue;
            }
            $current = '';
            foreach ($words[0] as $word) {
                if ('' !== $current && mb_strlen($indent.$current.' '.$word) > $width) {
                    $lines[] = $indent.$current;
                    $current = $word;
                } else {
                    $current = '' === $current ? $word : $current.' '.$word;
                }
            }
            $lines[] = $indent.$current;
        }

        return implode("\n", $lines);
    }

    /** Smallest indentation of the non-blank lines. */
    private static function common(string $text): int
    {
        $indents = [];
        foreach (explode("\n", $text) as $line) {
            if ('' !== trim($line)) {
                $indents[] = \strlen($line) - \strlen(ltrim($line, ' '));
            }
        }

        return [] === $indents ? 0 : min($indents);
    }
}
