<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\LoadData;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\LoadDataStatement;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\MySqlLoadDataProjector;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\ScalarExpression::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\StringCoercion::class)]
#[CoversClass(MySqlLoadDataProjector::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer::class)]
#[CoversClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFile::class)]
#[CoversClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFormat::class)]
#[CoversClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\RecordParser::class)]
#[UsesClass(LoadDataStatement::class)]
#[UsesClass(SourceText::class)]
final class MySqlLoadDataProjectorTest extends TestCase
{
    public function testProjectsDefaultTabSeparatedInputAndNullMarker(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(20, fwrite($stream, "1\tAlice\n2\t\\N\n3\tA\\tB\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50), slug VARCHAR(50) AS (LOWER(name)))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items IGNORE 0 LINES";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringStartsWith('INSERT IGNORE INTO `items` (`id`, `name`) VALUES ', $projected);
        self::assertStringContainsString("CAST('Alice' AS CHAR)", $projected);
        self::assertStringContainsString('NULL', $projected);
        self::assertStringContainsString("CAST('A", $projected);
        self::assertStringContainsString("B' AS CHAR)", $projected);
        self::assertStringNotContainsString('`slug`', $projected);
        self::assertSame(2, substr_count($projected, '), ('));
    }

    public function testProjectsCsvPrefixesIgnoredRowsUserVariablesAndSetExpressions(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "header\r\n>1,\"Alice, A\"\r\nignored\r\n>2,\"NULL\"\r\n";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50), source VARCHAR(50) DEFAULT \'load\')',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items FIELDS TERMINATED BY ',' OPTIONALLY ENCLOSED BY '\"' ESCAPED BY '\\\\'"
            . " LINES STARTING BY '>' TERMINATED BY '\\r\\n' IGNORE 1 LINES (id, @raw)"
            . ' SET name = UPPER(@raw)';
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringStartsWith('INSERT IGNORE INTO `items` (`id`, `name`) VALUES ', $projected);
        self::assertStringContainsString("UPPER(CAST('Alice, A' AS CHAR))", $projected);
        self::assertStringContainsString("UPPER(CAST('NULL' AS CHAR))", $projected);
        self::assertStringContainsString("(CAST('1' AS CHAR)", $projected);
        self::assertStringNotContainsString("CAST('>1' AS CHAR)", $projected);
        self::assertStringNotContainsString('header', $projected);
        self::assertStringNotContainsString('ignored', $projected);
        self::assertSame(2, substr_count($projected, 'UPPER('));
    }

    public function testProjectsReplaceAndMissingFieldsAsDefault(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(2, fwrite($stream, "7\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50) DEFAULT \'unknown\')',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' REPLACE INTO TABLE items (id, name)";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringStartsWith('REPLACE INTO `items` (`id`, `name`) VALUES ', $projected);
        self::assertStringEndsWith("(CAST('7' AS CHAR), DEFAULT)", $projected);
    }

    public function testIgnoreRowsSkipsCompleteRecordsWithoutARequiredPrefix(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "header\n1\tAlice\n2\tBob\n";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items IGNORE 1 LINES";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringNotContainsString('header', $projected);
        self::assertStringContainsString("CAST('1' AS CHAR), CAST('Alice' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('2' AS CHAR), CAST('Bob' AS CHAR)", $projected);
        self::assertSame(1, substr_count($projected, '), ('));
    }

    public function testNoIgnoreClauseKeepsEveryRecord(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "1\tAlice\n2\tBob\n";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringContainsString("CAST('1' AS CHAR), CAST('Alice' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('2' AS CHAR), CAST('Bob' AS CHAR)", $projected);
        self::assertSame(1, substr_count($projected, '), ('));
    }

    public function testDefaultTargetsPreserveValuePositionsAroundGeneratedColumns(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(8, fwrite($stream, "1\tAlice\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, doubled INT AS (id * 2), name VARCHAR(50))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringStartsWith('INSERT IGNORE INTO `items` (`id`, `name`) VALUES ', $projected);
        self::assertStringEndsWith("(CAST('1' AS CHAR), CAST('Alice' AS CHAR))", $projected);
        self::assertStringNotContainsString('`doubled`', $projected);
    }

    public function testProjectsEmptyInputAsAnEmptySelect(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' IGNORE INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertSame('INSERT IGNORE INTO `items` (`id`) SELECT NULL AS `id` FROM DUAL WHERE FALSE', $projected);
    }

    public function testRejectsUnreadableInputBeforeProjection(): void
    {
        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '/path/that/does/not/exist' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('input file is not readable');

        (new MySqlLoadDataProjector($registry))->project($statement, $sql);
    }

    public function testRejectsGeneratedColumnTargets(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(2, fwrite($stream, "1\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, doubled INT AS (id * 2))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items (doubled)";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('generated column');

        (new MySqlLoadDataProjector($registry))->project($statement, $sql);
    }

    public function testDecodesControlEscapesAndEscapedRecordTerminators(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $encoded = "1\tA\\0B\\bC\\nD\\rE\\tF\\ZG\\\\H\\\nJ\n";
        self::assertSame(strlen($encoded), fwrite($stream, $encoded));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT PRIMARY KEY, payload VARCHAR(255))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);
        $decoded = "A\0B\x08C\nD\rE\tF\x1aG\\H\nJ";

        self::assertStringContainsString("CONVERT(X'" . bin2hex($decoded) . "' USING utf8mb4)", $projected);
        self::assertSame(0, substr_count($projected, '), ('));
    }

    public function testDistinguishesQuotedNullAndDoubledEnclosures(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $encoded = "1,\"A\"\"B\",\"NULL\",NULL,\\N,A\\,B\n";
        self::assertSame(strlen($encoded), fwrite($stream, $encoded));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT, a VARCHAR(20), b VARCHAR(20), c VARCHAR(20), d VARCHAR(20), e VARCHAR(20))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items FIELDS TERMINATED BY ',' OPTIONALLY ENCLOSED BY '\"' ESCAPED BY '\\\\'";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringContainsString("CAST('A\"B' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('NULL' AS CHAR)", $projected);
        self::assertSame(2, substr_count($projected, ', NULL'));
        self::assertStringContainsString("CAST('A,B' AS CHAR)", $projected);
    }

    public function testProjectsEverySetTarget(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "1\talice\timport\n";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT, name VARCHAR(20), note VARCHAR(20), source VARCHAR(20))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items (id, @Raw, source) SET name = UPPER(@RAW), note = CONCAT(@raw, '!')";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringContainsString('`id`, `name`, `note`, `source`', $projected);
        self::assertStringContainsString("UPPER(CAST('alice' AS CHAR))", $projected);
        self::assertStringContainsString("CONCAT(CAST('alice' AS CHAR), '!')", $projected);
        self::assertStringEndsWith(", CAST('import' AS CHAR))", $projected);
    }

    public function testRejectsAMissingTargetBeforeReadingTheInput(): void
    {
        $parser = new MySqlStatementAnalyzer();
        $sql = "LOAD DATA LOCAL INFILE '/path/that/does/not/exist' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnknownSchemaException::class);

        (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->project($statement, $sql);
    }

    #[TestWith(["LOAD DATA INFILE '%s' INTO TABLE items"])]
    #[TestWith(["LOAD DATA LOW_PRIORITY INFILE '%s' INTO TABLE items"])]
    #[TestWith(["LOAD DATA CONCURRENT INFILE '%s' REPLACE INTO TABLE items"])]
    public function testRefusesALoadWithoutLocalEvenWhenTheClientHoldsTheFile(string $template): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(2, fwrite($stream, "1\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = sprintf($template, str_replace("'", "''", $path));
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage(LoadDataStatement::SERVER_FILE);

        (new MySqlLoadDataProjector($registry))->project($statement, $sql);
    }

    public function testRefusesALoadWithoutLocalBeforeLookingUpItsTable(): void
    {
        $sql = "LOAD DATA LOW_PRIORITY INFILE 'text' INTO TABLE _sqlfaker_identifier";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage(LoadDataStatement::SERVER_FILE);

        (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->project($statement, $sql);
    }

    public function testRejectsAReadableDirectoryAsANonFileInput(): void
    {
        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $path = sys_get_temp_dir();
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('LOAD DATA input file is not readable');

        (new MySqlLoadDataProjector($registry))->project($statement, $sql);
    }

    public function testEmptyExplicitColumnListReadsEveryColumnAsMySqlDoes(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(2, fwrite($stream, "1\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items ()";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringStartsWith('INSERT IGNORE INTO `items` (`id`) VALUES ', $projected);
    }

    public function testFieldStateHandlesFirstFieldEnclosuresAndFinalEscapeBoundaries(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "\"A\"\"\nB\",\"x\ny\"\n\"P\nQ\",r\nA\"B\nNULL,z\nA\\N,z\nE\\t\"F\nC\\t\nD\\";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (first_col VARCHAR(50), second_col VARCHAR(50))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items FIELDS TERMINATED BY ',' OPTIONALLY ENCLOSED BY '\"' ESCAPED BY '\\\\'";
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringContainsString("CAST('A\"\nB' AS CHAR), CAST('x\ny' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('P\nQ' AS CHAR), CAST('r' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('A\"B' AS CHAR), DEFAULT", $projected);
        self::assertStringContainsString('VALUES ', $projected);
        self::assertStringContainsString('(NULL, CAST(\'z\' AS CHAR))', $projected);
        self::assertStringContainsString("CAST('AN' AS CHAR), CAST('z' AS CHAR)", $projected);
        self::assertStringContainsString("CAST('E\t\"F' AS CHAR), DEFAULT", $projected);
        self::assertStringContainsString("CAST('C\t' AS CHAR), DEFAULT", $projected);
        self::assertStringContainsString("CONVERT(X'445c' USING utf8mb4) AS CHAR), DEFAULT", $projected);
        self::assertSame(7, substr_count($projected, '), ('));
    }

    public function testSetVariableSubstitutionIsForwardOnlyAndPreservesSystemVariables(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $contents = "1\talice\tv1\n";
        self::assertSame(strlen($contents), fwrite($stream, $contents));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE items (id INT, name VARCHAR(100))',
        );
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path)
            . "' INTO TABLE items (id, @raw, @version)"
            . ' SET name = CONCAT(@@version, @raw, @ + @raw, @missing, @raw)';
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        $projected = (new MySqlLoadDataProjector($registry))->project($statement, $sql);

        self::assertStringContainsString(
            "CONCAT(@@version, CAST('alice' AS CHAR), @ + CAST('alice' AS CHAR),"
                . " @missing, CAST('alice' AS CHAR))",
            $projected,
        );
    }

    #[TestWith(["FIELDS TERMINATED BY ''", 'fixed-row'])]
    #[TestWith(["LINES TERMINATED BY ''", 'fixed-row'])]
    #[TestWith(["FIELDS ENCLOSED BY 'xx'", 'single-byte'])]
    #[TestWith(["FIELDS ESCAPED BY 'xx'", 'single-byte'])]
    #[TestWith(['PARTITION (p0)', 'PARTITION'])]
    #[TestWith(['CHARACTER SET latin1', 'CHARACTER SET'])]
    #[TestWith(['(id, ID)', 'Duplicate'])]
    #[TestWith(['(missing)', 'Unknown'])]
    public function testRejectsUnsupportedLoadDataShapes(string $clause, string $message): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(2, fwrite($stream, "1\n"));
        $metadata = stream_get_meta_data($stream);
        $path = $metadata['uri'] ?? null;
        self::assertIsString($path);

        $parser = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $sql = "LOAD DATA LOCAL INFILE '" . str_replace("'", "''", $path) . "' INTO TABLE items " . $clause;
        $statement = $parser->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage($message);

        (new MySqlLoadDataProjector($registry))->project($statement, $sql);
    }

    public function testTargetsDefaultToEveryColumnThatIsNotGenerated(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, doubled INT AS (id * 2), name VARCHAR(50))');
        self::assertNotNull($definition);

        self::assertSame(['id', 'name'], (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->targets(null, $definition, 'LOAD DATA'));
    }

    public function testTargetsSpellListedColumnsAsTheTableDeclaresThemAndKeepUserVariables(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (Id INT PRIMARY KEY, name VARCHAR(50))');
        self::assertNotNull($definition);

        self::assertSame(
            ['@skip', 'Id', 'name'],
            (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->targets(['@skip', 'ID', 'NAME'], $definition, 'LOAD DATA'),
        );
    }

    public function testTargetsRejectATargetListedTwice(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50))');
        self::assertNotNull($definition);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Duplicate LOAD DATA input target');

        (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->targets(['@v', 'id', '@V'], $definition, 'LOAD DATA');
    }

    public function testAssignmentsAreKeyedByTheDeclaredColumn(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, Name VARCHAR(50))');
        self::assertNotNull($definition);
        $sql = "LOAD DATA LOCAL INFILE '/tmp/items.tsv' INTO TABLE items (id, @raw) SET name = UPPER(@raw)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        $assignments = (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->assignments(new LoadDataStatement($statement, new TokenDecoder(), $sql), $definition, $sql);

        self::assertSame(['Name'], array_keys($assignments));
        self::assertSame('UPPER(@raw)', $assignments['Name'][0]->slice($sql));
        self::assertSame('@raw', $assignments['Name'][1][0][0]->slice($sql));
        self::assertSame('raw', $assignments['Name'][1][0][1]);
    }

    public function testAssignmentsRejectAColumnSetTwice(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50))');
        self::assertNotNull($definition);
        $sql = "LOAD DATA LOCAL INFILE '/tmp/items.tsv' INTO TABLE items (id) SET name = 'a', NAME = 'b'";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $load = new LoadDataStatement($statement, new TokenDecoder(), $sql);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Duplicate LOAD DATA SET target');

        (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->assignments($load, $definition, $sql);
    }

    public function testColumnReturnsTheDeclaredSpelling(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, DisplayName VARCHAR(50))');
        self::assertNotNull($definition);

        self::assertSame('DisplayName', (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->column('displayname', $definition, 'LOAD DATA'));
    }

    #[TestWith(['doubled', 'LOAD DATA cannot assign a generated column'])]
    #[TestWith(['missing', 'Unknown LOAD DATA target column'])]
    public function testColumnRejectsAGeneratedOrUnknownColumn(string $column, string $message): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, doubled INT AS (id * 2))');
        self::assertNotNull($definition);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage($message);

        (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->column($column, $definition, 'LOAD DATA');
    }

    public function testColumnsAreTheWrittenColumnsInTableOrder(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50), note TEXT, score INT)');
        self::assertNotNull($definition);
        $sql = "LOAD DATA LOCAL INFILE '/tmp/items.tsv' INTO TABLE items (score, @raw, id) SET name = @raw";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $projector = new MySqlLoadDataProjector(new TableDefinitionRegistry());
        $assignments = $projector->assignments(new LoadDataStatement($statement, new TokenDecoder(), $sql), $definition, $sql);

        self::assertSame(['id', 'name', 'score'], $projector->columns(['score', '@raw', 'id'], $assignments, $definition));
        self::assertSame([], $projector->columns(['@only'], [], $definition));
    }

    public function testRowGivesFieldsToColumnsAndUserVariablesToSetExpressions(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50), note TEXT, tag TEXT)');
        self::assertNotNull($definition);
        $sql = "LOAD DATA LOCAL INFILE '/tmp/items.tsv' INTO TABLE items (id, @raw, note, @missing) SET name = CONCAT(@RAW, '!'), tag = COALESCE(@missing, @unset)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $projector = new MySqlLoadDataProjector(new TableDefinitionRegistry());
        $assignments = $projector->assignments(new LoadDataStatement($statement, new TokenDecoder(), $sql), $definition, $sql);

