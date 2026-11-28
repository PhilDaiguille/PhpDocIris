<?php

declare(strict_types=1);

namespace App\Translation\UI\Command;

use App\Translation\Application\Service\FileUpdater;
use App\Translation\Domain\ValueObject\LanguageCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Replays real php/doc-es updates (tests/fixtures/benchmark/<case>/: en-old, en-new, es + case.json) through
 * the same FileUpdater as the site, and writes a Markdown report to commit. Other model: AI_MODEL=qwen3:4b bin/console app:ai:benchmark.
 */
#[AsCommand('app:ai:benchmark', 'Replay real doc update cases with the configured engine and write a versioned report')]
final readonly class BenchmarkCommand
{
    public function __construct(
        private FileUpdater $updater,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Directory of the cases')] string $cases = 'tests/fixtures/benchmark',
        #[Option('Where the report goes')] string $output = 'docs/benchmarks',
    ): int {
        $rows = [];
        [$engine, $model] = ['?', '?'];
        foreach (glob("{$this->projectDir}/{$cases}/*/case.json") ?: [] as $caseFile) {
            $dir = \dirname($caseFile);
            /** @var array{path: string, enHeadRevision: string} $case */
            $case = json_decode((string) file_get_contents($caseFile), true, flags: \JSON_THROW_ON_ERROR);
            $io->write(\sprintf('%s … ', $case['path']));
            $start = microtime(true);
            $result = $this->updater->update(
                (string) file_get_contents("{$dir}/en-old.xml"),
                (string) file_get_contents("{$dir}/en-new.xml"),
                (string) file_get_contents("{$dir}/es.xml"),
                $case['enHeadRevision'],
                new LanguageCode('en'),
                new LanguageCode('es'),
                path: $case['path'],
            );
            $seconds = microtime(true) - $start;
            // the proposed file, to read what the model really wrote (var/ is not committed)
            @mkdir("{$this->projectDir}/var/benchmark", 0o777, true);
            file_put_contents("{$this->projectDir}/var/benchmark/".basename($dir).'.proposed', $result->content);
            [$engine, $model] = [$result->engine, $result->model];
            $io->writeln(\sprintf('%d/%d in %.1f s', $result->appliedRegions, $result->regions, $seconds));
            $rows[] = \sprintf('| `%s` | %d/%d | %.1f | %s |', $case['path'], $result->appliedRegions, $result->regions, $seconds,
                [] === $result->errors ? '—' : str_replace(['|', "\n"], ['\|', ' '], implode(' · ', $result->errors)));
        }
        if ([] === $rows) {
            $io->error("No case in {$cases}.");

            return Command::FAILURE;
        }

        $file = \sprintf('%s/%s/%s-%s.md', $this->projectDir, $output, date('Y-m-d'), preg_replace('/[^a-z0-9.]+/i', '-', $model));
        @mkdir(\dirname($file), 0o777, true);
        file_put_contents($file, implode("\n", [
            "# Benchmark {$model} ({$engine}) — ".date('Y-m-d'),
            '',
            'Real php/doc-es update cases (`'.$cases.'`), same `FileUpdater` as the site. Blocks = applied/changed EN blocks; an unapplied block keeps the old ES text.',
            '',
            '| File | Blocks applied | Seconds | Validation errors |',
            '|---|---|---|---|',
            ...$rows,
            '',
        ]));
        $io->success('Report: '.substr($file, \strlen($this->projectDir) + 1));

        return Command::SUCCESS;
    }
}
