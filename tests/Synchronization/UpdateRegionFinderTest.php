<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Synchronization\Domain\Service\UpdateRegionFinder;
use PHPUnit\Framework\TestCase;

final class UpdateRegionFinderTest extends TestCase
{
    // Real excerpt of features/http-auth.xml: EN cd41805 → 5e6ca80, ES re-wrapped its lines.
    private const string EN_OLD = <<<'XML'
        <sect1 xml:id="features.http-auth">
         <title>HTTP authentication with PHP</title>

         <simpara>
          It is possible to use the
          <function>header</function> function to send an
          "Authentication Required" message to the client browser.
          and <varname>AUTH_TYPE</varname> set to the user name, password and
          authentication type respectively.
         </simpara>

         <example>
          <title>Basic HTTP Authentication example</title>
         </example>
        </sect1>
        XML;

    private const string ES = <<<'XML'
        <sect1 xml:id="features.http-auth">
         <title>Autenticación HTTP con PHP</title>

         <simpara>
          Es posible utilizar la función <function>header</function> para solicitar
          una identificación al cliente. <varname>AUTH_TYPE</varname> contiene
          respectivamente el nombre de usuario, la contraseña y el tipo de identificación.
         </simpara>

         <example>
          <title>Ejemplo de autenticación HTTP básica</title>
         </example>
        </sect1>
        XML;

    public function testAChangedLineMapsToTheWholeTranslatedParagraph(): void
    {
        $enNew = str_replace('the user name,', 'the username,', self::EN_OLD);

        $regions = new UpdateRegionFinder()->find(self::EN_OLD, $enNew, self::ES);

        self::assertCount(1, $regions);
        $r = $regions[0];
        self::assertSame([4, 7], [$r->esStart, $r->esEnd], 'ES lines between <simpara> and </simpara>');
        self::assertStringContainsString('Es posible utilizar', $r->esOld);
        self::assertStringNotContainsString('<simpara>', $r->esOld);
        self::assertStringContainsString('the username,', $r->enNew);
        self::assertStringContainsString('the user name,', $r->enOld);
    }

    public function testChangesInTwoBlocksGiveTwoRegionsAndAnInsertedLineIsFound(): void
    {
        $enNew = str_replace(
            ['the user name,', "  <title>Basic HTTP Authentication example</title>\n"],
            ['the username,', "  <title>Basic HTTP Authentication example</title>\n  <para>New paragraph.</para>\n"],
            self::EN_OLD,
        );

        $regions = new UpdateRegionFinder()->find(self::EN_OLD, $enNew, self::ES);

        self::assertCount(2, $regions);
        // The <title> line holds text, so the region is the whole <example> body: the translated title comes along.
        self::assertSame('  <title>Ejemplo de autenticación HTTP básica</title>', $regions[1]->esOld);
        self::assertSame("  <title>Basic HTTP Authentication example</title>\n  <para>New paragraph.</para>", $regions[1]->enNew);
        self::assertSame(1, $regions[1]->esEnd - $regions[1]->esStart);
    }

    public function testARowInsertedNextToATwinRowIsAnInsertionNotARewriteOfTheTwin(): void
    {
        // Real case (session_set_cookie_params, php/doc-en): a second 8.0.0 changelog row, same markup as the first.
        $row = static fn (string $text): string => "  <row>\n   <entry>8.0.0</entry>\n   <entry>\n    {$text}\n   </entry>\n  </row>";
        $enOld = "<tbody>\n".$row('Path is nullable now.')."\n</tbody>";
        $enNew = "<tbody>\n".$row('Path is nullable now.')."\n".$row('Now throws a ValueError.')."\n</tbody>";
        $es = "<tbody>\n".$row('Path ahora es nullable.')."\n</tbody>";

        $regions = new UpdateRegionFinder()->find($enOld, $enNew, $es);

        self::assertCount(1, $regions);
        self::assertSame('', trim($regions[0]->esOld), 'The existing translated row is left alone');
        self::assertStringContainsString('Now throws a ValueError.', $regions[0]->enNew);
        self::assertStringNotContainsString('nullable', $regions[0]->enNew);
    }

    public function testNoChangeNoRegion(): void
    {
        self::assertSame([], new UpdateRegionFinder()->find(self::EN_OLD, self::EN_OLD, self::ES));
    }

    public function testAnchorDetection(): void
    {
        self::assertTrue(UpdateRegionFinder::isAnchor('  <simpara>'));
        self::assertTrue(UpdateRegionFinder::isAnchor('</para>'));
        self::assertTrue(UpdateRegionFinder::isAnchor('&reftitle.description;'));
        self::assertFalse(UpdateRegionFinder::isAnchor('  <function>header</function>'));
        self::assertFalse(UpdateRegionFinder::isAnchor('Some text'));
        self::assertFalse(UpdateRegionFinder::isAnchor(''));
    }
}
