<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\LoadData;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFormat;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\LoadDataStatement;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;

#[CoversClass(LoadDataStatement::class)]
#[UsesClass(InputFormat::class)]
#[UsesClass(StatementTokens::class)]
final class LoadDataStatementTest extends TestCase
{
    #[TestWith(["LOAD XML INFILE '/tmp/users.xml' INTO TABLE users"])]
    #[TestWith(['SELECT 1'])]
    public function testRejectsAStatementOtherThanLoadData(string $sql): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Only LOAD DATA can be simulated');

        new LoadDataStatement($statement, new TokenDecoder(), $sql);
    }

    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users"])]
    #[TestWith(["LOAD DATA LOW_PRIORITY INFILE '/tmp/users.tsv' IGNORE INTO TABLE users"])]
    #[TestWith(["LOAD DATA CONCURRENT INFILE '/tmp/users.tsv' REPLACE INTO TABLE missing_table"])]
    public function testRefusesALoadWithoutLocal(string $sql): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('LOAD DATA without LOCAL cannot be simulated');

        new LoadDataStatement($statement, new TokenDecoder(), $sql);
    }

    public function testTableReturnsTheTableTheStatementLoadsInto(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/users.tsv' INTO TABLE `Users`";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame('Users', (new LoadDataStatement($statement, new TokenDecoder(), $sql))->table());
    }

    public function testFileReturnsTheDecodedPath(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/it''s\\\\data.tsv' INTO TABLE users";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame("/tmp/it's\\data.tsv", (new LoadDataStatement($statement, new TokenDecoder(), $sql))->file());
    }

    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users", 'IGNORE'])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' REPLACE INTO TABLE users", 'REPLACE'])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' IGNORE INTO TABLE users", 'IGNORE'])]
    public function testDuplicatesReadsLocalInputAsIgnore(string $sql, string $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new LoadDataStatement($statement, new TokenDecoder(), $sql))->duplicates());
    }

    public function testAssertSimulatedAcceptsAPlainLoad(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users FIELDS TERMINATED BY ','";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        $load->assertSimulated();

        self::assertFalse($load->has('opt_use_partition'));
    }

    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users PARTITION (p0)", 'LOAD DATA PARTITION cannot be simulated safely'])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users CHARACTER SET latin1", 'LOAD DATA CHARACTER SET conversion is not supported'])]
    public function testAssertSimulatedRefusesPartitionsAndCharacterSets(string $sql, string $message): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage($message);

        $load->assertSimulated();
    }

    public function testFormatDefaultsToTabSeparatedLines(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(new InputFormat("\t", '', '\\', '', "\n"), (new LoadDataStatement($statement, new TokenDecoder(), $sql))->format());
    }

    public function testFormatReadsTheFieldAndLineOptions(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users FIELDS TERMINATED BY ',' OPTIONALLY ENCLOSED BY '\"' ESCAPED BY ''"
            . " LINES STARTING BY '>' TERMINATED BY '\\r\\n'";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertEquals(new InputFormat(',', '"', '', '>', "\r\n"), (new LoadDataStatement($statement, new TokenDecoder(), $sql))->format());
    }

    #[TestWith(["FIELDS TERMINATED BY ''", 'LOAD DATA fixed-row input is not supported'])]
    #[TestWith(["LINES TERMINATED BY ''", 'LOAD DATA fixed-row input is not supported'])]
    #[TestWith(["FIELDS ENCLOSED BY '\"\"'", 'LOAD DATA enclosure and escape must be single-byte values'])]
    #[TestWith(["FIELDS ESCAPED BY '!!'", 'LOAD DATA enclosure and escape must be single-byte values'])]
    public function testFormatRefusesFixedRowsAndMultiByteEnclosures(string $clause, string $message): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users " . $clause;
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage($message);

        $load->format();
    }

    public function testTermsReturnsTheOptionsByTheirKeyword(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users COLUMNS terminated BY ';' ENCLOSED BY '\\'' LINES STARTING BY 'x'";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        self::assertSame(['TERMINATED' => ';', 'ENCLOSED' => "'"], $load->terms('field_term'));
        self::assertSame(['STARTING' => 'x'], $load->terms('line_term'));
    }

    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users", 0])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users IGNORE 3 LINES", 3])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users IGNORE 2 ROWS", 2])]
    public function testIgnoredLinesReturnsTheLinesToSkip(string $sql, int $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new LoadDataStatement($statement, new TokenDecoder(), $sql))->ignoredLines());
    }

    public function testTargetsReturnsTheColumnsAndUserVariablesInOrder(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users (id, @Raw, `name`, @'quoted', @`tick`)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame(['id', '@Raw', 'name', '@quoted', '@tick'], (new LoadDataStatement($statement, new TokenDecoder(), $sql))->targets());
    }

    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users"])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users ()"])]
    public function testTargetsIsNullWithoutAList(string $sql): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertNull((new LoadDataStatement($statement, new TokenDecoder(), $sql))->targets());
    }

    public function testAssignmentsReturnTheExpressionsAndTheUserVariablesTheyRead(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users (id, @raw) SET Score = @raw + @RAW, tag = UPPER(@'raw'), zone = @@session.time_zone";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        $assignments = (new LoadDataStatement($statement, new TokenDecoder(), $sql))->assignments();

        self::assertSame(
            [
                ['Score', '@raw + @RAW', [['@raw', 'raw'], ['@RAW', 'raw']]],
                ['tag', "UPPER(@'raw')", [["@'raw'", 'raw']]],
                ['zone', '@@session.time_zone', []],
            ],
            array_map(
                static fn (array $assignment): array => [
                    $assignment[0],
                    $assignment[1]->slice($sql),
                    array_map(static fn (array $variable): array => [$variable[0]->slice($sql), $variable[1]], $assignment[2]),
                ],
                $assignments,
            ),
        );
    }

    public function testAssignmentsAreEmptyWithoutSet(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users (id, @raw)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame([], (new LoadDataStatement($statement, new TokenDecoder(), $sql))->assignments());
    }

    public function testHasAnswersWhetherAClauseIsWritten(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        self::assertTrue($load->has('opt_local'));
        self::assertFalse($load->has('opt_duplicate'));
        self::assertFalse($load->has('no_such_clause'));
    }

    public function testIdentifierReadsANameOrAString(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/a' INTO TABLE users (@`the``name`, @'it''s')";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);
        $tokens = $statement->tree()->find('field_or_var');
        self::assertCount(2, $tokens);
        $name = $tokens[0]->lastToken();
        $string = $tokens[1]->lastToken();
        self::assertNotNull($name);
        self::assertNotNull($string);

        self::assertSame('the`name', $load->identifier($name));
        self::assertSame("it's", $load->identifier($string));
    }
}
