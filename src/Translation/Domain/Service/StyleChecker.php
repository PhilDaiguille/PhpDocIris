<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/**
 * The target repo's style guide, read as text:
 * - php/doc-fr TRADUCTIONS.txt: `INTERDIT : "X" → "Y"` lines, enforced by its CI (port of check-style-fr.mjs);
 * - php/doc-es diccionario.md: `❌ \`X\` &rarr; … "Y"` common errors + the `| \`term\` | suggestion |` vocabulary tables.
 */
final class StyleChecker
{
    /** @return list<string> one message per forbidden wording found in the documentation text (code, comments, tags skipped) */
    public function check(string $guide, string $xml): array
    {
        $rules = $this->rules($guide);
        if ([] === $rules) {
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
            foreach ($rules as [$forbidden, $message]) {
                $pattern = '/\b'.preg_quote($forbidden, '/').('depuis php' === mb_strtolower($forbidden) ? ' [0-9]' : '\b').'/iu';
                preg_match_all($pattern, $line, $matches);
                foreach ($matches[0] as $match) {
                    $errors[] = \sprintf('Ligne %d : %s (trouvé : « %s »)', $i + 1, $message, $match);
                }
            }
        }

        return $errors;
    }

    /**
     * Suggested translations of source terms, for the model. Topic-specific tables ("Vocabulario específico":
     * "translate" ⇒ "trasladar" in drawing APIs) are left out: wrong everywhere else.
     *
     * @return array<string, string> term => suggestion (first one wins)
     */
    public function vocabulary(string $guide): array
    {
        $vocabulary = [];
        foreach (explode("\n", $guide) as $line) {
            if (str_starts_with($line, '## ') && str_contains(mb_strtolower($line), 'específico')) {
                break;
            }
            if (1 === preg_match('/^\|\s*`([^`]+?)\s*`\s*\|\s*(.+?)\s*\|\s*$/u', $line, $m)) {
                $vocabulary[$m[1]] ??= $m[2];
            }
        }

        return $vocabulary;
    }

    /** @return list<array{string, string}> [forbidden wording, message] */
    private function rules(string $guide): array
    {
        $rules = [];
        preg_match_all('/INTERDIT\s*:\s*"([^"]+)"\s*→\s*"([^"]+)"(.*)/u', $guide, $found, \PREG_SET_ORDER);
        foreach ($found as [, $forbidden, $replacement, $extra]) {
            $alternative = str_starts_with(trim($extra), 'ou "') ? ' '.trim($extra) : '';
            $rules[] = [$forbidden, "« {$forbidden} » → « {$replacement} »{$alternative}"];
        }
        preg_match_all('/❌\s*`([^`]+)`\s*(?:&rarr;|→)[^"\n]*"([^"]+)"/u', $guide, $found, \PREG_SET_ORDER);
        foreach ($found as [, $forbidden, $replacement]) {
            $forbidden = str_replace("\u{AD}", '', $forbidden); // diccionario.md has a soft hyphen in "así­ mismo"
            $rules[] = [$forbidden, "« {$forbidden} » → « {$replacement} »"];
        }

        return $rules;
    }
}
