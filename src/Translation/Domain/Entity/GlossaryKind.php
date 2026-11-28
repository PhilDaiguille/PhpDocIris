<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

enum GlossaryKind: string
{
    /** Source term ⇒ imposed translation, sent to the model. */
    case Term = 'term';
    /** Target wording ⇒ replacement, flagged on proposals (php/doc-fr CI style check). */
    case Forbidden = 'forbidden';
}
