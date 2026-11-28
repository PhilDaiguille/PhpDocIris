<?php

declare(strict_types=1);

namespace App\Translation\Application\Command;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\Entity\Translation;
use App\Translation\Domain\Repository\TranslationRepositoryInterface;
use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class TranslateSegmentHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TranslationRepositoryInterface $translations,
        private TranslationEngineInterface $engine,
    ) {
    }

    public function __invoke(TranslateSegment $command): Translation
    {
        $project = $this->entityManager->find(Project::class, $command->projectId)
            ?? throw new UnrecoverableMessageHandlingException(\sprintf('Project %d not found.', $command->projectId));

        $target = new LanguageCode($project->getTargetLanguage());
        $request = new TranslationRequest(
            $command->text,
            new LanguageCode($project->getSourceLanguage()),
            $target,
            $this->translations->glossaryFor($project, $target),
            $command->format,
        );

        // Same source text already translated: never call the model twice.
        if (($existing = $this->translations->findReusable($project, $target, $request->sourceHash())) instanceof Translation) {
            return $existing;
        }

        $translation = Translation::propose($project, $command->filePath, $request, $this->engine->translate($request));
        $this->translations->save($translation);

        return $translation;
    }
}
