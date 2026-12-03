<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class BenchmarkCommandTest extends KernelTestCase
{
    public function testItReplaysEveryCaseAndWritesAReport(): void
    {
        $output = 'var/test-benchmarks';
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:ai:benchmark'));

        self::assertSame(0, $tester->execute(['--output' => $output]));

        $file = self::$kernel->getProjectDir()."/{$output}/".date('Y-m-d').'-fake.md';
        $report = (string) file_get_contents($file);
        unlink($file);
        self::assertStringContainsString('| `reference/mysqlinfo/set.xml` |', $report);
        self::assertSame(9, substr_count($report, '| `reference/'));
    }
}
