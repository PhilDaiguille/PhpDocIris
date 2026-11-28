<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

enum ProposalStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Ready = 'ready';
    case Failed = 'failed';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function isInProgress(): bool
    {
        return \in_array($this, [self::Pending, self::Running], true);
    }
}
