<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

/** Deterministic checks of a translation against its EN source: the model is never trusted blindly. */
final class MarkupValidator
{
    /** Elements whose content is code/identifier and must stay byte-identical. */
    private const string IDENTIFIER_TAGS = 'function|varname|constant|classname|methodname|parameter|type|filename|code|interfacename|property|enumname|literal';

    /** Frequent English function words: rare in other languages' prose. */
    private const array ENGLISH_STOPWORDS = ['the', 'and', 'is', 'are', 'with', 'of', 'to', 'this', 'that', 'which', 'for', 'be', 'an', 'it', 'by', 'from', 'will', 'can', 'not', 'or', 'as'];

    /** @return list<string> human readable errors, [] when valid */
    public function validateRegion(string $source, string $translation, ?string $targetLanguage = null): array
    {
        if ('' !== trim($source) && '' === trim($translation)) {
            return ['Traduction vide.'];
        }

        $errors = [];
        if (preg_match('/<<<|>>>|no_think/', $translation) && !preg_match('/<<<|>>>|no_think/', $source)) {
            $errors[] = 'Délimiteurs du prompt recopiés dans la réponse.';
        }
        // A "<" that doesn't open a tag, a comment, CDATA or a PI breaks the XML.
        if ($this->strayLessThan($translation) > $this->strayLessThan($source)) {
            $errors[] = 'Caractère « < » isolé : le XML serait invalide.';
        }
        if (null !== $targetLanguage && !str_starts_with(strtolower($targetLanguage), 'en') && $this->looksEnglish($translation)) {
            $errors[] = 'Le texte proposé semble être en anglais.';
        }
        foreach ([
            'balises' => '/<\/?[a-zA-Z][^<>]*>/',
            'entités' => '/&[\w.:-]+;/',
            'identifiants' => '#<('.self::IDENTIFIER_TAGS.')(?:\s[^>]*)?>.*?</\1>#s',
        ] as $label => $pattern) {
            $missing = $this->diffMultiset($this->all($pattern, $source), $this->all($pattern, $translation));
            $extra = $this->diffMultiset($this->all($pattern, $translation), $this->all($pattern, $source));
            if ($missing || $extra) {
                $errors[] = \sprintf('%s modifié(e)s — manquant : %s ; en trop : %s', ucfirst($label), implode(' ', $missing) ?: '∅', implode(' ', $extra) ?: '∅');
            }
        }

        return $errors;
    }

    /**
     * Well-formed XML, php/doc entities (&reftitle.x;…) being external they are neutralised first.
     *
     * @return list<string>
     */
    public function validateDocument(string $xml): array
    {
        $xml = (string) preg_replace('/&(?!(?:amp|lt|gt|quot|apos|#\d+|#x[0-9a-fA-F]+);)[\w.:-]+;/', 'ENTITY', $xml);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        new \DOMDocument()->loadXML($xml, \LIBXML_NONET);
        $errors = array_map(static fn (\LibXMLError $e): string => \sprintf('XML ligne %d : %s', $e->line, trim($e->message)), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_unique($errors));
    }

    private function strayLessThan(string $text): int
    {
        $text = (string) preg_replace('/<!\[CDATA\[.*?\]\]>|<!--.*?-->/s', '', $text);

        return preg_match_all('/<(?![a-zA-Z\/!?])/', $text);
    }

    /** Share of English function words among the prose words (tags, entities and code removed). */
    private function looksEnglish(string $text): bool
    {
        $prose = (string) preg_replace('#<('.self::IDENTIFIER_TAGS.')(?:\s[^>]*)?>.*?</\1>|<[^>]*>|&[\w.:-]+;#s', ' ', $text);
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($prose), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if (\count($words) < 4) {
            return false; // too short to tell
        }
        $english = \count(array_filter($words, static fn (string $w): bool => \in_array($w, self::ENGLISH_STOPWORDS, true)));

        // short text: one "a"/"to" proves nothing, two English function words do ("is not", "if … and")
        return \count($words) < 8 ? $english >= 2 : $english / \count($words) > 0.12;
    }

    /** @return list<string> */
    private function all(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $m);

        return array_map(static fn (string $s): string => (string) preg_replace('/\s+/', ' ', $s), $m[0]);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<string> items of $a not in $b (multiset)
     */
    private function diffMultiset(array $a, array $b): array
    {
        foreach ($b as $item) {
            if (false !== ($k = array_search($item, $a, true))) {
                unset($a[$k]);
            }
        }

        return array_values($a);
    }
}
