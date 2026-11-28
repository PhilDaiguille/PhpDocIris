<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use PHPUnit\Framework\TestCase;

/** Every engine must pass this: extend it and implement createEngine(). */
abstract class TranslationEngineContractTestCase extends TestCase
{
    abstract protected function createEngine(): TranslationEngineInterface;

    public function testItReturnsANonEmptyTranslationWithEngineAndModel(): void
    {
        $result = $this->createEngine()->translate(new TranslationRequest('Hello world', new LanguageCode('en'), new LanguageCode('es')));

        self::assertNotSame('', trim($result->text));
        self::assertNotSame('', $result->engine);
        self::assertNotSame('', $result->model);
    }
}
