<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\StyleChecker;
use PHPUnit\Framework\TestCase;

final class StyleCheckerTest extends TestCase
{
    private const string RULES = <<<'TXT'
          INTERDIT : "depuis PHP" → "à partir de PHP"
          INTERDIT : "librairie" → "bibliothèque"
          INTERDIT : "encryption" → "cryptographie" ou "chiffrement"
        TXT;

    public function testFlagsForbiddenWordingInDocumentationTextOnly(): void
    {
        // Real case: php/doc-fr PR #3926, reference/opcache/ini.xml.
        $xml = <<<'XML'
            <simpara>
             Ainsi, depuis PHP 8.0.0, le cache ne sera pas populé.
             Disponible depuis PHP, cette <link linkend="x">Librairie</link> utilise l'encryption.
            </simpara>
            <!-- depuis PHP 7 -->
            <programlisting><![CDATA[
            // librairie depuis PHP 8
            ]]></programlisting>
            XML;

        self::assertSame([
            'Ligne 2 : « depuis PHP » → « à partir de PHP » (trouvé : « depuis PHP 8 »)',
            'Ligne 3 : « librairie » → « bibliothèque » (trouvé : « Librairie »)',
            'Ligne 3 : « encryption » → « cryptographie » ou "chiffrement" (trouvé : « encryption »)',
        ], new StyleChecker()->check(self::RULES, $xml));
    }

    public function testNoRulesMeansNoErrors(): void
    {
        self::assertSame([], new StyleChecker()->check('', 'depuis PHP 8'));
    }

    public function testSpanishDictionaryCommonErrorsAndVocabulary(): void
    {
        // Excerpt of php/doc-es diccionario.md (soft hyphen included, as in the real file).
        $guide = <<<MD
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

        self::assertSame(
            ['callback' => 'retrollamada / devolución de llamada', 'path' => 'ruta de acceso'],
            new StyleChecker()->vocabulary($guide),
        );
        self::assertSame([
            'Ligne 1 : « así mismo » → « asimismo » (trouvé : « Así mismo »)',
            'Ligne 2 : « preveer » → « prever » (trouvé : « preveer »)',
        ], new StyleChecker()->check($guide, "<para>Así mismo, hay que</para>\n<para>preveer</para>"));
    }
}
