<?php

declare(strict_types=1);

namespace App\Synchronization\Infrastructure\PhpNet;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Reads doc.php.net/revcheck.php (the official php/doc-* translation status). */
final readonly class RevcheckClient
{
    public const string STATUS_IMAGE_URL = 'https://doc.php.net/img-status-all.php';

    public function __construct(
        #[Autowire(service: 'php_doc.client')]
        private HttpClientInterface $client,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * "File summary" table for a language; [] if doc.php.net is unreachable (the dashboard must still render).
     *
     * @return list<array{status: string, files: int, filesPercent: string, sizeKb: int, sizePercent: string}>
     */
    public function fileSummary(string $language): array
    {
        $language = strtolower($language); // revcheck uses "pt_br"

        return $this->cache->get('revcheck_summary_'.$language, function (ItemInterface $item) use ($language): array {
            try {
                $html = $this->client->request('GET', '/revcheck.php', ['query' => ['p' => 'filesummary', 'lang' => $language]])->getContent();
            } catch (ExceptionInterface $exception) {
                $item->expiresAfter(60); // retry soon, don't hammer
                $this->logger->warning('revcheck unavailable: {error}', ['error' => $exception->getMessage()]);

                return [];
            }
            $item->expiresAfter(3600); // revcheck itself is regenerated a few times a day

            return $this->parseSummary($html);
        });
    }

    /**
     * Outdated translated files ("Outdated files" page), full paths taken from the [diff] links.
     *
     * @return list<string>
     */
    public function outdatedFiles(string $language): array
    {
        $language = strtolower($language);

        return $this->cache->get('revcheck_outdated_'.$language, function (ItemInterface $item) use ($language): array {
            try {
                $html = $this->client->request('GET', '/revcheck.php', ['query' => ['p' => 'files', 'lang' => $language]])->getContent();
            } catch (ExceptionInterface $exception) {
                $item->expiresAfter(60);
                $this->logger->warning('revcheck unavailable: {error}', ['error' => $exception->getMessage()]);

                return [];
            }
            $item->expiresAfter(3600);

            return $this->parseOutdatedFiles($html);
        });
    }

    /** @return list<string> */
    public function parseOutdatedFiles(string $html): array
    {
        preg_match_all('/[?&](?:amp;)?f=([^&\'"]+)/', $html, $m);

        return array_values(array_unique(array_map(static fn (string $p): string => urldecode(html_entity_decode($p)), $m[1])));
    }

    /** @return list<array{status: string, files: int, filesPercent: string, sizeKb: int, sizePercent: string}> */
    public function parseSummary(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html); // real-world HTML, warnings irrelevant

        $rows = [];
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//table[contains(concat(" ", @class, " "), " c ")]//tr[td]') ?: [] as $tr) {
            $cells = array_map(static fn (\DOMNode $td): string => trim($td->textContent), iterator_to_array($xpath->query('td', $tr) ?: []));
            if (5 !== \count($cells)) {
                continue;
            }
            $rows[] = ['status' => $cells[0], 'files' => (int) $cells[1], 'filesPercent' => $cells[2], 'sizeKb' => (int) $cells[3], 'sizePercent' => $cells[4]];
        }

        return $rows;
    }
}
