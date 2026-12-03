<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\TranslationEngine\SymfonyAi;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SymfonyAiTranslationEngine implements TranslationEngineInterface
{
    public function __construct(
        #[Autowire(service: 'ai.platform.ollama')]
        private PlatformInterface $platform,
        #[Autowire(env: 'AI_MODEL')]
        private string $model,
        #[Autowire(env: 'float:AI_TEMPERATURE')]
        private float $temperature,
        #[Autowire(env: 'bool:AI_THINK')]
        private bool $think,
        #[Autowire(env: 'int:AI_NUM_THREADS')]
        private int $threads,
        #[Autowire('%kernel.project_dir%/prompts')]
        private string $promptDir,
    ) {
    }

    public function translate(TranslationRequest $request): TranslationResult
    {
        $messages = new MessageBag(
            Message::forSystem((string) file_get_contents($this->promptDir.($request->isUpdate() ? '/translator_update.md' : '/translator.md'))),
            Message::ofUser($this->buildUserMessage($request)),
        );

        $content = $this->platform
            ->invoke($this->model, $messages, [
                'temperature' => $this->temperature,
                'think' => $this->think,
                // llama.cpp grabs every core by default; in a shared VM/VPS that thrashes (0.5 tok/s vs 90 with 4-8).
                'num_thread' => $this->threads,
                // Small models sometimes loop forever: cap the output to ~2x the source size (≈ 3 chars/token).
                'num_predict' => max(256, (int) (\strlen($request->previousTranslation ?? $request->text) / 3 * 2)),
            ])
            ->getResult()
            ->getContent();

        if (!\is_string($content)) {
            throw new \UnexpectedValueException('Translation model did not return text.');
        }

        return new TranslationResult($this->stripThinking($content), 'symfony_ai', $this->model);
    }

    private function buildUserMessage(TranslationRequest $request): string
    {
        $context = null !== $request->context ? "CONTEXT (do not translate):\n{$request->context}\n\n" : '';
        if ($request->isUpdate()) {
            return $context.\sprintf(
                "Target language: %s\nGlossary (mandatory):\n%s\nENGLISH BEFORE:\n%s\n\nENGLISH AFTER:\n%s\n\nCURRENT TRANSLATION:\n%s",
                $this->languageName((string) $request->targetLanguage),
                $this->glossary($request),
                $request->previousSource,
                $request->text,
                $request->previousTranslation,
            );
        }

        return $context.\sprintf(
            "Translate from %s to %s.\nFormat: %s\nGlossary (mandatory):\n%s\nTEXT:\n%s",
            $this->languageName((string) $request->sourceLanguage),
            $this->languageName((string) $request->targetLanguage),
            $request->format ?? 'plain text',
            $this->glossary($request),
            $request->text,
        );
    }

    private function glossary(TranslationRequest $request): string
    {
        $glossary = '';
        // Entities (&string;) are never translated: a term matching one only pushes the model to rewrite it ("cadena").
        $text = (string) preg_replace('/&[\w.:-]+;/', ' ', $request->text);
        foreach ($request->glossary as $source => $target) {
            // Only the terms this block uses: a 100+ term dictionary would drown a small model.
            if (1 === preg_match('/\b'.preg_quote((string) $source, '/').'\b/iu', $text)) {
                $glossary .= "- {$source} => {$target}\n";
            }
        }

        return '' === $glossary ? "(none)\n" : $glossary;
    }

    /** Small models follow "Spanish" far better than "es". */
    private function languageName(string $code): string
    {
        return \Locale::getDisplayLanguage($code, 'en') ?: $code;
    }

    /**
     * Small models wrap the answer: <think>…</think> (Qwen3), "/no_think" echoes (Ollama's Qwen3 template),
     * markdown fences, echoed labels or delimiters. Anything left that breaks markup is caught by the validator.
     */
    private function stripThinking(string $content): string
    {
        $content = (string) preg_replace(['#<think>.*?</think>#s', '#\s*/no_think\b#', '#^\s*(?:<<<|>>>)\s*$#m'], '', $content);
        $content = (string) preg_replace('/^\s*(?:TEXT|TRANSLATION|CURRENT TRANSLATION|ENGLISH AFTER|UPDATED TRANSLATION)\s*:\s*\n/i', '', ltrim($content, "\n"));

        return trim((string) preg_replace('/^\s*```[\w-]*\n|\n?```\s*$/', '', rtrim($content)), "\n");
    }
}
