<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlParser\Parser\Node;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Rewrite\QueryKind;

#[CoversClass(MySqlQueryGuard::class)]
class MySqlQueryGuardTest extends TestCase
{
    public function testClassifiesReadStatements(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('SELECT * FROM users'));
        self::assertSame(QueryKind::READ, $guard->classify('WITH cte AS (SELECT 1) SELECT * FROM users'));
    }

    public function testClassifiesSingleSelectExpressionsSplitByThirdPartyParser(): void
    {
        $guard = new MySqlQueryGuard();

        self::assertSame(QueryKind::READ, $guard->classify('SELECT 1 EXCEPT SELECT 2'));
        self::assertSame(QueryKind::READ, $guard->classify('SELECT 1 INTERSECT SELECT 2'));
        self::assertSame(QueryKind::READ, $guard->classify('SELECT 1 WHERE CASE WHEN EXISTS(SELECT 1) THEN TRUE ELSE FALSE END'));
        self::assertNull($guard->classify('SELECT 1; SELECT 2'));
    }

    public function testClassifiesInsertWithCompoundSelectAsOneWrite(): void
    {
        $guard = new MySqlQueryGuard();

        self::assertSame(
            QueryKind::WRITE_SIMULATED,
            $guard->classify('INSERT INTO combined (id) SELECT id FROM archive UNION ALL SELECT id FROM current'),
        );
    }

    public function testClassifiesWriteStatements(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('UPDATE users SET name = "A" WHERE id = 1'));
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('DELETE FROM users WHERE id = 1'));
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('INSERT INTO users (id, name) VALUES (1, "A")'));
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('WITH cte AS (SELECT 1) UPDATE users SET name = "B" WHERE id = 1'));
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('WITH `tmp31862` AS( SELECT x862873 ) UPDATE tmp743270 SET tmp526670 = y32462'));
    }

    public function testReturnsNullForUnsupportedStatements(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('DROP DATABASE test'));
        self::assertNull($guard->classify('CREATE DATABASE test'));
        self::assertNull($guard->classify('SELECT 1; SELECT 2'));
    }

    public function testClassifiesReadOnlyDiagnosticsAsRead(): void
    {
        $guard = new MySqlQueryGuard();

        self::assertSame(QueryKind::READ, $guard->classify('EXPLAIN SELECT * FROM users'));
        self::assertSame(QueryKind::READ, $guard->classify('EXPLAIN UPDATE users SET active = FALSE'));
        self::assertSame(QueryKind::READ, $guard->classify('DESCRIBE users'));
        self::assertSame(QueryKind::READ, $guard->classify('SHOW CREATE TABLE users'));
        self::assertNull($guard->classify('EXPLAIN ANALYZE UPDATE users SET active = FALSE'));
    }

    public function testClassifiesDdlStatements(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('DROP TABLE users'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('CREATE TABLE demo (id INT)'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users ADD COLUMN email VARCHAR(255)'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users DROP COLUMN email'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users MODIFY COLUMN name VARCHAR(500)'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users CHANGE COLUMN name full_name VARCHAR(255)'));
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users RENAME TO members'));
    }

    public function testAssertAllowedThrowsOnForbidden(): void
    {
        $guard = new MySqlQueryGuard();

        self::expectException(RuntimeException::class);
        self::expectExceptionMessage('ZTD Write Protection');

        $guard->assertAllowed('DROP DATABASE test');
    }

    public function testAssertAllowedAcceptsASelect(): void
    {
        $guard = new MySqlQueryGuard();

        $guard->assertAllowed('SELECT 1');

        self::assertSame(QueryKind::READ, $guard->classify('SELECT 1'));
    }

    public function testClassifiesSelectIntoAsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('SELECT * INTO OUTFILE "/tmp/data" FROM users'));
    }

    public function testClassifiesTruncateAsWriteSimulated(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('TRUNCATE TABLE users'));
    }

    public function testClassifiesReplaceAsWriteSimulated(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("REPLACE INTO users (id, name) VALUES (1, 'Alice')"));
    }

    public function testClassifiesLoadDataAsWriteSimulated(): void
    {
        $guard = new MySqlQueryGuard();

        self::assertSame(
            QueryKind::WRITE_SIMULATED,
            $guard->classify("LOAD DATA LOCAL INFILE '/tmp/users.tsv' INTO TABLE users"),
        );
    }

    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users"])]
    #[TestWith(["LOAD DATA LOW_PRIORITY INFILE 'text' INTO TABLE _sqlfaker_identifier"])]
    #[TestWith(["LOAD DATA CONCURRENT INFILE '/tmp/users.tsv' REPLACE INTO TABLE users"])]
    public function testClassifiesLoadDataWithoutLocalAsNull(string $sql): void
    {
        self::assertNull((new MySqlQueryGuard())->classify($sql));
    }

    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/users.tsv' INTO TABLE users", true])]
    #[TestWith(["LOAD DATA CONCURRENT LOCAL INFILE '/tmp/users.tsv' IGNORE INTO TABLE users", true])]
    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users", false])]
    #[TestWith(["LOAD DATA LOW_PRIORITY INFILE '/tmp/users.tsv' INTO TABLE users", false])]
    public function testLoadsClientFileAnswersWhetherTheLoadIsLocal(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new MySqlQueryGuard())->loadsClientFile($statement));
    }

    public function testClassifiesEmptySqlAsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify(''));
    }

    public function testClassifiesCreateIndexAsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('CREATE INDEX idx_name ON users (name)'));
    }

    public function testClassifiesDropIndexAsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('DROP INDEX idx_name ON users'));
    }

    public function testAssertAllowedDoesNotThrowForWrite(): void
    {
        $guard = new MySqlQueryGuard();
        $guard->assertAllowed('INSERT INTO users (id) VALUES (1)');
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('INSERT INTO users (id) VALUES (1)'));
    }

    public function testAssertAllowedDoesNotThrowForDdl(): void
    {
        $guard = new MySqlQueryGuard();
        $guard->assertAllowed('CREATE TABLE t (id INT)');
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('CREATE TABLE t (id INT)'));
    }

    public function testClassifyWithStatementNoCteParser(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('WITH cte AS (SELECT 1) SELECT * FROM cte'));
    }

    public function testClassifyWithInsertWithPrefixIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) INSERT INTO users SELECT * FROM cte'));
    }

    public function testClassifyWithDeleteFallback(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('WITH cte AS (SELECT 1) DELETE FROM users WHERE id IN (SELECT * FROM cte)'));
    }

    public function testClassifyWithSelectFallback(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('WITH cte AS (SELECT 1) SELECT * FROM cte'));
    }

    public function testClassifyWithQuotedStringsFallback(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify("WITH cte AS (SELECT 'SELECT') SELECT * FROM cte");
        self::assertSame(QueryKind::READ, $result);
    }

    public function testClassifyMultipleStatementsReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('SELECT 1; SELECT 2'));
    }

    public function testClassifyAlterWithoutTableReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('ALTER DATABASE test DEFAULT CHARACTER SET utf8'));
    }

    public function testAssertAllowedThrowsForSelectInto(): void
    {
        $guard = new MySqlQueryGuard();
        self::expectException(RuntimeException::class);
        $guard->assertAllowed('SELECT * INTO OUTFILE "/tmp/data" FROM users');
    }

    public function testClassifyWithEscapedBackslashInStringFallback(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify("WITH cte AS (SELECT 'it\\'s') SELECT * FROM cte");
        self::assertSame(QueryKind::READ, $result);
    }

    public function testClassifyWithDoubleQuotedStringFallback(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('WITH cte AS (SELECT "DELETE") SELECT * FROM cte');
        self::assertSame(QueryKind::READ, $result);
    }

    public function testClassifyWithBacktickQuotedIdentifierFallback(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('WITH cte AS (SELECT `UPDATE` FROM t) SELECT * FROM cte');
        self::assertSame(QueryKind::READ, $result);
    }

    public function testClassifyWithNestedParensFallback(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('WITH cte AS (SELECT (1+2)) SELECT * FROM cte');
        self::assertSame(QueryKind::READ, $result);
    }

    public function testClassifyWithFallbackNonAlphaAfterKeyword(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('WITH cte AS (SELECT 1) DELETE FROM users WHERE id = 1');
        self::assertSame(QueryKind::WRITE_SIMULATED, $result);
    }

    public function testClassifyWithNullCteParserIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('WITH cte AS (SELECT 1) GRANT ALL ON users TO admin');
        self::assertNull($result);
    }

    public function testClassifyDropViewReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('DROP VIEW v'));
    }

    public function testClassifyCreateViewReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('CREATE VIEW v AS SELECT 1'));
    }

    public function testClassifyStatementWithCreateNonTableReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('CREATE INDEX idx ON t(c)'));
    }

    public function testClassifyStatementWithAlterNonTableReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('ALTER DATABASE test CHARACTER SET utf8'));
    }

    public function testClassifyStatementDropNonTableReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('DROP INDEX idx ON t'));
    }

    public function testClassifyWithFallbackDeleteInWith(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('WITH cte AS (SELECT 1) DELETE FROM users WHERE id = 1'));
    }

    public function testClassifyWithWithPrefixInsertInWithIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) INSERT INTO users (id) VALUES (1)'));
    }

    public function testClassifyWithFallbackReplaceInWithReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) REPLACE INTO users (id) VALUES (1)'));
    }

    public function testClassifyWithFallbackTruncateInWithReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) TRUNCATE TABLE users'));
    }

    public function testClassifyWithFallbackCreateInWithReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) CREATE TABLE t (id INT)'));
    }

    public function testClassifyWithFallbackDropInWithReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) DROP TABLE users'));
    }

    public function testClassifyWithFallbackAlterInWithReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('WITH cte AS (SELECT 1) ALTER TABLE users ADD COLUMN x INT'));
    }

    public function testClassifyWithFallbackQuotedStringContainingKeyword(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify("WITH cte AS (SELECT 'DELETE FROM x') SELECT * FROM users"));
    }

    public function testClassifyWithFallbackBacktickQuotedIdentifier(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('WITH `DELETE` AS (SELECT 1) SELECT * FROM `DELETE`'));
    }

    public function testClassifyWithFallbackDoubleQuotedString(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('WITH cte AS (SELECT "test") UPDATE t SET a = 1'));
    }

    public function testClassifyWithFallbackEscapedQuoteInString(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("WITH cte AS (SELECT 'it\\'s') UPDATE t SET a = 1"));
    }

    public function testClassifyWithFallbackLowercaseKeywords(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('with cte as (select 1) update t set a = 1'));
    }

    public function testClassifyStatementSelectIntoReturnsNull(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull($guard->classify('SELECT * INTO OUTFILE "/tmp/data" FROM users'));
    }

    public function testClassifyCreateNonTableDoesNotFallThroughToAlter(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('CREATE INDEX idx ON t(c)');
        self::assertNull($result);
    }

    public function testClassifyDropNonTableDoesNotFallThroughToAlter(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('DROP INDEX idx ON t');
        self::assertNull($result);
    }

    public function testClassifyAlterNonTableDoesNotFallThroughToWith(): void
    {
        $guard = new MySqlQueryGuard();
        $result = $guard->classify('ALTER DATABASE test CHARACTER SET utf8');
        self::assertNull($result);
    }

    public function testClassifyTruncateIsWriteSimulated(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('TRUNCATE TABLE users'));
    }

    public function testClassifyReplaceIsWriteSimulated(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("REPLACE INTO users (id, name) VALUES (1, 'Alice')"));
    }

    public function testAssertAllowedThrowsForUnsupportedSql(): void
    {
        $guard = new MySqlQueryGuard();
        self::expectException(RuntimeException::class);
        $guard->assertAllowed('DROP DATABASE test');
    }

    public function testAssertAllowedDoesNotThrowForSelect(): void
    {
        $guard = new MySqlQueryGuard();
        $guard->assertAllowed('SELECT 1');
        self::assertSame(QueryKind::READ, $guard->classify('SELECT 1'));
    }


    public function testKindOfReturnsReadForSelect(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT 1');
        self::assertNotNull($statement);
        self::assertSame(QueryKind::READ, (new MySqlQueryGuard())->kindOf($statement));
    }

    public function testKindOfReturnsNullForCreateIndex(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE INDEX idx ON t(c)');
        self::assertNotNull($statement);
        self::assertNull((new MySqlQueryGuard())->kindOf($statement));
    }

    public function testKindOfReturnsNullForDropIndex(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('DROP INDEX idx ON t');
        self::assertNotNull($statement);
        self::assertNull((new MySqlQueryGuard())->kindOf($statement));
    }

    public function testKindOfReturnsNullForAlterDatabase(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('ALTER DATABASE test CHARACTER SET utf8');
        self::assertNotNull($statement);
        self::assertNull((new MySqlQueryGuard())->kindOf($statement));
    }

    public function testClassifyWithFallbackNestedSubquerySkipsKeywordsInParens(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(
            QueryKind::READ,
            $guard->classify('WITH cte AS (SELECT 1, (SELECT 2)) SELECT * FROM cte')
        );
    }

    public function testClassifyWithFallbackCaseSensitiveKeywordHandling(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(
            QueryKind::WRITE_SIMULATED,
            $guard->classify('with cte as (select 1) update t set a = 1')
        );
    }

    public function testClassifyWithFallbackSingleQuoteWithBackslashEscape(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(
            QueryKind::WRITE_SIMULATED,
            $guard->classify("WITH cte AS (SELECT 'it\\'s a UPDATE') DELETE FROM t WHERE id = 1")
        );
    }

    public function testClassifyWithFallbackBacktickNotEscapedByBackslash(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(
            QueryKind::READ,
            $guard->classify('WITH `DELETE` AS (SELECT 1) SELECT * FROM `DELETE`')
        );
    }

    public function testClassifyWithWithPrefixReplaceIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) REPLACE INTO users (id) VALUES (1)')
        );
    }

    public function testClassifyWithWithPrefixTruncateIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) TRUNCATE TABLE users')
        );
    }

    public function testClassifyWithWithPrefixCreateIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) CREATE TABLE t2 (id INT)')
        );
    }

    public function testClassifyWithWithPrefixDropIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) DROP TABLE users')
        );
    }

    public function testClassifyWithWithPrefixAlterIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) ALTER TABLE users ADD COLUMN x INT')
        );
    }

    public function testClassifyWithFallbackSelectAfterCteFallsToRead(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertSame(
            QueryKind::READ,
            $guard->classify('WITH `t` AS( SELECT 1 ) SELECT * FROM users')
        );
    }

    public function testClassifyWithWithPrefixUnrecognizedKeywordIsNotClassifiedAsMySqlRejectsIt(): void
    {
        $guard = new MySqlQueryGuard();
        self::assertNull(
            $guard->classify('WITH `t` AS( SELECT 1 ) GRANT ALL ON t TO admin')
        );
    }

    public function testSelectClassifiesAsRead(): void
    {
        $kind = (new MySqlQueryGuard())->classify('SELECT id, name FROM users WHERE id = 1');
        self::assertSame(QueryKind::READ, $kind);
    }

    public function testInsertClassifiesAsWriteSimulated(): void
    {
        $kind = (new MySqlQueryGuard())->classify("INSERT INTO users (id, name) VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $kind);
    }

    public function testUpdateClassifiesAsWriteSimulated(): void
    {
        $kind = (new MySqlQueryGuard())->classify("UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertSame(QueryKind::WRITE_SIMULATED, $kind);
    }

    public function testDeleteClassifiesAsWriteSimulated(): void
    {
        $kind = (new MySqlQueryGuard())->classify('DELETE FROM users WHERE id = 1');
        self::assertSame(QueryKind::WRITE_SIMULATED, $kind);
    }

    public function testCreateTableClassifiesAsDdlSimulated(): void
    {
        $kind = (new MySqlQueryGuard())->classify('CREATE TABLE orders (id INT PRIMARY KEY, amount DECIMAL(10,2))');
        self::assertSame(QueryKind::DDL_SIMULATED, $kind);
    }

    public function testDropTableClassifiesAsDdlSimulated(): void
    {
        $kind = (new MySqlQueryGuard())->classify('DROP TABLE orders');
        self::assertSame(QueryKind::DDL_SIMULATED, $kind);
    }

    public function testClassifyReturnsNullForGarbageInput(): void
    {
        self::assertNull((new MySqlQueryGuard())->classify('NOT VALID SQL %%% @@@'));
    }

    #[TestWith(['EXPLAIN SELECT * FROM users', true])]
    #[TestWith(['DESCRIBE users', true])]
    #[TestWith(['SHOW TABLES', true])]
    #[TestWith(['SELECT * FROM users', false])]
    #[TestWith(['INSERT INTO users (id) VALUES (1)', false])]
    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users", false])]
    public function testRunsAsWrittenOnlyStatementsThatReadThePhysicalSchema(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new MySqlQueryGuard())->runsAsWritten($statement));
    }

    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users", true])]
    #[TestWith(["LOAD DATA LOCAL INFILE '/tmp/users.tsv' REPLACE INTO TABLE users", true])]
    #[TestWith(['INSERT INTO users (id) VALUES (1)', false])]
    #[TestWith(['TRUNCATE TABLE users', false])]
    public function testLoadsDataAnswersWhetherTheStatementIsLoadData(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new MySqlQueryGuard())->loadsData($statement));
    }

    #[TestWith(['EXPLAIN ANALYZE UPDATE users SET active = FALSE', true])]
    #[TestWith(['EXPLAIN ANALYZE FORMAT=TREE DELETE FROM users', true])]
    #[TestWith(['EXPLAIN ANALYZE INSERT INTO users (id) VALUES (1)', true])]
    #[TestWith(['EXPLAIN UPDATE users SET active = FALSE', false])]
    #[TestWith(['EXPLAIN FORMAT=TREE DELETE FROM users', false])]
    #[TestWith(['SELECT 1', false])]
    public function testExplainsWriteOnlyWhenExplainAnalyzeRunsAWrite(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new MySqlQueryGuard())->explainsWrite($statement));
    }

    #[TestWith(['EXPLAIN ANALYZE SELECT * FROM users'])]
    #[TestWith(['EXPLAIN ANALYZE TABLE users'])]
    public function testExplainsWriteIsFalseWhenExplainAnalyzeRunsAQuery(string $sql): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertFalse((new MySqlQueryGuard())->explainsWrite($statement));
        self::assertSame(QueryKind::READ, (new MySqlQueryGuard())->kindOf($statement));
    }

    #[TestWith(['EXPLAIN ANALYZE SELECT 1', true])]
    #[TestWith(['EXPLAIN ANALYZE FORMAT=TREE SELECT 1', true])]
    #[TestWith(['EXPLAIN FORMAT=JSON SELECT 1', false])]
    #[TestWith(['EXPLAIN SELECT 1', false])]
    public function testAnalyzesAnswersWhetherTheExplainNamesAnalyze(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $explain = $statement->tree()->find('explain_stmt')[0] ?? null;
        self::assertInstanceOf(Node::class, $explain);

        self::assertSame($expected, (new MySqlQueryGuard())->analyzes($explain));
    }

    #[TestWith(['SELECT 1', 'select_stmt'])]
    #[TestWith(['BEGIN', 'begin_stmt'])]
    #[TestWith(['SHOW TABLES', 'show_tables_stmt'])]
    #[TestWith(["LOAD DATA INFILE '/tmp/users.tsv' INTO TABLE users", 'load_stmt'])]
    #[TestWith(['TRUNCATE users', 'truncate_stmt'])]
    public function testRootReturnsTheStatementsOwnProduction(string $sql, string $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, MySqlQueryGuard::root($statement)?->name);
    }

    public function testSwitchesDatabaseAnswersWhetherTheStatementIsUseWhichRunsAsWritten(): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.0.44', null, 'a');
        $guard = new MySqlQueryGuard($analyzer);
        $use = $analyzer->analyze('USE `tenant b`');
        $set = $analyzer->analyze('SET NAMES utf8mb4');
        self::assertNotNull($use);
        self::assertNotNull($set);

        self::assertSame(QueryKind::READ, $guard->kindOf($use));
        self::assertTrue($guard->runsAsWritten($use));
        self::assertTrue($guard->switchesDatabase($use));
        self::assertNull($guard->kindOf($set));
        self::assertFalse($guard->switchesDatabase($set));
    }
}
