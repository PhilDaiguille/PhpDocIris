<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Domain\Service\UpdateRegionFinder;
use App\Translation\Application\Service\FileUpdater;
use App\Translation\Application\Service\NewFileTranslator;
use App\Translation\Domain\Service\MarkupValidator;
use App\Translation\Domain\Service\TranslationEngineInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;
use PHPUnit\Framework\TestCase;

final class FileUpdaterTest extends TestCase
{
    private const string EN_OLD = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <sect1 xml:id="x">
         <simpara>
          <varname>AUTH_TYPE</varname> set to the user name.
         </simpara>
         <programlisting role="php">
        <![CDATA[
        echo $user;
        ]]>
         </programlisting>
        </sect1>
        XML;

    private const string ES = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <!-- EN-Revision: aaaaaaa Maintainer: PhilDaiguille Status: ready -->
        <sect1 xml:id="x">
         <simpara>
          <varname>AUTH_TYPE</varname> contiene el nombre de usuario.
         </simpara>
         <programlisting role="php">
        <![CDATA[
        echo $user;
        ]]>
         </programlisting>
        </sect1>
        XML;

    /** @var list<TranslationRequest> */
    private array $requests = [];

    public function testAnEntityAddedInAnEntFileIsInsertedWithoutDroppingItsNeighbours(): void
    {
        // Real php/doc-en change: return.type.true.83 added before the near-identical return.type.true.84.
        $dir = __DIR__.'/../fixtures/benchmark/language-snippets';
        $result = $this->updater(static fn (TranslationRequest $r): string => str_replace('The return type is &true; now; previously, it was', 'El tipo de retorno es ahora &true;, anteriormente era', $r->text))->update(
            (string) file_get_contents("{$dir}/en-old.xml"),
            (string) file_get_contents("{$dir}/en-new.xml"),
            (string) file_get_contents("{$dir}/es.xml"),
            '27b2b09c099ef08e199022d4ddc3cd4c19c0fdb1',
            new LanguageCode('en'),
            new LanguageCode('es'),
            path: 'language-snippets.ent',
        );

        foreach (['return.type.true ', 'return.type.true.83 ', 'return.type.true.84 ', 'return.type.true.85 '] as $entity) {
            self::assertSame(1, substr_count($result->content, "<!ENTITY {$entity}"), $entity);
        }
        self::assertSame([], $result->errors);
        self::assertStringContainsString('El tipo de retorno es ahora &true;', $result->content, 'Existing ES text kept');
        self::assertStringNotContainsString('The return type is', $result->content, 'The added entity is translated, not copied in English');
    }

    public function testAnEntityTheTranslatorsAlreadyAddedIsNotAddedTwice(): void
    {
        // Real php/doc-fr file: return.type.true.83 already translated, EN-Revision still at the old sha.
        $dir = __DIR__.'/../fixtures';
        $fr = (string) file_get_contents("{$dir}/language-snippets.fr.ent");
        $result = $this->updater(static fn (): string => self::fail('Nothing to translate'))->update(
            (string) file_get_contents("{$dir}/benchmark/language-snippets/en-old.xml"),
            (string) file_get_contents("{$dir}/benchmark/language-snippets/en-new.xml"),
            $fr,
            '27b2b09c099ef08e199022d4ddc3cd4c19c0fdb1',
            new LanguageCode('en'),
            new LanguageCode('fr'),
            path: 'language-snippets.ent',
        );

        self::assertSame(1, substr_count($result->content, '<!ENTITY return.type.true.83 '));
        self::assertSame(str_replace('c89ca8abb0d92a3ba4c2fb9720f61d47f07515d1', '27b2b09c099ef08e199022d4ddc3cd4c19c0fdb1', $fr), $result->content, 'Only EN-Revision moves');
        self::assertSame([1, 1], [$result->regions, $result->appliedRegions]);
    }

    private function updater(callable $answer): FileUpdater
    {
        $engine = new class($answer(...), $this->requests) implements TranslationEngineInterface {
            /** @param list<TranslationRequest> $requests */
            public function __construct(private readonly \Closure $answer, private array &$requests)
            {
            }

            public function translate(TranslationRequest $request): TranslationResult
            {
                $this->requests[] = $request;

                return new TranslationResult(($this->answer)($request, \count($this->requests)), 'fake', 'm');
            }
        };

        return new FileUpdater(new UpdateRegionFinder(), $engine, new MarkupValidator(), new RevisionHeaderParser(), new NewFileTranslator($engine, new MarkupValidator()));
    }

    private function enNew(): string
    {
        return str_replace(['the user name.', 'echo $user;'], ['the username.', 'echo $username;'], self::EN_OLD);
    }

