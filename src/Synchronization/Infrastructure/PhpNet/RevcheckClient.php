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
        // "Untranslated files" shows one directory at a time: read them all.
        $untranslated = [];
        $first = $this->page($language, 'missfiles');
        foreach ($this->parseDirectories($first) ?: [null] as $dir) {
            $untranslated += $this->parseFileTable(null === $dir ? $first : $this->page($language, 'missfiles', $dir));
        }

        return [
            'outdated' => array_fill_keys($this->outdatedFiles($language), ''),
            'noRevision' => $this->parseFileTable($this->page($language, 'misstags')),
            'untranslated' => $untranslated,
            'notInEn' => $this->parseFileTable($this->page($language, 'oldfiles')),
            'brokenXml' => $this->parseFileTable($this->page($language, 'brokenfiles'), detailColumn: 1),
            'doNotTranslate' => $this->parseFileTable($this->page($language, 'donottranslate')),
        ];
    }

    public static function languageStatusImageUrl(string $language): string
    {
        return 'https://doc.php.net/img-status-lang.php?lang='.rawurlencode(strtolower($language));
    }

    /** A revcheck page, cached 1 h; '' when doc.php.net is unreachable. */
    private function page(string $language, string $page, ?string $dir = null): string
    {
        $query = ['p' => $page, 'lang' => strtolower($language)] + (null === $dir ? [] : ['dir' => $dir]); // revcheck uses "pt_br"

        return $this->cache->get('revcheck_'.hash('xxh128', http_build_query($query)), function (ItemInterface $item) use ($query): string {
            try {
                $html = $this->client->request('GET', '/revcheck.php', ['query' => $query])->getContent();
            } catch (ExceptionInterface $exception) {
                $item->expiresAfter(60); // retry soon, don't hammer
                $this->logger->warning('revcheck unavailable: {error}', ['error' => $exception->getMessage()]);

                return '';
            }
            $item->expiresAfter(3600); // revcheck itself is regenerated a few times a day

            return $html;
        });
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
