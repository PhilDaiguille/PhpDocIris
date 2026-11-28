<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/**
 * Port of php/doc-fr .github/scripts/check-style-fr.mjs: the target repo's style guide lists
 * `INTERDIT : "X" → "Y"` lines, CI fails on any X in the documentation text (code, comments, tags skipped).
 */
final class StyleChecker
{
    /** @return list<string> one message per match, like the CI annotation */
    public function check(string $rules, string $xml): array
    {
        preg_match_all('/INTERDIT\s*:\s*"([^"]+)"\s*→\s*"([^"]+)"(.*)/u', $rules, $found, \PREG_SET_ORDER);
        if ([] === $found) {
            return [];
        }

        // Comments, CDATA and <screen> are not documentation text: blank them, keeping line numbers.
        $text = preg_replace_callback(
            '/<!--.*?-->|<!\[CDATA\[.*?\]\]>|<screen[\s>].*?<\/screen>/s',
            static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
            $xml,
        ) ?? $xml;

        $errors = [];
        foreach (explode("\n", $text) as $i => $line) {
            $line = preg_replace(['/&[a-zA-Z0-9._-]+;/', '/<[^>]+>/'], ' ', $line) ?? $line;
            foreach ($found as [, $forbidden, $replacement, $extra]) {
                $pattern = '/\b'.preg_quote($forbidden, '/').('depuis php' === mb_strtolower($forbidden) ? ' [0-9]' : '\b').'/iu';
                preg_match_all($pattern, $line, $matches);
                foreach ($matches[0] as $match) {
                    $alternative = str_starts_with(trim($extra), 'ou "') ? ' '.trim($extra) : '';
                    $errors[] = \sprintf('Ligne %d : « %s » → « %s »%s (trouvé : « %s »)', $i + 1, $forbidden, $replacement, $alternative, $match);
                }
            }
        }

        return $errors;
    }
}
