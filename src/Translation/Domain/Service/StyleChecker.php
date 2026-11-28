<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/**
 * Forbidden wordings in the documentation text (code, comments, tags skipped): port of php/doc-fr
 * .github/scripts/check-style-fr.mjs, fed with the project's "forbidden" glossary entries.
 * `parse()` reads them (and the vocabulary) from a target repo's style guide to seed that glossary.
 */
final class StyleChecker
{
    /**
     * @param array<string, string> $forbidden wording => replacement
     *
     * @return list<string> one message per match, like the CI annotation
     */
    public function check(array $forbidden, string $xml): array
    {
        if ([] === $forbidden) {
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
            foreach ($forbidden as $wording => $replacement) {
                $wording = (string) $wording;
                $pattern = '/\b'.preg_quote($wording, '/').('depuis php' === mb_strtolower($wording) ? ' [0-9]' : '\b').'/iu';
                preg_match_all($pattern, $line, $matches);
                foreach ($matches[0] as $match) {
                    $errors[] = \sprintf('Ligne %d : « %s » → « %s » (trouvé : « %s »)', $i + 1, $wording, $replacement, $match);
                }
            }
        }

        return $errors;
    }

    /**
     * Reads a target repo's style guide:
     * - php/doc-fr TRADUCTIONS.txt: `INTERDIT : "X" → "Y"` (or `"Y" ou "Z"`);
     * - php/doc-es diccionario.md: `❌ \`X\` &rarr; … "Y"` common errors, `| \`term\` | suggestion |` vocabulary.
     * Topic-specific tables ("Vocabulario específico": "translate" ⇒ "trasladar" in drawing APIs) are skipped: wrong elsewhere.
     *
     * @return array{terms: array<string, string>, forbidden: array<string, string>} first occurrence wins
     */
    public function parse(string $guide): array
    {
        $terms = [];
        $forbidden = [];
        preg_match_all('/INTERDIT\s*:\s*"([^"]+)"\s*→\s*"([^"]+)"(?:\s*ou\s*"([^"]+)")?/u', $guide, $found, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
        foreach ($found as $m) {
            $forbidden[(string) $m[1]] ??= $m[2].(null === $m[3] ? '' : ' ou '.$m[3]);
        }
        preg_match_all('/❌\s*`([^`]+)`\s*(?:&rarr;|→)[^"\n]*"([^"]+)"/u', $guide, $found, \PREG_SET_ORDER);
        foreach ($found as [, $wording, $replacement]) {
            $forbidden[str_replace("\u{AD}", '', $wording)] ??= $replacement; // diccionario.md has a soft hyphen in "así­ mismo"
        }

        foreach (explode("\n", $guide) as $line) {
            if (str_starts_with($line, '## ') && str_contains(mb_strtolower($line), 'específico')) {
                $skip = true;
            } elseif (str_starts_with($line, '## ')) {
                $skip = false;
            }
            if (!($skip ?? false) && 1 === preg_match('/^\|\s*`([^`]+?)\s*`\s*\|\s*(.+?)\s*\|\s*$/u', $line, $m)) {
                $terms[$m[1]] ??= $m[2];
            }
        }

        return ['terms' => $terms, 'forbidden' => $forbidden];
    }
}
