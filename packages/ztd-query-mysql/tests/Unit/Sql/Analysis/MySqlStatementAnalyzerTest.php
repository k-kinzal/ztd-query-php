<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlSemantics\Platform\MySql\Contract\AnalysisException;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;

#[CoversClass(MySqlStatementAnalyzer::class)]
final class MySqlStatementAnalyzerTest extends TestCase
{
    public function testDatabaseIsTheCurrentDatabaseOrNull(): void
    {
        self::assertSame(['app', null, null], [(new MySqlStatementAnalyzer(null, null, 'app'))->database(), (new MySqlStatementAnalyzer(null, null, ''))->database(), (new MySqlStatementAnalyzer())->database()]);
    }

    public function testSemanticsReadsWithTheGrammarModeAndDatabaseOfTheServer(): void
    {
        $semantics = (new MySqlStatementAnalyzer('8.0.36', Mode::fromString('ANSI_QUOTES'), 'app'))->semantics();

        self::assertSame('mysql-8.0.44', $semantics->profile()->grammar->value);
        self::assertTrue($semantics->profile()->lexical->ansiQuotes);
        self::assertSame(['app'], $semantics->context()->catalog->searchPath);
    }

    public function testSemanticsIsSharedBetweenAnalyzersOfTheSameGrammarModeAndDatabase(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.36', Mode::fromString('ANSI_QUOTES'), 'app');

        self::assertSame($analyzer->semantics(), (new MySqlStatementAnalyzer('8.0.40', Mode::fromString('ANSI_QUOTES'), 'app'))->semantics());
        self::assertNotSame($analyzer->semantics(), (new MySqlStatementAnalyzer('8.0.40', Mode::fromString('ANSI_QUOTES'), 'other'))->semantics());
    }

    public function testSemanticsTreatsAnEmptyDatabaseAsNoCurrentDatabase(): void
    {
        self::assertSame(
            (new MySqlStatementAnalyzer())->semantics(),
            (new MySqlStatementAnalyzer(null, null, ''))->semantics(),
        );
    }

    public function testDecoderDecodesBackslashEscapesByDefault(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $token = $analyzer->parser()->tokenize("'a\\nb'")[0];

        self::assertSame("a\nb", $analyzer->decoder()->string($token));
    }

