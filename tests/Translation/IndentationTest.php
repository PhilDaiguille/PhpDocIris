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

    public function testLongTranslatedLineIsWrappedLikeTheSource(): void
    {
        $source = "   <simpara>\n    As of PHP 8.0.0, the file cache will not be populated with newly\n    compiled scripts if JIT is enabled.\n   </simpara>";
        $output = "   <simpara>\n    À partir de PHP 8.0.0, le cache de fichier ne sera pas populé avec des scripts nouvellement compilés si le <link linkend=\"jit\">JIT</link> est activé.\n   </simpara>";

        self::assertSame(
            "   <simpara>\n    À partir de PHP 8.0.0, le cache de fichier ne sera pas populé avec des\n    scripts nouvellement compilés si le <link linkend=\"jit\">JIT</link> est\n    activé.\n   </simpara>",
            Indentation::match($source, $output),
        );
    }
}
