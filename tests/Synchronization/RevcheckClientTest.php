<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Synchronization\Infrastructure\PhpNet\RevcheckClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RevcheckClientTest extends TestCase
{
    // Extract of https://doc.php.net/revcheck.php?p=filesummary&lang=es
    private const string HTML = '<section class="mainscreen"><table class="c"><tr><th>File status type</th><th>Number of files</th><th>Percent of files</th><th>Size of files (kB)</th><th>Percent of size</th></tr><tr><td>Up to date</td><td>11400</td><td>99.70%</td><td>36304</td><td>99.30%</td></tr><tr><td>Outdated</td><td>11</td><td>0.10%</td><td>159</td><td>0.43%</td></tr><tr><td>Marked do not translate</td><td>0</td><td>n/a</td><td>0</td><td>n/a</td></tr><tr><th>Total</th><th>11434</th><th>100.00%</th><th>36560</th><th>100.00%</th></tr></table></section>';

    public function testItParsesTheFileSummaryOfALanguage(): void
    {
        $requested = null;
        $client = new RevcheckClient(new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested = $url;

            return new MockResponse(self::HTML);
        }, 'https://doc.php.net'), new ArrayAdapter(), new NullLogger());

        $rows = $client->fileSummary('pt_BR');

        self::assertSame('https://doc.php.net/revcheck.php?p=filesummary&lang=pt_br', $requested);
        self::assertSame(['status' => 'Up to date', 'files' => 11400, 'filesPercent' => '99.70%', 'sizeKb' => 36304, 'sizePercent' => '99.30%'], $rows[0]);
        self::assertCount(3, $rows, 'Header and total rows (th) are skipped.');
    }

    public function testUnreachableDocPhpNetGivesAnEmptySummary(): void
    {
        $client = new RevcheckClient(new MockHttpClient(new MockResponse('', ['error' => 'host unreachable'])), new ArrayAdapter(), new NullLogger());

        self::assertSame([], $client->fileSummary('es'));
    }

    public function testOutdatedFilesAreReadFromTheDiffLinks(): void
    {
        // Extract of https://doc.php.net/revcheck.php?p=files&lang=es
        $html = "<a href='?p=plain&amp;lang=es&amp;hbp=dcd5448&amp;f=appendices/reserved.constants.xml&amp;c=off'>reserved.constants.xml</a> <a href='?p=plain&amp;lang=es&amp;hbp=dcd5448&amp;f=appendices/reserved.constants.xml&amp;c=on'>[diff]</a> <a href='?p=plain&amp;lang=es&amp;hbp=cd41805&amp;f=features/http-auth.xml&amp;c=on'>[diff]</a>";
        $client = new RevcheckClient(new MockHttpClient(new MockResponse($html)), new ArrayAdapter(), new NullLogger());

        self::assertSame(['appendices/reserved.constants.xml', 'features/http-auth.xml'], $client->outdatedFiles('es'));
    }

    public function testEveryFileListIsReadWithItsDirectory(): void
    {
        // Extracts of https://doc.php.net/revcheck.php?p=…&lang=es
        $pages = [
            'p=files&' => "<a href='?p=plain&amp;f=features/http-auth.xml&amp;c=on'>[diff]</a>",
            'p=misstags&' => '<table class="c"><tr><th>Files without EN-Revision number (1 files):</th></tr><tr><th>reference/uri</th></tr><tr><td>versions.xml</td></tr></table>',
            'p=oldfiles&' => '<table class="c"><tr><th rowspan="1">Not in EN tree (2 files):</th><th colspan="1">kB</th></tr><tr><th colspan="2">reference/mysqli</th></tr><tr><td>summary.xml</td><td>27</td></tr><tr><th colspan="2">reference/mysqli/functions</th></tr><tr><td>mysqli-connect.xml</td><td>1</td></tr><tr><th colspan="2">Total Size (2 files): 28 kB</th></tr></table>',
            'p=brokenfiles&' => '<p>These files do not parse as XML.</p><table class="c"><tr><th>Broken XML files (1 files):</th><th>Error</th><th>kB</th></tr><tr><th colspan="3">reference/session</th></tr><tr><td>ini.xml</td><td>Namespace prefix xlink for href on link is not defined [995:44]</td><td>38</td></tr></table>',
            'p=donottranslate&' => '<p>No source file is marked do not translate.</p>',
            'operator' => '<table class="c"><tr><th rowspan="1">Available for translation</th><th>Commit Hash</th><th colspan="1">kB</th></tr><tr><th colspan="3">reference/operator</th></tr><tr><td><a href="#">book.xml</a></td><td>6043cd2</td><td>1</td></tr></table>',
            'p=missfiles&' => '<select name="dir"><option value="entities">entities</option><option value="reference/operator">reference/operator</option></select><table class="c"><tr><th rowspan="1">Available for translation</th><th>Commit Hash</th><th colspan="1">kB</th></tr><tr><th colspan="3">entities</th></tr><tr><td><a href="#">entities.acronyms.ent</a></td><td>3c48a7f</td><td>10</td></tr><tr><th colspan="3">Total Size: 10 kB</th></tr></table>',
        ];
        $client = new RevcheckClient(new MockHttpClient(static function (string $method, string $url) use ($pages): MockResponse {
            foreach ($pages as $needle => $html) {
                if (str_contains($url, $needle)) {
                    return new MockResponse($html);
                }
            }
            throw new \LogicException($url);
        }, 'https://doc.php.net'), new ArrayAdapter(), new NullLogger());

        self::assertSame([
            'outdated' => ['features/http-auth.xml' => ''],
            'noRevision' => ['reference/uri/versions.xml' => ''],
            'untranslated' => ['entities/entities.acronyms.ent' => '', 'reference/operator/book.xml' => ''],
            'notInEn' => ['reference/mysqli/summary.xml' => '', 'reference/mysqli/functions/mysqli-connect.xml' => ''],
            'brokenXml' => ['reference/session/ini.xml' => 'Namespace prefix xlink for href on link is not defined [995:44]'],
            'doNotTranslate' => [],
        ], $client->fileLists('es'));
    }
}
