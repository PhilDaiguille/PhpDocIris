<?php

declare(strict_types=1);

namespace App\Translation\Domain\Service;

use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;

interface TranslationEngineInterface
{
    public function translate(TranslationRequest $request): TranslationResult;
}
