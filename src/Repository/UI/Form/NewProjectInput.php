<?php

declare(strict_types=1);

namespace App\Repository\UI\Form;

use App\Repository\Domain\ValueObject\GitHubRepository;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Form model (mutable on purpose: the Form component writes into it). */
final class NewProjectInput
{
    #[Assert\NotBlank]
    public string $targetRepository = '';

    #[Assert\NotBlank]
    public string $sourceRepository = 'php/doc-en';

    #[Assert\NotBlank, Assert\Language]
    public string $sourceLanguage = 'en';

    #[Assert\NotBlank, Assert\Language]
    public string $targetLanguage = '';

    public ?string $issueLabel = 'sync-en';

    #[Assert\Callback]
    public function validateRepositories(ExecutionContextInterface $context): void
    {
        foreach (['targetRepository', 'sourceRepository'] as $field) {
            try {
                new GitHubRepository($this->{$field});
            } catch (\InvalidArgumentException $e) {
                $context->buildViolation($e->getMessage())->atPath($field)->addViolation();
            }
        }
    }
}