        self::assertSame(
            [
                'id' => "CAST('1' AS CHAR)",
                'note' => 'NULL',
                'name' => "(CONCAT(CAST('it''s' AS CHAR), '!'))",
                'tag' => '(COALESCE(NULL, @unset))',
            ],
            $projector->row(['id', '@raw', 'note', '@missing'], $assignments, ['1', "it's", null], SourceText::of($statement)),
        );
    }

    public function testRowGivesAColumnWithoutAFieldItsDefault(): void
    {
        $sql = "LOAD DATA LOCAL INFILE '/tmp/items.tsv' INTO TABLE items (id, name)";
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame(
            ['id' => "CAST('7' AS CHAR)", 'name' => 'DEFAULT'],
            (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->row(['id', 'name'], [], ['7'], SourceText::of($statement)),
        );
    }

    #[TestWith(['REPLACE', 'REPLACE INTO '])]
    #[TestWith(['IGNORE', 'INSERT IGNORE INTO '])]
    public function testInsertWritesEveryRowWithDefaultForAMissingColumn(string $duplicates, string $prefix): void
    {
        self::assertSame(
            $prefix . "`my``items` (`id`, `name`) VALUES (1, 'a'), (2, DEFAULT)",
            (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->insert($duplicates, 'my`items', ['id', 'name'], [['id' => '1', 'name' => "'a'"], ['id' => '2']]),
        );
    }

    public function testInsertOfNoRowsSelectsNothing(): void
    {
        self::assertSame(
            'INSERT IGNORE INTO `items` (`id`, `name`) SELECT NULL AS `id`, NULL AS `name` FROM DUAL WHERE FALSE',
            (new MySqlLoadDataProjector(new TableDefinitionRegistry()))->insert('IGNORE', 'items', ['id', 'name'], []),
        );
    }
}
