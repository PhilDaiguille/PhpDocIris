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

    public function testIndentationLostInsideTheBlockIsRestoredLineByLine(): void
    {
        // Real qwen3:1.7b output on intl/setup.xml: <simpara> kept at 2 spaces, its text pulled back from 3 to 2.
        $source = "  <simpara>\n   To build the extension\n   As of PHP 8.5.0 ICU 57.1 or newer is required.\n  </simpara>";
        $output = "  <simpara>\n  Para compilar esta extensión\n  A partir de PHP 8.5.0 se requiere ICU 57.1 o más reciente.\n  </simpara>";

        self::assertSame(
            "  <simpara>\n   Para compilar esta extensión\n   A partir de PHP 8.5.0 se requiere ICU 57.1 o más reciente.\n  </simpara>",
            Indentation::match($source, $output),
        );
    }

    public function testWrappedOverflowJoinsTheNextLineOfTheSentence(): void
    {
        // Real qwen3:1.7b output on intl/dateformatter/settimezone.xml: wrapping left an orphan "o es" line.
        $source = "   Throws an <exceptionname>IntlException</exceptionname> if\n   <parameter>timezone</parameter> is not a valid time zone identifier or is\n   an <classname>IntlTimeZone</classname> that was not properly constructed.";
        $output = "   Lanza una <exceptionname>IntlException</exceptionname> si\n   <parameter>timezone</parameter> no es un identificador de zona horaria válido o es\n   una <classname>IntlTimeZone</classname> que no haya sido construida correctamente.";

        self::assertSame(
            "   Lanza una <exceptionname>IntlException</exceptionname> si\n   <parameter>timezone</parameter> no es un identificador de zona horaria válido\n   o es una <classname>IntlTimeZone</classname> que no haya sido construida\n   correctamente.",
            Indentation::match($source, $output),
        );
    }
}
