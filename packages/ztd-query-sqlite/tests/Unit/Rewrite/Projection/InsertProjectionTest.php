<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\InsertProjection;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

#[CoversClass(InsertProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class InsertProjectionTest extends TestCase
{
    public function testOfMapsEachValueToTheColumnItIsListedFor(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name', 'note'], 'columnTypes' => [], 'columnDefaults' => ['note' => "'none'"]]]);
        $sql = "INSERT INTO users (NAME, id) VALUES ('a', 1), (?, ?)";
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->of($insert, SourceText::of($statement), $sql);

        self::assertSame("SELECT 1 AS \"id\", 'a' AS \"name\", 'none' AS \"note\" UNION ALL SELECT ?2 AS \"id\", ?1 AS \"name\", 'none' AS \"note\"", $select->select);
    }

    public function testOfRejectsATableWithoutKnownColumns(): void
    {
        $sql = 'INSERT INTO logs VALUES (1)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $this->expectException(UnsupportedSqlException::class);

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator()))->of($insert, SourceText::of($statement), $sql);
    }

    public function testProvidedRejectsARowWithMoreValuesThanColumns(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1, 2)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());

        $this->expectException(InvalidStatementException::class);

        $projection->provided($insert->valueRows[0]->valueSpans, ['id'], SourceText::of($statement), 'users', $sql);
    }

    public function testRowFillsTheColumnsNotProvided(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => [], 'columnDefaults' => ['name' => "'x'"]]]);
        $projection = new InsertProjection($relations, new ShadowIdentityAllocator());

        self::assertSame('SELECT 5 AS "id", \'x\' AS "name"', $projection->row(['id' => '5'], 'users', ['id', 'name'], ['id']));
    }

    public function testFromQueryReadsTheQueryAsASourceCte(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => []]]);
        $sql = 'INSERT INTO users (name) SELECT label FROM tags';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id', 'name'], ['name'], $sql);

        self::assertSame('SELECT NULL AS "id", "__ztd_insert_0" AS "name" FROM "__ztd_insert_source"', $select->select);
        self::assertSame(['"__ztd_insert_source" ("__ztd_insert_0") AS (SELECT label FROM tags)'], $select->ctes);
    }

    public function testFromQueryRejectsAnInsertWithoutAQuery(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $this->expectException(UnsupportedSqlException::class);

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);
    }

    public function testDeclaredNamesNamesListedColumnsAsTheTableDeclaresThem(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());

        self::assertSame(['Name', 'id', 'extra'], $projection->declaredNames(['NAME', 'ID', 'extra'], ['id', 'Name']));
    }

    public function testRowGivesAnIntegerPrimaryKeyListedAsNullTheNextRowid(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [['id' => 4, 'name' => 'a']], 'columns' => ['id', 'name'], 'columnTypes' => [], 'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue]]]);
        $projection = new InsertProjection($relations, new ShadowIdentityAllocator());

        self::assertSame('SELECT COALESCE((NULL), 6) AS "id", \'b\' AS "name"', $projection->row(['id' => 'NULL', 'name' => "'b'"], 'users', ['id', 'name'], ['id', 'name'], 1));
    }

    public function testFromQueryGivesAnIntegerPrimaryKeySelectedAsNullTheNextRowid(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [['id' => 4]], 'columns' => ['id'], 'columnTypes' => [], 'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue]]]);
        $sql = 'INSERT INTO users (id) SELECT NULL';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);

        self::assertSame('SELECT COALESCE("__ztd_insert_0", 5 + ROW_NUMBER() OVER () - 1) AS "id" FROM "__ztd_insert_source"', $select->select);
    }

    public function testRowidsKeepsTheListedIntegerPrimaryKeys(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());
        $strategies = ['id' => IdentityGenerationStrategy::MaxValue, 'seq' => IdentityGenerationStrategy::Sequence];

        self::assertSame(['id' => IdentityGenerationStrategy::MaxValue], $projection->rowids($strategies, ['id', 'seq', 'name']));
        self::assertSame([], $projection->rowids($strategies, ['name']));
    }
}
