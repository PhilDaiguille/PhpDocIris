<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Service;

use App\Synchronization\Domain\Entity\FileChangeType;

/**
 * Reads the body of a "[Sync EN]" issue:
 *   Commit: `https://github.com/php/doc-en/commit/<sha>`
 *   PR: `https://github.com/php/doc-en/pull/<n>`
 *   **Nuevos archivos EN (aún no traducidos)**   → Added
 *   **Archivos ES a actualizar**                 → Modified
 *   - `path/to/file.xml`
 */
final class SyncIssueBodyParser
{
    /**
     * @return array{commit: ?string, sourcePullRequest: ?string, files: list<array{path: string, type: FileChangeType}>}
     */
    public function parse(string $body): array
    {
        preg_match('#/commit/([0-9a-f]{7,40})#i', $body, $commit);
        preg_match('#PR:\s*`?(https://github\.com/[^\s`]+/pull/\d+)#i', $body, $pr);

        $files = [];
        $type = FileChangeType::Modified;
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^\s*\*\*(.+)\*\*\s*$/', $line, $heading)) {
                $type = $this->typeFromHeading($heading[1]);
            } elseif (preg_match('/^\s*[-*]\s+`([^`]+)`/', $line, $file)) {
                $files[$file[1]] = ['path' => $file[1], 'type' => $type];
            }
        }

        return [
            'commit' => $commit[1] ?? null,
            'sourcePullRequest' => $pr[1] ?? null,
            'files' => array_values($files),
        ];
    }

    private function typeFromHeading(string $heading): FileChangeType
    {
        $heading = mb_strtolower($heading);

        return match (true) {
            str_contains($heading, 'nuevo') || str_contains($heading, 'new') => FileChangeType::Added,
            str_contains($heading, 'elimin') || str_contains($heading, 'delet') || str_contains($heading, 'remov') => FileChangeType::Deleted,
            str_contains($heading, 'renom') || str_contains($heading, 'renam') => FileChangeType::Renamed,
            default => FileChangeType::Modified,
        };
    }
}
