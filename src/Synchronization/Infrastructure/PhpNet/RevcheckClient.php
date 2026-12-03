<?php

declare(strict_types=1);

namespace App\Synchronization\Infrastructure\PhpNet;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Reads doc.php.net/revcheck.php (the official php/doc-* translation status). */
final readonly class RevcheckClient
{
    public const string STATUS_IMAGE_URL = 'https://doc.php.net/img-status-all.php';

    public function __construct(
        #[Autowire(service: 'php_doc.client')]
        private HttpClientInterface $client,
        private CacheItemPoolInterface $cache,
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
        return $this->parseSummary($this->page($language, 'filesummary'));
    }

    /**
     * Outdated translated files ("Outdated files" page), full paths taken from the [diff] links.
     *
     * @return list<string>
     */
    public function outdatedFiles(string $language): array
    {
        return $this->parseOutdatedFiles($this->page($language, 'files'));
    }

    /**
     * Every revcheck file list of a language, path => detail (the parse error for broken XML, else '').
     *
     * @return array{outdated: array<string, string>, noRevision: array<string, string>, untranslated: array<string, string>, notInEn: array<string, string>, brokenXml: array<string, string>, doNotTranslate: array<string, string>}
     */
    public function fileLists(string $language): array
    {
        // Two waves of parallel requests: the six lists, then every "Untranslated files" directory (one page each).
        [$first, $outdated, $noRevision, $notInEn, $brokenXml, $doNotTranslate] = $this->pages(array_map(
            static fn (string $page): array => [$language, $page, null],
            ['missfiles', 'files', 'misstags', 'oldfiles', 'brokenfiles', 'donottranslate'],
        ));
        $dirs = $this->parseDirectories($first);
        $untranslated = [];
        foreach ([] === $dirs ? [$first] : $this->pages(array_map(static fn (string $dir): array => [$language, 'missfiles', $dir], $dirs)) as $html) {
            $untranslated += $this->parseFileTable($html);
        }

        return [
            'outdated' => array_fill_keys($this->parseOutdatedFiles($outdated), ''),
            'noRevision' => $this->parseFileTable($noRevision),
            'untranslated' => $untranslated,
            'notInEn' => $this->parseFileTable($notInEn),
            'brokenXml' => $this->parseFileTable($brokenXml, detailColumn: 1),
            'doNotTranslate' => $this->parseFileTable($doNotTranslate),
        ];
    }

    public static function languageStatusImageUrl(string $language): string
    {
        return 'https://doc.php.net/img-status-lang.php?lang='.rawurlencode(strtolower($language));
    }

    /** A revcheck page, cached 1 h; '' when doc.php.net is unreachable. */
    private function page(string $language, string $page): string
    {
        return $this->pages([[$language, $page, null]])[0];
    }

    /**
     * Revcheck pages, cached 1 h; '' when doc.php.net is unreachable.
     * Cache misses are all requested before any is read, so HttpClient fetches them concurrently.
     *
     * @param list<array{string, string, ?string}> $pages [language, page, directory]
     *
     * @return list<string> in the same order
     */
    private function pages(array $pages): array
    {
        $queries = [];
        $responses = [];
        foreach ($pages as [$language, $page, $dir]) {
            $query = ['p' => $page, 'lang' => strtolower($language)] + (null === $dir ? [] : ['dir' => $dir]); // revcheck uses "pt_br"
            $queries['revcheck_'.hash('xxh128', http_build_query($query))] = $query;
        }
        $items = iterator_to_array($this->cache->getItems(array_keys($queries)));
        foreach ($items as $key => $item) {
            if (!$item->isHit()) {
                try {
                    $responses[$key] = $this->client->request('GET', '/revcheck.php', ['query' => $queries[$key]]); // not read yet
                } catch (ExceptionInterface $exception) {
                    $responses[$key] = $exception;
                }
            }
        }
        foreach ($responses as $key => $response) {
            try {
                if ($response instanceof ExceptionInterface) {
                    throw $response;
                }
                $items[$key]->set($response->getContent())->expiresAfter(3600); // revcheck itself is regenerated a few times a day
            } catch (ExceptionInterface $exception) {
                $items[$key]->set('')->expiresAfter(60); // retry soon, don't hammer
                $this->logger->warning('revcheck unavailable: {error}', ['error' => $exception->getMessage()]);
            }
            $this->cache->save($items[$key]);
        }

        return array_map(static fn (string $key): string => (string) $items[$key]->get(), array_keys($queries));
    }

    /**
     * Revcheck file tables: a header row, then "directory" rows (th) followed by file rows (td), then "Total…".
     *
     * @return array<string, string> path => cell $detailColumn ('' without one)
     */
    public function parseFileTable(string $html, ?int $detailColumn = null): array
    {
        $xpath = $this->xpath($html);
        $files = [];
        $dir = '';
        foreach ($xpath->query('//table[contains(concat(" ", @class, " "), " c ")]//tr[position() > 1]') ?: [] as $tr) {
            $cells = array_map(static fn (\DOMNode $td): string => trim($td->textContent), iterator_to_array($xpath->query('td', $tr) ?: []));
            if ([] === $cells) {
                $header = trim($tr->textContent);
                $dir = str_starts_with($header, 'Total') ? $dir : $header;
                continue;
            }
            $files[('' === $dir ? '' : $dir.'/').$cells[0]] = null === $detailColumn ? '' : ($cells[$detailColumn] ?? '');
        }

        return $files;
    }

    /** @return list<string> the "Choose a directory" options */
    public function parseDirectories(string $html): array
    {
        $xpath = $this->xpath($html);

        return array_values(array_map(static fn (\DOMNode $option): string => (string) $option->nodeValue, iterator_to_array($xpath->query('//select[@name="dir"]/option/@value') ?: [])));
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
        $rows = [];
        $xpath = $this->xpath($html);
        foreach ($xpath->query('//table[contains(concat(" ", @class, " "), " c ")]//tr[td]') ?: [] as $tr) {
            $cells = array_map(static fn (\DOMNode $td): string => trim($td->textContent), iterator_to_array($xpath->query('td', $tr) ?: []));
            if (5 !== \count($cells)) {
                continue;
            }
            $rows[] = ['status' => $cells[0], 'files' => (int) $cells[1], 'filesPercent' => $cells[2], 'sizeKb' => (int) $cells[3], 'sizePercent' => $cells[4]];
        }

        return $rows;
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        if ('' !== $html) {
            @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html); // real-world HTML, warnings irrelevant
        }

        return new \DOMXPath($dom);
    }
}
