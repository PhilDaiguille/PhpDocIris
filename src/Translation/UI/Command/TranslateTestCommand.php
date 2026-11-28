<?php

declare(strict_types=1);

namespace App\Translation\UI\Command;

use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:translate:test', 'Translate a text with the configured engine (smoke test for the AI setup)')]
final readonly class TranslateTestCommand
{
    public function __construct(private TranslationEngineInterface $engine)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Text to translate')] string $text,
        #[Option('Source language')] string $from = 'en',
        #[Option('Target language')] string $to = 'es',
    ): int {
        $result = $this->engine->translate(new TranslationRequest($text, new LanguageCode($from), new LanguageCode($to)));

        $io->definitionList(['Engine' => $result->engine], ['Model' => $result->model]);
        $io->writeln($result->text);

        return Command::SUCCESS;
    }
}
