<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Infrastructure\TranslationEngine\SymfonyAi\SymfonyAiTranslationEngine;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Test\MockPlatformFactory;

final class SymfonyAiTranslationEngineTest extends TranslationEngineContractTestCase
{
    private string $sent = '';

    private string $answer = "<think>reasoning…</think>\nHola mundo";

    /** @var array<string, mixed> */
    private array $options = [];

    protected function createEngine(): TranslationEngineInterface
    {
        $platform = MockPlatformFactory::createPlatform(function (Model $model, array|string|object $input, array $options): string {
            $this->sent = json_encode($input, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            $this->options = $options;

            return $this->answer;
        });

        return new SymfonyAiTranslationEngine($platform, 'qwen3:0.6b', 0.1, false, 4, \dirname(__DIR__, 2).'/prompts');
    }

    public function testItStripsThinkingAndSendsPromptGlossaryAndTemperature(): void
    {
        $result = $this->createEngine()->translate(new TranslationRequest(
            'Hello <function>strlen</function>',
            new LanguageCode('en'),
            new LanguageCode('es'),
            ['function' => 'función'],
            'xml',
        ));

        self::assertSame('Hola mundo', $result->text);
        self::assertSame('qwen3:0.6b', $result->model);
        self::assertSame(0.1, $this->options['temperature']);
        self::assertFalse($this->options['think']);
        self::assertSame(256, $this->options['num_predict'], 'Output is always capped');
        self::assertSame(4, $this->options['num_thread']);

        // Payload as normalized for the provider: system prompt + user message.
        self::assertStringContainsString('Never translate', $this->sent);
        self::assertStringContainsString('- function => función', $this->sent);
        self::assertStringContainsString('Translate from English to Spanish.', $this->sent);
        self::assertStringContainsString('Format: xml', $this->sent);
        self::assertStringContainsString('Hello <function>strlen</function>', $this->sent);
    }

    public function testUpdateModeSendsBothEnglishVersionsAndTheCurrentTranslation(): void
    {
        $result = $this->createEngine()->translate(new TranslationRequest(
            'set to the username', new LanguageCode('en'), new LanguageCode('es'),
            previousSource: 'set to the user name', previousTranslation: 'el nombre de usuario',
        ));

        self::assertSame('Hola mundo', $result->text);
        self::assertStringContainsString('You update an existing translation', $this->sent);
        self::assertStringContainsString('ENGLISH BEFORE:\nset to the user name', $this->sent);
        self::assertStringContainsString('ENGLISH AFTER:\nset to the username', $this->sent);
        self::assertStringContainsString('CURRENT TRANSLATION:\nel nombre de usuario', $this->sent);
    }

    public function testAGlossaryTermFoundOnlyInAnEntityIsNotSent(): void
    {
        // Real failure (php/doc-en#6181): "string => string (no traducir: cadena)" made qwen3 drop &string; for "cadena".
        $this->createEngine()->translate(new TranslationRequest(
            'Returns the shared secret as a 32-byte &string;.', new LanguageCode('en'), new LanguageCode('es'),
            ['string' => 'string (no traducir: cadena)', 'secret' => 'secreto'],
            previousSource: 'A 32-byte random string.', previousTranslation: 'Una string aleatoria de 32 bytes.',
        ));

        self::assertStringNotContainsString('- string =>', $this->sent);
        self::assertStringContainsString('- secret => secreto', $this->sent);
    }

    public function testEchoedDelimitersLabelsAndNoThinkAreRemoved(): void
    {
        $this->answer = "TEXT:\n<<<\n  Hola <varname>x</varname>\n>>> /no_think";

        $result = $this->createEngine()->translate(new TranslationRequest('Hello <varname>x</varname>', new LanguageCode('en'), new LanguageCode('es'), context: 'File: a.xml'));

        self::assertSame('  Hola <varname>x</varname>', $result->text);
        self::assertStringContainsString('CONTEXT (do not translate):\\nFile: a.xml', $this->sent);
        self::assertStringNotContainsString('<<<', $this->sent, 'No delimiters left for the model to echo');
    }
}
