<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Infrastructure\TranslationEngine\Fake\FakeTranslationEngine;

final class FakeTranslationEngineTest extends TranslationEngineContractTestCase
{
    protected function createEngine(): TranslationEngineInterface
    {
        return new FakeTranslationEngine();
    }

    public function testItAppliesTheGlossary(): void
    {
        $result = $this->createEngine()->translate(new TranslationRequest('the function', new LanguageCode('en'), new LanguageCode('es'), ['function' => 'función']));

        self::assertSame('[es] the función', $result->text);
    }
}
