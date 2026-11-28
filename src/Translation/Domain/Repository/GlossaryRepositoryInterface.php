<?php

declare(strict_types=1);

namespace App\Translation\Domain\Repository;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\ValueObject\LanguageCode;

interface GlossaryRepositoryInterface
{
    /** @return array<string, string> term => translation */
    public function glossaryFor(Project $project, LanguageCode $targetLanguage): array;

    /** @return array<string, string> forbidden target wording => replacement */
    public function forbiddenFor(Project $project, LanguageCode $targetLanguage): array;
}
