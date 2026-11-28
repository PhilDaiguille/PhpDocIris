<?php

declare(strict_types=1);

namespace App\Translation\UI\Form;

use App\Translation\Domain\Entity\GlossaryKind;
use Symfony\Component\Validator\Constraints as Assert;

/** Form model (mutable on purpose: the Form component writes into it). */
final class GlossaryEntryInput
{
    public GlossaryKind $kind = GlossaryKind::Term;

    #[Assert\NotBlank, Assert\Length(max: 200)]
    public string $term = '';

    #[Assert\NotBlank, Assert\Length(max: 200)]
    public string $translation = '';
}
