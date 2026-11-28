<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Synchronization\Domain\Service\RevisionHeaderParser;
use PHPUnit\Framework\TestCase;

final class RevisionHeaderParserTest extends TestCase
{
    public function testItReadsTheEnRevisionHeaderOfARealPhpDocFile(): void
    {
        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- \$Revision\$ -->\n<!-- EN-Revision: cd4180557a185469a64a7eb26f7be98d0a5f1ebb Maintainer: PhilDaiguille Status: ready -->\n<!-- Reviewed: yes -->";

        self::assertSame(
            ['enRevision' => 'cd4180557a185469a64a7eb26f7be98d0a5f1ebb', 'maintainer' => 'PhilDaiguille', 'status' => 'ready'],
            new RevisionHeaderParser()->parse($xml),
        );
    }

    public function testNotApplicableRevisionAndMissingHeader(): void
    {
        $parser = new RevisionHeaderParser();

        self::assertNull($parser->parse('<!-- EN-Revision: n/a Maintainer: x Status: ready -->')['enRevision']);
        self::assertNull($parser->parse('<?xml version="1.0"?><book/>'));
    }
}
