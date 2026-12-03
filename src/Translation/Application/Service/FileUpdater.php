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
use Symfony\Contracts\Service\ResetInterface;

/**
 * Updates a translated php/doc file after an EN change. PHP owns the structure:
 * the engine only rewrites small blocks, every block is validated, the file is re-assembled here.
 */
final class FileUpdater implements ResetInterface
{
    private const int MAX_REGION_LINES = 120;

    // shortcut: bigger blocks are left to humans, raise once models handle it
    private const int ATTEMPTS = 2;

    /**
     * Validated answers of this run: one EN change is often repeated in many files of an issue (13 sodium pages),
     * the model translates it once. Emptied after each Messenger message (kernel.reset).
     *
     * @var array<string, array{string, string, string}> key => [text, engine, model]
     */
    private array $done = [];

    public function __construct(
        private readonly UpdateRegionFinder $regions,
        private readonly TranslationEngineInterface $engine,
        private readonly MarkupValidator $validator,
        private readonly RevisionHeaderParser $headers,
        private readonly NewFileTranslator $newText,
    ) {
    }

    public function reset(): void
    {
        $this->done = [];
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
            if (!$this->newText->hasProse($region->enNew)) {
                // EN now holds no prose (e.g. a sentence replaced by an entity): nothing to translate, copy it as is.
                $replacements[] = [$region, $region->enNew];
                ++$applied;
                continue;
            }
            if (preg_replace('/\s+/', ' ', trim($region->enOld)) === preg_replace('/\s+/', ' ', trim($region->enNew))) {
                // EN only re-wrapped or re-indented: the translation stays as it is.
                $replacements[] = [$region, $region->esOld];
                ++$applied;
                continue;
            }
            if ($region->lineCount() > self::MAX_REGION_LINES) {
                $errors[] = "{$label} : trop grand pour une mise à jour automatique, à faire à la main.";
                continue;
            }
            $key = hash('xxh128', serialize([$region->enOld, $region->enNew, $region->esOld, $glossary, (string) $targetLanguage]));
            if (isset($this->done[$key])) {
                [$text, $engine, $model] = $this->done[$key];
                $replacements[] = [$region, $text];
                ++$applied;
                continue;
            }

            $regionErrors = [];
            for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
                $result = $this->engine->translate(new TranslationRequest(
                    $region->enNew, $sourceLanguage, $targetLanguage, $glossary, 'xml', $region->enOld, $region->esOld, $context,
                ));
                [$engine, $model] = [$result->engine, $result->model];
                $text = $this->renameTags($region, $this->newText->restoreEntities($region->enNew, $result->text));
                $regionErrors = $this->validator->validateRegion($region->enNew, $text, (string) $targetLanguage);
                if ([] === $regionErrors) {
                    // Small models reflow lines even when told to keep the block: same words ⇒ keep the original bytes.
                    $sameWords = preg_replace('/\s+/', ' ', trim($text)) === preg_replace('/\s+/', ' ', trim($region->esOld));
                    // layout reference: the old translation, or EN-new when the answer follows its lines (para ⇒ simpara + a line)
                    $layout = substr_count($text, "\n") !== substr_count($region->esOld, "\n") && substr_count($text, "\n") === substr_count($region->enNew, "\n") ? $region->enNew : $region->esOld;
                    $replacements[] = [$region, $sameWords ? $region->esOld : Indentation::match($layout, $text)];
                    $this->done[$key] = [end($replacements)[1], $engine, $model];
                    ++$applied;
                    break;
                }
            }
            if ([] !== $regionErrors && $this->anchors($region->enNew) !== $this->anchors($region->enOld)) {
                // EN added paragraphs/rows: small models merge them. PHP splits the block, the model translates each prose part.
                $split = $this->newText->translateBlocks($region->enNew, $sourceLanguage, $targetLanguage, $glossary, path: $path);
                $replacements[] = [$region, $split->content];
                [$engine, $model] = 'none' !== $split->engine ? [$split->engine, $split->model] : [$engine, $model];
                if ($split->appliedRegions === $split->regions) {
                    $this->done[$key] = [$split->content, $split->engine, $split->model];
                    ++$applied;
                    $regionErrors = [];
                } else {
                    // EN structure kept (new sections, renamed tags), only the parts the model failed stay in English
                    // for the reviewer; the block is not counted, so EN-Revision does not move.
                    foreach ($split->errors as $error) {
                        $errors[] = "{$label} : {$error}"; // already ends with "(laissé en anglais)"
                    }
                    continue;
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

    /**
     * EN renamed a tag (<para> ⇒ <simpara>) and the model kept the old translation's tag: same rename on the answer.
     * Only a one-to-one rename (one tag name gone, one new, same counts); anything else is left to the validator.
     */
    private function renameTags(UpdateRegion $region, string $text): string
    {
        $names = static fn (string $t): array => array_count_values(preg_match_all('#<([a-zA-Z][\w:-]*)[\s>]#', $t, $m) ? $m[1] : []);
        [$old, $new] = [$names($region->enOld), $names($region->enNew)];
        $gone = array_diff_key($old, $new);
        $added = array_diff_key($new, $old);
        if (1 !== \count($gone) || 1 !== \count($added) || reset($gone) !== reset($added) || isset($names($text)[key($added)])) {
            return $text;
        }
        [$from, $to] = [preg_quote(key($gone), '#'), key($added)];

        return (string) preg_replace('#<(/?)'.$from.'(?=[\s>])#', '<${1}'.$to, $text);
    }

    private function anchors(string $text): int
    {
        return \count(array_filter(explode("\n", $text), UpdateRegionFinder::isAnchor(...)));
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
