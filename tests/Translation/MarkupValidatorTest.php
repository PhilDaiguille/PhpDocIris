<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Translation\Domain\Service\MarkupValidator;
use PHPUnit\Framework\TestCase;

final class MarkupValidatorTest extends TestCase
{
    private const string EN = 'and <varname>AUTH_TYPE</varname> set to the username, see &reftitle.examples; and <link linkend="reserved.variables">predefined variables</link>';

    public function testAGoodTranslationMayReorderTagsAndTranslateLinkText(): void
    {
        $es = 'y <link linkend="reserved.variables">variables predefinidas</link>: <varname>AUTH_TYPE</varname> contiene el nombre de usuario, ver &reftitle.examples;';

        self::assertSame([], new MarkupValidator()->validateRegion(self::EN, $es));
    }

    public function testTranslatedIdentifiersLostEntitiesAndChangedAttributesAreRejected(): void
    {
        $es = 'y <varname>TIPO_AUTH</varname> contiene el nombre, ver ejemplos y <link linkend="variables.reservadas">variables predefinidas</link>';

        $errors = new MarkupValidator()->validateRegion(self::EN, $es);

        self::assertCount(3, $errors);
        self::assertStringContainsString('&reftitle.examples;', implode("\n", $errors));
        self::assertStringContainsString('<varname>AUTH_TYPE</varname>', implode("\n", $errors));
    }

    public function testATypeWrittenAsTagOrEntityIsTheSame(): void
    {
        $validator = new MarkupValidator();
        $en = 'An associative <type>array</type>, or <constant>null</constant>.';

        self::assertSame([], $validator->validateRegion($en, 'Un &array; asociativo, o &null;.'));
        self::assertNotSame([], $validator->validateRegion($en, 'Un &string; asociativo, o &null;.'), 'Another type is still an error');
        self::assertNotSame([], $validator->validateRegion('A <type>Foo</type> object.', 'Un objeto &Foo;.'), 'Only PHP type keywords');
    }

    public function testDocumentValidationIgnoresPhpDocEntitiesButCatchesBrokenXml(): void
    {
        $validator = new MarkupValidator();

        self::assertSame([], $validator->validateDocument("<?xml version=\"1.0\"?>\n<refentry><para>&reftitle.description; &amp; ok</para></refentry>"));
        self::assertNotSame([], $validator->validateDocument('<refentry><para>unclosed</refentry>'));
    }

    public function testAnAnswerInEnglishIsRejectedForASpanishTarget(): void
    {
        // Real gemma3:1b output for php/doc-es features/http-auth.xml: valid markup, wrong language.
        $gemma = 'It is possible to use the <function>header</function> function to request an identification (<literal>"Authentication Required"</literal>) to the client, generating thus the appearance of a Username/Password input window.';
        $spanish = 'Es posible utilizar la función <function>header</function> para solicitar una identificación (<literal>"Authentication Required"</literal>) al cliente, generando así la aparición de una ventana de solicitud.';
        $source = 'It is possible to use the <function>header</function> function to send an <literal>"Authentication Required"</literal> message to the client browser causing it to pop up a window.';
        $validator = new MarkupValidator();

        self::assertSame(['Le texte proposé semble être en anglais.'], $validator->validateRegion($source, $gemma, 'es'));
        self::assertSame([], $validator->validateRegion($source, $spanish, 'es'));
        self::assertSame([], $validator->validateRegion($source, $gemma, 'en'), 'English target: nothing to say');
        self::assertSame([], $validator->validateRegion($source, $gemma), 'No target given: check skipped');
    }

    public function testAStructureDifferentFromEnglishIsReportedLikeTheDocEsCi(): void
    {
        // php/doc-es reference/mysqlinfo/set.xml: an EN <example> missing, prose and entities don't matter.
        $en = "<sect1 xml:id=\"a\">\n <simpara>Text &null;.</simpara>\n <example><title>One</title><programlisting role=\"php\">x</programlisting></example>\n <example><title>Two</title></example>\n <simpara>End.</simpara>\n</sect1>";
        $es = "<sect1 xml:id=\"a\">\n <simpara>Texto &null; <emphasis>más</emphasis>.</simpara>\n <example><title>Uno</title><programlisting role=\"php\">x</programlisting></example>\n <simpara>Fin.</simpara>\n</sect1>";
        $validator = new MarkupValidator();

        self::assertSame(["structure différente de l'EN (EN : example | traduction : simpara), la CI de la traduction la refusera"], $validator->compareStructure($en, $es));
        self::assertSame([], $validator->compareStructure($en, str_replace(' <simpara>Fin.', " <example><title>Dos</title></example>\n <simpara>Fin.", $es)));
        self::assertSame([], $validator->compareStructure($en, '<sect1>'), 'Unparsable: left to validateDocument()');
    }

    public function testAShortEnglishSentenceIsCaughtWithoutFlaggingShortSpanish(): void
    {
        // Real qwen3:1.7b echo on touch.xml (changelog row): 7 prose words once tags/entities are removed.
        $source = "Now throws a <exceptionname>ValueError</exceptionname> if\n<parameter>mtime</parameter> is &null; and <parameter>atime</parameter>\nis not &null;.";
        $spanish = "Ahora lanza una <exceptionname>ValueError</exceptionname> si\n<parameter>mtime</parameter> es &null; y <parameter>atime</parameter>\nno es &null;.";
        $validator = new MarkupValidator();

        self::assertSame(['Le texte proposé semble être en anglais.'], $validator->validateRegion($source, $source, 'es'));
        self::assertSame([], $validator->validateRegion($source, $spanish, 'es'));
        self::assertSame([], $validator->validateRegion('Returns a string.', 'Devuelve a la cadena.', 'es'), 'One "a" proves nothing');
    }

    public function testEchoedPromptDelimitersAndStrayLessThanAreRejected(): void
    {
        // Real qwen3:1.7b output on redirects.xml (user report)
        $source = "  Rendered to redirects.php by phd and included by web-php/error.php.\n  Only redirects that concern manual pages live here;";
        $output = "<<<\n  Se genera en redirects.php mediante phd y se incluye en web-php/error.php.\n>>> /no_think";
        $errors = new MarkupValidator()->validateRegion($source, $output, 'es');

        self::assertContains('Délimiteurs du prompt recopiés dans la réponse.', $errors);
        self::assertContains('Caractère « < » isolé : le XML serait invalide.', $errors);
        self::assertSame([], new MarkupValidator()->validateRegion('a <!-- b --> c', 'x <!-- b --> y'), 'Comments are not stray');
    }
}
