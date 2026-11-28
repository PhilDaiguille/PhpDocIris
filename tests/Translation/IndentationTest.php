<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\Indentation;
use PHPUnit\Framework\TestCase;

final class IndentationTest extends TestCase
{
    public function testLostIndentationIsRestoredFromTheSourceBlock(): void
    {
        // Real qwen3:1.7b output on imagebmp.xml: first line pasted at column 0.
        $source = "      A truecolor image is saved with 32 bits per pixel,\n      including its alpha channel.";
        $output = "Un imagen en truecolor se guarda con 32 bits por píxel,\nincluyendo su canal alfa.";

        self::assertSame("      Un imagen en truecolor se guarda con 32 bits por píxel,\n      incluyendo su canal alfa.", Indentation::match($source, $output));
    }

    public function testCorrectOrDeeperIndentationIsKept(): void
    {
        self::assertSame("  <para>\n   Hola\n  </para>", Indentation::match("  <para>\n   Hello\n  </para>", "  <para>\n   Hola\n  </para>"));
        self::assertSame("x\n\ny", Indentation::match("x\n\ny", "x\n\ny"));
    }
}
