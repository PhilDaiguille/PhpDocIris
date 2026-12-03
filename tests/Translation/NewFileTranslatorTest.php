<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Application\Service\NewFileTranslator;
use App\Translation\Domain\Service\MarkupValidator;
use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;
use PHPUnit\Framework\TestCase;

final class NewFileTranslatorTest extends TestCase
{
    // Shape of a real php/doc-en reference page (imagebmp.xml), shortened.
    private const string EN = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <!-- $Revision$ -->
        <refentry xml:id="function.imagebmp" xmlns="http://docbook.org/ns/docbook">
         <refnamediv>
          <refname>imagebmp</refname>
          <refpurpose>Output a BMP image to browser or file</refpurpose>
         </refnamediv>
         <refsect1 role="description">
          &reftitle.description;
          <para>
           Outputs or saves a BMP version of the given <parameter>image</parameter>.
          </para>
          <example>
           <programlisting role="php">
        <![CDATA[
        <?php
        // Create a blank image and add some text
        $im = imagecreatetruecolor(120, 20);
        ?>
        ]]>
           </programlisting>
          </example>
         </refsect1>
        </refentry>
        XML;

    /** @var list<string> */
    private array $sent = [];

    private function translator(callable $answer): NewFileTranslator
    {
        $engine = new class($answer(...), $this->sent) implements TranslationEngineInterface {
            /** @param list<string> $sent */
            public function __construct(private readonly \Closure $answer, private array &$sent)
            {
            }

            public function translate(TranslationRequest $request): TranslationResult
            {
                $this->sent[] = $request->text;

                return new TranslationResult(($this->answer)($request->text, \count($this->sent)), 'fake', 'm');
            }
        };

        return new NewFileTranslator($engine, new MarkupValidator());
    }

    public function testOnlyProseBlocksAreTranslatedCodeAndMarkupAreCopiedAndHeaderAdded(): void
    {
        $spanish = [
            '  <refname>imagebmp</refname>' => '  <refname>imagebmp</refname>',
            '  <refpurpose>Output a BMP image to browser or file</refpurpose>' => '  <refpurpose>Exporta la imagen al navegador o a un fichero</refpurpose>',
            '   Outputs or saves a BMP version of the given <parameter>image</parameter>.' => '   Muestra o guarda una versión BMP de la <parameter>image</parameter> dada.',
        ];
        $progress = [];
        $result = $this->translator(static fn (string $text): string => strtr($text, $spanish))
            ->translate(self::EN, 'sha123', 'PhilDaiguille', new LanguageCode('en'), new LanguageCode('es'),
                progress: static function (int $d, int $t) use (&$progress): void { $progress[] = "{$d}/{$t}"; });

        self::assertSame([], $result->errors);
        self::assertSame([2, 2], [$result->regions, $result->appliedRegions]);
        self::assertCount(2, $this->sent, 'refnamediv block + description paragraph; the code comment is never sent');
        self::assertStringNotContainsString('Create a blank image', implode("\n", $this->sent));
        self::assertStringContainsString('// Create a blank image and add some text', $result->content, 'CDATA copied as is');
        self::assertStringContainsString('Muestra o guarda una versión BMP', $result->content);
        self::assertStringStartsWith("<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- EN-Revision: sha123 Maintainer: PhilDaiguille Status: ready -->\n<!-- Reviewed: no -->\n<refentry", $result->content);
        self::assertStringNotContainsString('$Revision$', $result->content);
        self::assertSame(['0/2', '1/2', '2/2'], $progress);
    }

    public function testABlockThatFailsValidationStaysEnglishAndStatusIsWip(): void
    {
        $result = $this->translator(static fn (string $text): string => str_contains($text, 'Outputs')
            ? 'Muestra la imagen sin la etiqueta.' // <parameter> lost ⇒ rejected twice
            : str_replace('Output a BMP image to browser or file', 'Exporta la imagen al navegador o a un fichero', $text))
            ->translate(self::EN, 'sha123', 'PhilDaiguille', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame(1, $result->appliedRegions);
        self::assertStringContainsString('Outputs or saves a BMP version', $result->content);
        self::assertStringContainsString('Status: wip', $result->content);
        self::assertStringContainsString('laissé en anglais', $result->errors[0]);
    }

    public function testMultiLineCommentsAreCopiedContextIsSentAndDoNotTranslateIsRefused(): void
    {
        $en = "<?xml version=\"1.0\"?>\n<!--\n  Redirect map for manual pages on php.net.\n  Only redirects that concern manual pages live here;\n-->\n<sect1>\n <para>\n  First paragraph.\n </para>\n <para>\n  Second paragraph.\n </para>\n</sect1>";
        $contexts = [];
        $engine = new class($contexts) implements TranslationEngineInterface {
            /** @param list<?string> $contexts */
            public function __construct(private array &$contexts) // @phpstan-ignore property.onlyWritten (by-reference, read by the test)
            {
            }

            public function translate(TranslationRequest $request): TranslationResult
            {
                $this->contexts[] = $request->context;

                return new TranslationResult(str_replace(['First', 'Second'], ['Primer', 'Segundo'], $request->text), 'fake', 'm');
            }
        };
        $translator = new NewFileTranslator($engine, new MarkupValidator());

        $result = $translator->translate($en, 'sha', 'me', new LanguageCode('en'), new LanguageCode('es'), path: 'manual/x.xml');

        self::assertCount(2, $contexts, 'Only the two paragraphs, never the comment');
        self::assertStringContainsString('Redirect map for manual pages on php.net.', $result->content);
        self::assertSame('File: manual/x.xml (PHP manual, DocBook XML)', $contexts[0]);
        self::assertStringContainsString("Previous block, already translated:\nPrimer paragraph.", (string) $contexts[1]);

        $this->expectException(\DomainException::class);
        $translator->translate("<?xml version=\"1.0\"?>\n<?do-not-translate?>\n<x/>", 'sha', 'me', new LanguageCode('en'), new LanguageCode('es'));
    }

    public function testMangledEntityIsPutBack(): void
    {
        // Real qwen3:1.7b answer on intl/transliterator/geterrorcode.xml: "&false;" written "/false;".
        $source = 'The return type is now <type>int</type> instead of <type class="union"><type>int</type><type>false</type></type>. &false; was never returned.';
        $answer = 'El tipo de retorno ahora es <type>int</type> en lugar de <type class="union"><type>int</type><type>false</type></type>. /false; nunca se devuelve.';

        self::assertSame(
            'El tipo de retorno ahora es <type>int</type> en lugar de <type class="union"><type>int</type><type>false</type></type>. &false; nunca se devuelve.',
            $this->translator(static fn (): string => '')->restoreEntities($source, $answer),
        );
        self::assertSame('Devuelve &string; o nada.', $this->translator(static fn (): string => '')->restoreEntities('Returns &string; or nothing.', 'Devuelve string o nada.'));
    }
}
