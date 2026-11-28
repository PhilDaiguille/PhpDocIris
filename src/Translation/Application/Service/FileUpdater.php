<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Domain\Service\UpdateRegionFinder;
use App\Synchronization\Domain\ValueObject\UpdateRegion;
use App\Translation\Domain\Service\Indentation;
use App\Translation\Domain\Service\MarkupValidator;
use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\FileUpdateResult;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;

/**
 * Updates a translated php/doc file after an EN change. PHP owns the structure:
 * the engine only rewrites small blocks, every block is validated, the file is re-assembled here.
 */
final readonly class FileUpdater
{
    private const int MAX_REGION_LINES = 120;

    // shortcut: bigger blocks are left to humans, raise once models handle it
    private const int ATTEMPTS = 2;

    public function __construct(
        private UpdateRegionFinder $regions,
        private TranslationEngineInterface $engine,
        private MarkupValidator $validator,
        private RevisionHeaderParser $headers,
        private NewFileTranslator $newText,
    ) {
    }

    /**
     * @param array<string, string>                      $glossary
     * @param callable(int $done, int $total): void|null $progress
     */
    public function update(
        string $enOld,
        string $enNew,
        string $translation,
        string $enHeadRevision,
        LanguageCode $sourceLanguage,
        LanguageCode $targetLanguage,
        array $glossary = [],
        ?callable $progress = null,
        ?string $path = null,
    ): FileUpdateResult {
        $context = null !== $path ? "File: {$path} (PHP manual, DocBook XML)" : null;
        $regions = $this->regions->find($enOld, $enNew, $translation);
        $lines = explode("\n", $translation);
        $errors = [];
        $applied = 0;
        $engine = 'none';
        $model = 'none';

        $replacements = [];
        foreach ($regions as $i => $region) {
            $progress && $progress($i, \count($regions));
            $label = \sprintf('Bloc %d (lignes %d-%d)', $i + 1, $region->esStart + 1, max($region->esStart + 1, $region->esEnd));

            if ($this->alreadyDeclared($region, $translation)) {
                // The translators already added these entities without moving EN-Revision: adding them again would duplicate them.
                ++$applied;
                continue;
            }
            // Pure EN insertion (new section, changelog row…): nothing to keep, plain translation.
            $inserted = '' === trim($region->enOld) && '' === trim($region->esOld);
            if (!$inserted && trim($region->esOld) === trim($region->enOld)) {
                // Never translated (code, example output…): take the new English as is, no model call.
                // Unless the lines EN added are prose: around them only markup was identical (.ent rows, blank lines).
                $addedLines = array_diff(explode("\n", $region->enNew), explode("\n", $region->enOld));
                if (!$this->validator->looksEnglish(implode("\n", $addedLines))) {
                    $replacements[] = [$region, $region->enNew];
                    ++$applied;
                    continue;
                }
                $inserted = true;
            }
            if ($inserted) {
                // Like a new file: markup and indentation copied from EN, only the prose goes to the model.
                $added = $this->newText->translateBlocks($region->enNew, $sourceLanguage, $targetLanguage, $glossary, path: $path);
                $replacements[] = [$region, $added->content];
                if ('none' !== $added->engine) {
                    [$engine, $model] = [$added->engine, $added->model];
                }
                if ($added->appliedRegions === $added->regions) {
                    ++$applied;
                }
                foreach ($added->errors as $error) {
                    $errors[] = "{$label} : {$error}";
                }
                continue;
            }
            if ($region->lineCount() > self::MAX_REGION_LINES) {
                $errors[] = "{$label} : trop grand pour une mise à jour automatique, à faire à la main.";
                continue;
            }

            $regionErrors = [];
            for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
                $result = $this->engine->translate(new TranslationRequest(
                    $region->enNew, $sourceLanguage, $targetLanguage, $glossary, 'xml', $region->enOld, $region->esOld, $context,
                ));
                [$engine, $model] = [$result->engine, $result->model];
                $regionErrors = $this->validator->validateRegion($region->enNew, $result->text, (string) $targetLanguage);
                if ([] === $regionErrors) {
                    // Small models reflow lines even when told to keep the block: same words ⇒ keep the original bytes.
                    $sameWords = preg_replace('/\s+/', ' ', trim($result->text)) === preg_replace('/\s+/', ' ', trim($region->esOld));
                    $replacements[] = [$region, $sameWords ? $region->esOld : Indentation::match($region->esOld, $result->text)];
                    ++$applied;
                    break;
                }
            }
            foreach ($regionErrors as $error) {
                $errors[] = "{$label} : {$error} (traduction actuelle conservée)";
            }
        }
        $progress && $progress(\count($regions), \count($regions));

        // Bottom-up so earlier line numbers stay valid.
        foreach (array_reverse($replacements) as [$region, $text]) {
            array_splice($lines, $region->esStart, $region->esEnd - $region->esStart, '' === $text && $region->esStart === $region->esEnd ? [] : explode("\n", $text));
        }
        $content = $this->bumpRevision(implode("\n", $lines), $enHeadRevision, $applied === \count($regions));

        // an .ent file is a list of entity declarations, not an XML document
        $document = null === $path || !str_ends_with($path, '.ent');
        foreach ($document ? [...$this->validator->validateDocument($content), ...$this->validator->compareStructure($enNew, $content)] : [] as $error) {
            $errors[] = 'Document : '.$error;
        }

        return new FileUpdateResult($content, \count($regions), $applied, $errors, $engine, $model);
    }

    /** Every entity the EN change declares is already declared somewhere else in the translation. */
    private function alreadyDeclared(UpdateRegion $region, string $translation): bool
    {
        $names = static fn (string $text): array => preg_match_all('/<!ENTITY\s+(?:%\s*)?([\w.:-]+)/', $text, $m) ? $m[1] : [];
        $added = array_diff($names($region->enNew), $names($region->enOld));
        $declared = $names($translation);

        return [] !== $added && [] === array_diff($added, $declared);
    }

    /** EN-Revision only moves forward when every block was updated: a partial update must stay "outdated". */
    private function bumpRevision(string $content, string $enHeadRevision, bool $complete): string
    {
        if (!$complete || null === $this->headers->parse($content)) {
            return $content;
        }

        return (string) preg_replace('/(<!--\s*EN-Revision:\s*)\S+/i', '${1}'.$enHeadRevision, $content, 1);
    }
}
