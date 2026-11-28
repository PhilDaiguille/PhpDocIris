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
}
