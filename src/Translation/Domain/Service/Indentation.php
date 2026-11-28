<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/** Models often drop leading whitespace: give the output the indentation of the source block back. */
final class Indentation
{
    public static function match(string $source, string $output): string
    {
        $missing = self::common($source) - self::common($output);
        if ($missing <= 0) {
            return $output;
        }
        $pad = str_repeat(' ', $missing);

        return implode("\n", array_map(
            static fn (string $line): string => '' === trim($line) || strlen($line) - strlen(ltrim($line)) >= self::common($source) ? $line : $pad.$line,
            explode("\n", $output),
        ));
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
