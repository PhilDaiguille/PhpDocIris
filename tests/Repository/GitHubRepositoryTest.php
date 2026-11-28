<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\Domain\ValueObject\GitHubRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class GitHubRepositoryTest extends TestCase
{
    #[TestWith(['php/doc-es'])]
    #[TestWith(['https://github.com/php/doc-es'])]
    #[TestWith(['https://github.com/php/doc-es/issues'])]
    #[TestWith(['https://github.com/php/doc-es/issues?q=is%3Aopen'])]
    #[TestWith(['github.com/php/doc-es/pulls'])]
    #[TestWith(['https://github.com/php/doc-es.git'])]
    public function testItExtractsOwnerAndName(string $input): void
    {
        self::assertSame('php/doc-es', (string) new GitHubRepository($input));
    }

    #[TestWith(['doc-es'])]
    #[TestWith(['https://gitlab.com/php/doc-es'])]
    #[TestWith([''])]
    public function testItRejectsAnythingElse(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GitHubRepository($input);
    }
}
