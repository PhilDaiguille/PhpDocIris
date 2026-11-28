<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Entity;

enum FileChangeType: string
{
    case Added = 'added';
    case Modified = 'modified';
    case Deleted = 'deleted';
    case Renamed = 'renamed';
}
