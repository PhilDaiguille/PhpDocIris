<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\TranslationEngine\Fake;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;

/** Deterministic engine for tests and offline development. */
final class FakeTranslationEngine implements TranslationEngineInterface
{
    public function translate(TranslationRequest $request): TranslationResult
    {
        return new TranslationResult(
            \sprintf('[%s] %s', $request->targetLanguage, strtr($request->text, $request->glossary)),
            'fake',
            'fake',
        );
    }
}