    public function testTranslatedBlockGoesThroughTheEngineCodeIsCopiedAndRevisionBumped(): void
    {
        $progress = [];
        $result = $this->updater(static fn (): string => '  <varname>AUTH_TYPE</varname> contiene el nombre de usuario.')
            ->update(self::EN_OLD, $this->enNew(), self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'),
                progress: static function (int $done, int $total) use (&$progress): void { $progress[] = "{$done}/{$total}"; });

        self::assertSame([], $result->errors);
        self::assertSame([2, 2], [$result->regions, $result->appliedRegions]);
        self::assertCount(1, $this->requests, 'The CDATA code block is identical in EN and ES: no model call.');
        self::assertSame('  <varname>AUTH_TYPE</varname> contiene el nombre de usuario.', $this->requests[0]->previousTranslation);
        self::assertStringContainsString('the user name.', (string) $this->requests[0]->previousSource);
        self::assertStringContainsString('echo $username;', $result->content);
        self::assertStringContainsString('EN-Revision: bbbbbbb Maintainer: PhilDaiguille', $result->content);
        self::assertSame(['0/2', '1/2', '2/2'], $progress);
    }

    public function testAParagraphAddedNextToAChangedOneIsSplitByPhpWhenTheModelMergesThem(): void
    {
        // Real case (opcache use_cwd): one paragraph changed and new ones added in the same block.
        $enOld = "<sect1>\n <simpara>\n  Disabling it is faster.\n </simpara>\n</sect1>";
        $enNew = "<sect1>\n <simpara>\n  Disabling it is much faster.\n </simpara>\n <simpara>\n  It has no effect on absolute paths.\n </simpara>\n</sect1>";
        $es = "<!-- EN-Revision: aaaaaaa Maintainer: x Status: ready -->\n<sect1>\n <simpara>\n  Desactivarlo es más rápido.\n </simpara>\n</sect1>";

        // whole block: paragraphs merged (invalid); one prose part at a time: fine
        $result = $this->updater(static fn (TranslationRequest $r): string => str_contains($r->text, "<simpara>")
            ? '  Desactivarlo es mucho más rápido. No tiene efecto en rutas absolutas.'
            : (str_contains($r->text, 'absolute') ? 'No tiene efecto en rutas absolutas.' : 'Desactivarlo es mucho más rápido.'))
            ->update($enOld, $enNew, $es, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertStringContainsString("<simpara>\n  Desactivarlo es mucho más rápido.\n </simpara>\n <simpara>\n  No tiene efecto en rutas absolutas.\n </simpara>", $result->content);
        self::assertStringContainsString('EN-Revision: bbbbbbb', $result->content);
    }

    public function testATagRenamedInEnglishIsRenamedInTheAnswer(): void
    {
        $enOld = "<sect1>\n <para>\n  It is fast.\n </para>\n</sect1>";
        $enNew = "<sect1>\n <simpara>\n  It is very fast.\n </simpara>\n</sect1>";
        $es = "<!-- EN-Revision: aaaaaaa Maintainer: x Status: ready -->\n<sect1>\n <para>\n  Es rápido.\n </para>\n</sect1>";

        $result = $this->updater(static fn (): string => " <para>\n  Es muy rápido.\n </para>")
            ->update($enOld, $enNew, $es, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertStringContainsString("<simpara>\n  Es muy rápido.\n </simpara>", $result->content);
    }

    public function testASentenceReplacedByAnEntityIsCopiedWithoutAskingTheModel(): void
    {
        // Real case (php/doc-en#6181, sodium): the return value sentence became a shared entity.
        $enOld = "<refsect1 role=\"returnvalues\">\n &reftitle.returnvalues;\n <simpara>\n  Returns a 32-byte random string.\n </simpara>\n</refsect1>";
        $enNew = "<refsect1 role=\"returnvalues\">\n &reftitle.returnvalues;\n &ext.sodium.ristretto255-element-return;\n</refsect1>";
        $es = "<!-- EN-Revision: aaaaaaa Maintainer: PhilDaiguille Status: ready -->\n".str_replace('Returns a 32-byte random string.', 'Devuelve una &string; aleatoria de 32 bytes.', $enOld);

        $result = $this->updater(static fn (): string => ' <simpara>Devuelve una &string;.</simpara>')
            ->update($enOld, $enNew, $es, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $this->requests, 'No prose in the new EN block: no model call.');
        self::assertSame([], $result->errors);
        self::assertStringContainsString(" &ext.sodium.ristretto255-element-return;\n</refsect1>", $result->content);
        self::assertStringNotContainsString('Devuelve', $result->content);
        self::assertStringContainsString('EN-Revision: bbbbbbb', $result->content);
    }

    public function testAnEntityWrittenAsABareWordIsPutBack(): void
    {
        // Real qwen3:1.7b answer on php/doc-en#6181 (sodium_crypto_scalarmult): "&string;" came back as "string".
        $enOld = "<simpara>\n A 32-byte random string.\n</simpara>";
        $enNew = "<simpara>\n Returns the shared secret as a 32-byte &string;.\n</simpara>";
        $es = "<!-- EN-Revision: aaaaaaa Maintainer: PhilDaiguille Status: ready -->\n<simpara>\n Una string aleatoria de 32 bytes.\n</simpara>";

        $result = $this->updater(static fn (): string => ' Devuelve el secreto compartido como una string de 32 bytes.')
            ->update($enOld, $enNew, $es, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertStringContainsString('como una &string; de 32 bytes.', $result->content);
    }

    public function testTheSameChangeInAnotherFileIsTranslatedOnlyOnceUntilReset(): void
    {
        $updater = $this->updater(static fn (): string => '  <varname>AUTH_TYPE</varname> contiene el nombre de usuario.');
        $update = static fn (): string => $updater->update(self::EN_OLD, str_replace('the user name.', 'the username.', self::EN_OLD), self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'))->content;

        self::assertSame($update(), $update(), 'Second file: same result…');
        self::assertCount(1, $this->requests, '…without a second model call.');

        $updater->reset(); // next Messenger message
        $update();
        self::assertCount(2, $this->requests); // @phpstan-ignore staticMethod.impossibleType (the fake engine appends through a reference PHPStan cannot see)
    }

    public function testAnEnglishChangeInWhitespaceOnlyKeepsTheTranslationWithoutTheModel(): void
    {
        $enNew = str_replace("set to the user name.\n", "set to the\n  user name.\n", self::EN_OLD);
        $result = $this->updater(static fn (): string => 'never called')
            ->update(self::EN_OLD, $enNew, self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([1, 1], [$result->regions, $result->appliedRegions], 'The block is seen and counted as done.');
        self::assertSame([], $this->requests);
        self::assertStringContainsString('contiene el nombre de usuario.', $result->content);
    }

    public function testAnInvalidAnswerIsRetriedThenTheOldTranslationIsKeptAndRevisionNotBumped(): void
    {
        $result = $this->updater(static fn (): string => '  <varname>TIPO</varname> el nombre.')
            ->update(self::EN_OLD, $this->enNew(), self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertCount(2, $this->requests, 'One retry');
        self::assertSame(1, $result->appliedRegions);
        self::assertStringContainsString('contiene el nombre de usuario.', $result->content);
        self::assertStringContainsString('EN-Revision: aaaaaaa', $result->content, 'Partial update must stay outdated');
        self::assertStringContainsString('Bloc 1', $result->errors[0]);
    }

    public function testAReflowedButIdenticalAnswerKeepsTheTranslationByteForByte(): void
    {
        $es = str_replace('contiene el nombre de usuario.', "contiene el\n  nombre de usuario.", self::ES);
        $result = $this->updater(static fn (): string => '<varname>AUTH_TYPE</varname> contiene el nombre de usuario.')
            ->update(self::EN_OLD, $this->enNew(), $es, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertStringContainsString("contiene el\n  nombre de usuario.", $result->content);
        self::assertStringContainsString('EN-Revision: bbbbbbb', $result->content);
    }

    public function testANewEnglishSectionIsTranslatedNotCopied(): void
    {
        $section = " <simpara>\n  Throws a <exceptionname>ValueError</exceptionname> if empty.\n </simpara>";
        $enNew = str_replace(' <programlisting role="php">', $section."\n <programlisting role=\"php\">", self::EN_OLD);
        $result = $this->updater(static fn (): string => 'Lanza un <exceptionname>ValueError</exceptionname> si está vacío.')
            ->update(self::EN_OLD, $enNew, self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertCount(1, $this->requests, 'The inserted section goes to the model');
        self::assertFalse($this->requests[0]->isUpdate(), 'Nothing to update: plain translation');
        self::assertSame('  Throws a <exceptionname>ValueError</exceptionname> if empty.', $this->requests[0]->text, 'Only the prose, markup lines are copied');
        self::assertStringContainsString(" <simpara>\n  Lanza un <exceptionname>ValueError</exceptionname> si está vacío.\n </simpara>", $result->content, 'EN markup and indentation kept');
        self::assertStringContainsString('EN-Revision: bbbbbbb', $result->content);
    }

    public function testAnEnglishAnswerOnANewSectionLeavesItEnglishAndRevisionNotBumped(): void
    {
        $row = " <simpara>\n  Now throws a <exceptionname>ValueError</exceptionname> if <parameter>mtime</parameter> is &null; and the other one is not &null; at all.\n </simpara>";
        $enNew = str_replace(' <programlisting role="php">', $row."\n <programlisting role=\"php\">", self::EN_OLD);
        $result = $this->updater(static fn (TranslationRequest $r): string => $r->text) // model echoes the English
            ->update(self::EN_OLD, $enNew, self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertStringContainsString('Bloc 1', $result->errors[0]);
        self::assertStringContainsString('EN-Revision: aaaaaaa', $result->content, 'Partial update must stay outdated');
    }

    public function testASecondAttemptCanFixIt(): void
    {
        $result = $this->updater(static fn (TranslationRequest $r, int $n): string => 1 === $n ? 'roto' : '  <varname>AUTH_TYPE</varname> ok.')
            ->update(self::EN_OLD, $this->enNew(), self::ES, 'bbbbbbb', new LanguageCode('en'), new LanguageCode('es'));

        self::assertSame([], $result->errors);
        self::assertStringContainsString('<varname>AUTH_TYPE</varname> ok.', $result->content);
    }
}
