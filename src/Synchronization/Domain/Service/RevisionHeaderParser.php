<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Service;

/** Reads `<!-- EN-Revision: <sha> Maintainer: <login> Status: <status> -->` from a translated php/doc file. */
final class RevisionHeaderParser
{
    /** @return array{enRevision: ?string, maintainer: ?string, status: ?string}|null null when there is no header */
    public function parse(string $content): ?array
    {
        if (!preg_match('/<!--\s*EN-Revision:\s*(\S+)(?:\s+Maintainer:\s*(\S+))?(?:\s+Status:\s*(\S+))?/i', $content, $m)) {
            return null;
        }

        return [
            'enRevision' => preg_match('/^[0-9a-f]{7,40}$/i', $m[1]) ? strtolower($m[1]) : null, // "n/a" & co
            'maintainer' => ($m[2] ?? '') !== '' ? $m[2] : null,
            'status' => ($m[3] ?? '') !== '' ? $m[3] : null,
        ];
    }
}
