<?php

declare(strict_types=1);

namespace App\Translation\Domain\Repository;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\Entity\Translation;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\SourceHash;

interface TranslationRepositoryInterface
{
    /** A non-rejected translation of the exact same source text, if any. */
    public function findReusable(Project $project, LanguageCode $targetLanguage, SourceHash $hash): ?Translation;

    /** @return array<string, string> term => translation */
    public function glossaryFor(Project $project, LanguageCode $targetLanguage): array;

    public function save(Translation $translation): void;
}
