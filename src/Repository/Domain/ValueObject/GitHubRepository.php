<?php

declare(strict_types=1);

namespace App\Repository\Domain\ValueObject;

/** "owner/name", parsed from "php/doc-es" or any github.com URL (…/issues, …/pulls, .git). */
final readonly class GitHubRepository implements \Stringable
{
    public string $fullName;

    public function __construct(string $input)
    {
        $input = trim($input);
        if (!preg_match('#^(?:(?:https?://)?(?:www\.)?github\.com/)?([\w.-]+)/([\w.-]+?)(?:\.git)?(?:[/?\#].*)?$#i', $input, $m)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a GitHub repository (expected "owner/name" or a github.com URL).', $input));
        }
        $this->fullName = $m[1].'/'.$m[2];
    }

    public function __toString(): string
    {
        return $this->fullName;
    }
}
