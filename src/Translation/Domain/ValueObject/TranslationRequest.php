<?php

declare(strict_types=1);

namespace App\Translation\Domain\ValueObject;

final readonly class TranslationRequest
{
    /**
     * @param array<string, string> $glossary source term => validated target term
     */
    public function __construct(
        public string $text,
        public LanguageCode $sourceLanguage,
        public LanguageCode $targetLanguage,
        public array $glossary = [],
        public ?string $format = null, // "xml", "markdown"… hints the engine, never trusted for structure
        // Update mode: the source this text replaces and its existing translation (keep wording, change only what's needed)
        public ?string $previousSource = null,
        public ?string $previousTranslation = null,
        // For consistency only, never to translate: file path, previously translated neighbour block…
        public ?string $context = null,
    ) {
    }

    public function isUpdate(): bool
    {
        return null !== $this->previousTranslation;
    }

    public function sourceHash(): SourceHash
    {
        return SourceHash::fromText($this->text);
    }
}
