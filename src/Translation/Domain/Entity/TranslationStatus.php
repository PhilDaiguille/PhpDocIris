<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

enum TranslationStatus: string
{
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
