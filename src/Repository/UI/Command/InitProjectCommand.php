<?php

declare(strict_types=1);

namespace App\Repository\UI\Command;

use App\Repository\Domain\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand('app:project:init', 'Register a documentation project (defaults: php/doc-en → php/doc-es)')]
final readonly class InitProjectCommand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Source repository')] string $source = 'php/doc-en',
        #[Argument('Target repository')] string $target = 'php/doc-es',
        #[Option('Source language')] string $from = 'en',
        #[Option('Target language')] string $to = 'es',
    ): int {
        $project = new Project($target, $source, $target, $from, $to);

        $violations = $this->validator->validate($project);
        if (\count($violations) > 0) {
            $io->error((string) $violations);

            return Command::FAILURE;
        }

        $this->entityManager->persist($project);
        $this->entityManager->flush();

        $io->success(\sprintf('Project %s → %s (%s → %s) registered.', $source, $target, $from, $to));

        return Command::SUCCESS;
    }
}
