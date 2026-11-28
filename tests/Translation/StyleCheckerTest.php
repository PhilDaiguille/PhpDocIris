<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\StyleChecker;
use PHPUnit\Framework\TestCase;

final class StyleCheckerTest extends TestCase
{
    public function testFlagsForbiddenWordingInDocumentationTextOnly(): void
    {
        // Real case: php/doc-fr PR #3926, reference/opcache/ini.xml.
        $xml = <<<'XML'
            <simpara>
             Ainsi, depuis PHP 8.0.0, le cache ne sera pas populé.
             Disponible depuis PHP, cette <link linkend="x">Librairie</link> est utile.
            </simpara>
            <!-- depuis PHP 7 -->
            <programlisting><![CDATA[
            // librairie depuis PHP 8
            ]]></programlisting>
            XML;

        self::assertSame([
            'Ligne 2 : « depuis PHP » → « à partir de PHP » (trouvé : « depuis PHP 8 »)',
            'Ligne 3 : « librairie » → « bibliothèque » (trouvé : « Librairie »)',
        ], new StyleChecker()->check(['depuis PHP' => 'à partir de PHP', 'librairie' => 'bibliothèque'], $xml));
        self::assertSame([], new StyleChecker()->check([], $xml));
    }

    public function testParsesDocFrTraductionsAndDocEsDiccionario(): void
    {
        $guide = <<<MD
              INTERDIT : "depuis PHP" → "à partir de PHP"
              INTERDIT : "encryption" → "cryptographie" ou "chiffrement"
            ## 2. Vocabulario
            | `callback` | retrollamada / devolución de llamada |
            | `path` | ruta de acceso |
            ## 3. Vocabulario específico
            | `path` | trazado |
            | `translate` | trasladar (y NO traducir) |
            ## 4. Errores más comunes
            * ❌ `así\u{AD} mismo` &rarr; la forma correcta es "asimismo"
            * ❌ `preveer` &rarr; la forma correcta es "prever"
            MD;

        self::assertSame([
            'terms' => ['callback' => 'retrollamada / devolución de llamada', 'path' => 'ruta de acceso'],
            'forbidden' => [
                'depuis PHP' => 'à partir de PHP',
                'encryption' => 'cryptographie ou chiffrement',
                'así mismo' => 'asimismo',
                'preveer' => 'prever',
            ],
        ], new StyleChecker()->parse($guide));
    }
}
