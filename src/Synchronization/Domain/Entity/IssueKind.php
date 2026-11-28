<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Entity;

/** What kind of work an issue asks for, like revcheck's "Untranslated" vs "Outdated" sections. */
enum IssueKind: string
{
    case NewFile = 'new_file';   // file(s) to translate from scratch
    case Update = 'update';      // existing translation(s) to update
    case Mixed = 'mixed';        // both
    case Nothing = 'nothing';    // everything up to date / not in EN anymore

    public function label(): string
    {
        return match ($this) {
            self::NewFile => 'Nouveau fichier',
            self::Update => 'Mise à jour',
            self::Mixed => 'Mixte',
            self::Nothing => 'Rien à faire',
        };
    }

    public function sectionTitle(): string
    {
        return match ($this) {
            self::NewFile => 'Nouveaux fichiers à traduire',
            self::Update => 'Traductions à mettre à jour',
            self::Mixed => 'Nouveaux fichiers et mises à jour',
            self::Nothing => 'Rien à faire',
        };
    }
}
