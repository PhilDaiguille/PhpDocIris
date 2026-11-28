<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\TranslationEngine;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;
use App\Translation\Infrastructure\TranslationEngine\Fake\FakeTranslationEngine;
use App\Translation\Infrastructure\TranslationEngine\SymfonyAi\SymfonyAiTranslationEngine;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/** Picks the engine named by TRANSLATION_ENGINE. Register new engines in the locator below. */
#[AsAlias(TranslationEngineInterface::class)]
final readonly class ConfiguredTranslationEngine implements TranslationEngineInterface
{
    public function __construct(
        #[AutowireLocator([
            'fake' => FakeTranslationEngine::class,
            'symfony_ai' => SymfonyAiTranslationEngine::class,
        ])]
        private ContainerInterface $engines,
        #[Autowire(env: 'TRANSLATION_ENGINE')]
        private string $engine,
    ) {
    }

    public function translate(TranslationRequest $request): TranslationResult
    {
        if (!$this->engines->has($this->engine)) {
            throw new \LogicException(\sprintf('Unknown translation engine "%s".', $this->engine));
        }

        return $this->engines->get($this->engine)->translate($request);
    }
}
