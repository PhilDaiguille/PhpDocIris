<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Infrastructure\TranslationEngine\SymfonyAi\OllamaHealth;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OllamaHealthTest extends TestCase
{
    public function testAPulledModelIsHealthy(): void
    {
        self::assertNull($this->health(new JsonMockResponse(['models' => [['name' => 'qwen3:1.7b']]]))->problem());
    }

    public function testAMissingModelSaysHowToPullIt(): void
    {
        self::assertStringContainsString('ollama-pull', (string) $this->health(new JsonMockResponse(['models' => [['name' => 'gemma3:1b']]]))->problem());
    }

    public function testAnUnreachableOllamaIsReported(): void
    {
        self::assertStringContainsString('injoignable', (string) $this->health(new MockResponse('', ['error' => 'Connection refused']))->problem());
    }

    public function testOtherEnginesAreNotChecked(): void
    {
        self::assertNull(new OllamaHealth(new MockHttpClient(), new ArrayAdapter(), 'qwen3:1.7b', 'fake')->problem());
    }

    private function health(MockResponse $response): OllamaHealth
    {
        return new OllamaHealth(new MockHttpClient($response, 'http://ollama:11434'), new ArrayAdapter(), 'qwen3:1.7b', 'symfony_ai');
    }
}
