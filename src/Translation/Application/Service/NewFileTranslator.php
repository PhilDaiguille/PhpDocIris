<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Synchronization\Domain\Service\UpdateRegionFinder;
use App\Translation\Domain\Service\Indentation;
use App\Translation\Domain\Service\MarkupValidator;
use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\FileUpdateResult;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;

/**
 * First translation of a php/doc file. PHP keeps the structure: markup-only lines, CDATA code and
 * blank lines are copied, only the prose blocks between them go through the engine, each one validated.
 */
final readonly class NewFileTranslator
{
    private const int MAX_BLOCK_LINES = 120;

    private const int ATTEMPTS = 2;

    public function __construct(
        private TranslationEngineInterface $engine,
        private MarkupValidator $validator,
    ) {
    }

    /**
     * @param array<string, string>                      $glossary
     * @param callable(int $done, int $total): void|null $progress
     */
    public function translate(
        string $source,
        string $enRevision,
        string $maintainer,
        LanguageCode $sourceLanguage,
        LanguageCode $targetLanguage,
        array $glossary = [],
        ?callable $progress = null,
        ?string $path = null,
    ): FileUpdateResult {
        if (str_contains($source, '<?do-not-translate?>')) {
            throw new \DomainException('Fichier marqué « do-not-translate » : il ne doit pas être traduit.');
        }
        $body = $this->translateBlocks($source, $sourceLanguage, $targetLanguage, $glossary, $progress, $path);
        $content = $this->withHeader(
            $body->content,
            $enRevision,
            $maintainer,
            $body->appliedRegions === $body->regions ? 'ready' : 'wip', // revcheck "Work in progress" while blocks are still English
        );
        $errors = $body->errors;
        $document = null === $path || !str_ends_with($path, '.ent'); // an .ent file is not an XML document
        foreach ($document ? [...$this->validator->validateDocument($content), ...$this->validator->compareStructure($source, $content)] : [] as $error) {
            $errors[] = 'Document : '.$error;
        }

        return new FileUpdateResult($content, $body->regions, $body->appliedRegions, $errors, $body->engine, $body->model);
    }

    /**
     * Translates the prose blocks of an XML fragment (whole file or a section added in EN), structure copied.
     *
     * @param array<string, string>                      $glossary
     * @param callable(int $done, int $total): void|null $progress
     */
    public function translateBlocks(
        string $source,
        LanguageCode $sourceLanguage,
        LanguageCode $targetLanguage,
        array $glossary = [],
        ?callable $progress = null,
        ?string $path = null,
    ): FileUpdateResult {
        $parts = $this->split(explode("\n", $source));
        $previous = null; // last translated block, sent as context for consistent terminology
        $toTranslate = array_keys(array_filter($parts, static fn (array $p): bool => $p['translate']));
        $errors = [];
        $done = 0;
        $engine = 'none';
        $model = 'none';

        foreach ($toTranslate as $n => $i) {
            $progress && $progress($n, \count($toTranslate));
            $text = implode("\n", $parts[$i]['lines']);
            $label = \sprintf('Bloc %d (ligne %d)', $n + 1, $parts[$i]['line'] + 1);
            if (\count($parts[$i]['lines']) > self::MAX_BLOCK_LINES) {
                $errors[] = "{$label} : trop grand, laissé en anglais.";
                continue;
            }

            $blockErrors = [];
            for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
                $result = $this->engine->translate(new TranslationRequest(
                    $text, $sourceLanguage, $targetLanguage, $glossary, 'xml',
                    context: $this->context($path, $previous),
                ));
                [$engine, $model] = [$result->engine, $result->model];
                $answer = $this->restoreEntities($text, $result->text);
                $blockErrors = $this->validator->validateRegion($text, $answer, (string) $targetLanguage);
                if ([] === $blockErrors) {
                    $parts[$i]['lines'] = explode("\n", Indentation::match($text, $answer));
                    $previous = $answer;
                    ++$done;
                    break;
                }
            }
            foreach ($blockErrors as $error) {
                $errors[] = "{$label} : {$error} (laissé en anglais)";
            }
        }
        $progress && $progress(\count($toTranslate), \count($toTranslate));

        return new FileUpdateResult(implode("\n", array_merge(...array_column($parts, 'lines'))), \count($toTranslate), $done, $errors, $engine, $model);
    }

    private function context(?string $path, ?string $previous): ?string
    {
        $lines = array_filter([
            null !== $path ? "File: {$path} (PHP manual, DocBook XML)" : null,
            null !== $previous ? "Previous block, already translated:\n".mb_substr(trim($previous), -600) : null,
        ]);

        return [] === $lines ? null : implode("\n", $lines);
    }

    /**
     * Groups lines into fixed parts (copied) and prose blocks (translated).
     *
     * @param list<string> $lines
     *
     * @return list<array{line: int, lines: list<string>, translate: bool}>
     */
    private function split(array $lines): array
    {
        $parts = [];
        $open = null; // inside a multi-line CDATA section or XML comment: copied as is
        foreach ($lines as $n => $line) {
            $fixed = null !== $open || '' === trim($line) || UpdateRegionFinder::isAnchor($line);
            foreach (['<![CDATA[' => ']]>', '<!--' => '-->'] as $start => $end) {
                if (null === $open && false !== ($at = strpos($line, $start))) {
                    $fixed = true;
                    if (!str_contains(substr($line, $at), $end)) {
                        $open = $end;
                    }
                } elseif ($open === $end && str_contains($line, $end)) {
                    $open = null;
                }
            }

            $last = array_key_last($parts);
            if (null !== $last && $parts[$last]['fixed'] === $fixed) {
                $parts[$last]['lines'][] = $line;
            } else {
                $parts[] = ['line' => $n, 'lines' => [$line], 'fixed' => $fixed];
            }
        }

        return array_map(fn (array $p): array => [
            'line' => $p['line'],
            'lines' => $p['lines'],
            'translate' => !$p['fixed'] && $this->hasProse(implode("\n", $p['lines'])),
        ], $parts);
    }

    /**
     * Small models write "string" for &string; (the old translation often did too): an entity missing from the answer
     * whose name appears exactly once as a bare word is put back; "/false;" or "false;" (the & lost or mangled)
     * too, when there are as many as missing ones. The validator still checks the result.
     */
    public function restoreEntities(string $source, string $text): string
    {
        preg_match_all('/&([\w.:-]+);/', $source, $m);
        foreach (array_count_values($m[1]) as $name => $count) {
            $mangled = '/(?<![&\w.:-])[\/\\\\#%$@]?'.preg_quote((string) $name, '/').';/';
            if ($count - substr_count($text, "&{$name};") === preg_match_all($mangled, $text)) {
                $text = (string) preg_replace($mangled, "&{$name};", $text);
            }
            $name = (string) $name;
            $bare = '/(?<![&\w.:-])'.preg_quote($name, '/').'(?![\w.:;-])/';
            if (!str_contains($text, "&{$name};") && 1 === preg_match_all($bare, $text)) {
                $text = (string) preg_replace($bare, "&{$name};", $text);
            }
        }

        return $text;
    }

    /** Words left once tags, identifier elements and entities are removed. */
    public function hasProse(string $text): bool
    {
        $prose = (string) preg_replace('#<(function|varname|constant|classname|methodname|parameter|type|filename|code|literal)(?:\s[^>]*)?>.*?</\1>|<[^>]*>|&[\w.:-]+;#s', ' ', $text);

        return 1 === preg_match('/\p{L}{3,}/u', $prose);
    }

    /** php/doc-* convention: EN-Revision + Reviewed lines right after the XML declaration, replacing $Revision$. */
    private function withHeader(string $content, string $enRevision, string $maintainer, string $status): string
    {
        $header = "<!-- EN-Revision: {$enRevision} Maintainer: {$maintainer} Status: {$status} -->\n<!-- Reviewed: no -->";
        $content = (string) preg_replace('/^[ \t]*<!--\s*\$Revision\$\s*-->[ \t]*\n/m', '', $content, 1);

        return 1 === preg_match('/^<\?xml[^>]*\?>\n/', $content)
            ? (string) preg_replace('/^(<\?xml[^>]*\?>\n)/', '$1'.$header."\n", $content, 1)
            : $header."\n".$content;
    }
}
