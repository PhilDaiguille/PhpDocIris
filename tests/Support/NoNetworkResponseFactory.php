<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Exception\TransportException;

/** Test env: any HTTP call not explicitly mocked fails instead of reaching GitHub/doc.php.net. */
final class NoNetworkResponseFactory
{
    public function __invoke(string $method, string $url): never
    {
        throw new TransportException(\sprintf('Real HTTP call blocked in tests: %s %s. Mock it.', $method, $url));
    }
}