    public function testDecoderKeepsBackslashesUnderNoBackslashEscapes(): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, Mode::fromString('NO_BACKSLASH_ESCAPES'));
        $token = $analyzer->parser()->tokenize("'a\\nb'")[0];

        self::assertSame('a\\nb', $analyzer->decoder()->string($token));
    }

    public function testParserReadsBothParameterStyles(): void
    {
        $tokens = (new MySqlStatementAnalyzer())->parser()->tokenize('SELECT ?, :name');

        self::assertSame(
            ['SELECT_SYM:SELECT', 'PARAM_MARKER:?', ',:,', 'PARAM_MARKER::name', 'END_OF_INPUT:', '$end:'],
            array_map(static fn (Token $token): string => $token->name . ':' . $token->text, $tokens),
        );
    }

    public function testParserReadsDoubleQuotesAsIdentifiersUnderAnsiQuotes(): void
    {
        self::assertSame('IDENT_QUOTED', (new MySqlStatementAnalyzer(null, Mode::fromString('ANSI_QUOTES')))->parser()->tokenize('"x"')[0]->name);
        self::assertSame('TEXT_STRING', (new MySqlStatementAnalyzer())->parser()->tokenize('"x"')[0]->name);
    }

    #[TestWith(['5.7.30', 'mysql-5.7.44'])]
    #[TestWith(['8.0.36', 'mysql-8.0.44'])]
    #[TestWith(['8.1.2-log', 'mysql-8.1.0'])]
    #[TestWith(['8.4.0', 'mysql-8.4.7'])]
    #[TestWith(['9.5.1', 'mysql-9.1.0'])]
    public function testReleaseChoosesTheGrammarOfTheServerMinorRelease(string $version, string $expected): void
    {
        self::assertSame($expected, MySqlStatementAnalyzer::release($version));
    }

    #[TestWith([null])]
    #[TestWith(['abc'])]
    #[TestWith(['5.5.62'])]
    public function testReleaseReturnsNullWithoutAGrammarForTheVersion(?string $version): void
    {
        self::assertNull(MySqlStatementAnalyzer::release($version));
    }

    public function testAnalyzeReadsOneStatement(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT :a, ?');

        self::assertNotNull($statement);
        self::assertSame(StatementKind::Select, $statement->kind());
    }

    public function testAnalyzeReadsWithTheGrammarOfTheRelease(): void
    {
        self::assertNull((new MySqlStatementAnalyzer('5.7.30'))->analyze('WITH c AS (SELECT 1) SELECT * FROM c'));
        self::assertNotNull((new MySqlStatementAnalyzer('8.0.30'))->analyze('WITH c AS (SELECT 1) SELECT * FROM c'));
    }

    #[TestWith([''])]
    #[TestWith(['-- comment'])]
    #[TestWith([';'])]
    #[TestWith(['SELECT 1; SELECT 2'])]
    #[TestWith(['SELEC 1'])]
    public function testAnalyzeReturnsNullForTextThatIsNotOneStatement(string $sql): void
    {
        self::assertNull((new MySqlStatementAnalyzer())->analyze($sql));
    }

    public function testFailureReturnsTheSyntaxError(): void
    {
        $failure = (new MySqlStatementAnalyzer())->failure('SELEC 1');

        self::assertInstanceOf(AnalysisException::class, $failure);
        self::assertSame("Unexpected 'SELEC' at line 1, column 1, expected DELETE_SYM, UPDATE_SYM", $failure->getMessage());
    }

    public function testFailureReturnsNullWhenTheAnalysisDoesNotStop(): void
    {
        self::assertNull((new MySqlStatementAnalyzer())->failure('SELECT 1'));
    }

    public function testSplitReturnsEachStatementWithoutItsTerminator(): void
    {
        self::assertSame(
            ['SELECT 1', 'SELECT 2'],
            (new MySqlStatementAnalyzer())->split("SELECT 1; -- c\nSELECT 2;"),
        );
    }

    public function testSplitDropsATrailingPieceOfCommentsOnly(): void
    {
        self::assertSame(['SELECT 1'], (new MySqlStatementAnalyzer())->split("SELECT 1;\n-- x\n"));
    }

    #[TestWith(['SELEC 1; SELECT 2'])]
    #[TestWith(['SELECT 1;;SELECT 2'])]
    public function testSplitReturnsAScriptItCannotSplitWhole(string $sql): void
    {
        self::assertSame([$sql], (new MySqlStatementAnalyzer())->split($sql));
    }

    #[TestWith([' SELECT 1', true])]
    #[TestWith(['SELEC x', true])]
    #[TestWith(['  -- c ', false])]
    #[TestWith(['/* c */', false])]
    #[TestWith(['', false])]
    public function testHasTokens(string $piece, bool $expected): void
    {
        self::assertSame($expected, (new MySqlStatementAnalyzer())->hasTokens($piece));
    }

    public function testUseDatabaseReadsTheStatementsThatFollowInAnotherDatabase(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $shared = $analyzer->semantics();

        $analyzer->useDatabase('b');
        self::assertSame('b', $analyzer->database());
        self::assertNotSame($shared, $analyzer->semantics());

        $analyzer->useDatabase('');
        self::assertNull($analyzer->database());

        $analyzer->useDatabase('a');
        self::assertSame($shared, $analyzer->semantics());
    }

    public function testSqlModeIsTheSessionsModeAsTheServerSpellsIt(): void
    {
        self::assertSame('STRICT_TRANS_TABLES,NO_ZERO_DATE', (new MySqlStatementAnalyzer(null, Mode::fromString('STRICT_TRANS_TABLES'), null, 'STRICT_TRANS_TABLES,NO_ZERO_DATE'))->sqlMode());
        self::assertSame('ANSI_QUOTES', (new MySqlStatementAnalyzer(null, Mode::fromString('ANSI_QUOTES')))->sqlMode());
        self::assertSame('', (new MySqlStatementAnalyzer())->sqlMode());
    }
}
