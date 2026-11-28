<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\TranslationEngine\SymfonyAi;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Says why a generation would fail before anyone clicks: Ollama down, or AI_MODEL never pulled. */
final readonly class OllamaHealth
{
    public function __construct(
        #[Autowire(service: 'ollama.client')]
        private HttpClientInterface $client,
        private CacheInterface $cache,
        #[Autowire(env: 'AI_MODEL')]
        private string $model,
        #[Autowire(env: 'TRANSLATION_ENGINE')]
        private string $engine,
    ) {
    }

    /** @return string|null the problem, null when the model is ready (or another engine is used) */
    public function problem(): ?string
    {
        if ('symfony_ai' !== $this->engine) {
            return null;
        }

        return $this->cache->get('ollama_health_'.md5($this->model), function (ItemInterface $item): ?string {
            $item->expiresAfter(60);
            try {
                $models = array_column($this->client->request('GET', '/api/tags', ['timeout' => 3])->toArray()['models'] ?? [], 'name');
            } catch (\Throwable $throwable) {
                return 'Ollama est injoignable ('.$throwable->getMessage().') : aucune génération possible.';
            }
            // "qwen3:1.7b" is listed as is; a bare "name" means ":latest"
            $wanted = str_contains($this->model, ':') ? $this->model : $this->model.':latest';

            return \in_array($wanted, $models, true) ? null : \sprintf("Le modèle %s n'est pas téléchargé dans Ollama : lance « docker compose run --rm ollama-pull ».", $this->model);
        });
    }
}
