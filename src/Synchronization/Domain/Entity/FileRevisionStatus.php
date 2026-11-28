<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Entity;

/** Same idea as doc.php.net revcheck statuses. */
enum FileRevisionStatus: string
{
    case UpToDate = 'up_to_date';         // EN-Revision == last EN commit
    case Outdated = 'outdated';           // translated from an older EN revision
    case Untranslated = 'untranslated';   // file missing in the translation
    case NoRevision = 'no_revision';      // translated file without a usable EN-Revision header
    case SourceMissing = 'source_missing'; // EN file no longer exists
    case DoNotTranslate = 'do_not_translate'; // EN file has the do-not-translate processing instruction (e.g. redirects.xml)

    public function needsWork(): bool
    {
        return \in_array($this, [self::Outdated, self::Untranslated, self::NoRevision], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::UpToDate => 'À jour',
            self::Outdated => 'Traduction obsolète',
            self::Untranslated => 'Non traduit',
            self::NoRevision => 'Sans EN-Revision',
            self::SourceMissing => 'Absent en EN',
            self::DoNotTranslate => 'Ne pas traduire',
        };
    }
}
