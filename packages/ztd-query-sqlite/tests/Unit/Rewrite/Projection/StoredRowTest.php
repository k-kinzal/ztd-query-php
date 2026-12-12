<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\StoredRow;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

#[CoversClass(StoredRow::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(Affinity::class)]
#[UsesClass(ColumnStorage::class)]
final class StoredRowTest extends TestCase
{
    public function testOfStoresEachWrittenColumnAsItsTableColumnDoes(): void
    {
        $relations = new ShadowRelations(['Items' => [
            'rows' => [],
            'columns' => ['id', 'qty', 'label', 'data'],
            'columnTypes' => [
                'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'),
                'qty' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'),
                'label' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT'),
            ],
            'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue],
        ]]);
        $select = new WriteSelect("SELECT ?1 AS \"id\", ?2 AS \"amount\", 7 AS \"label\", x'00' AS \"data\", 'k' AS \"key\"", ['"c" AS (SELECT 1)']);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, qty INTEGER, label TEXT, data)');
        $pdo->prepare("INSERT INTO items VALUES (?1, ?2, 7, x'00')")->execute(['5', '42.0']);
        $native = $pdo->query('SELECT id, typeof(id), qty, typeof(qty), label, typeof(label), hex(data) FROM items');
        self::assertNotFalse($native);

        $stored = (new StoredRow($relations))->of($select, 'items', ['id', 'amount', 'label', 'data', 'key'], ['id' => 'id', 'amount' => 'qty', 'label' => 'label', 'data' => 'data']);
        $shadow = $pdo->prepare("SELECT id, typeof(id), amount, typeof(amount), label, typeof(label), hex(data) FROM ({$stored->select})");
        $shadow->execute(['5', '42.0']);

        self::assertSame(['"c" AS (SELECT 1)'], $stored->ctes);
        self::assertStringEndsWith(' FROM (' . $select->select . ') AS "__ztd_stored"', $stored->select);
        self::assertStringContainsString('"__ztd_stored"."key" AS "key"', $stored->select);
        self::assertSame($native->fetchAll(PDO::FETCH_NUM), $shadow->fetchAll(PDO::FETCH_NUM));
    }

    public function testOfLeavesASelectThatWritesNothingConvertedAsItIs(): void
    {
        $relations = new ShadowRelations([
            'logs' => ['rows' => [], 'columns' => ['message'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT 1'],
        ]);
        $select = new WriteSelect('SELECT 1 AS "message"');
        $stored = new StoredRow($relations);

        self::assertSame($select, $stored->of($select, 'logs', ['message'], ['message' => 'message']));
        self::assertSame($select, $stored->of($select, 'logs', ['message'], []));
        self::assertSame($select, $stored->of($select, 'active', ['message'], ['message' => 'message']));
        self::assertSame($select, $stored->of($select, 'missing', ['message'], ['message' => 'message']));
    }

    public function testGeneratedComputesTheGeneratedColumnsOfAStrictTableOverTheStoredValues(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['a', 'g'],
            'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || '0')"],
        ]]);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);

        $select = (new StoredRow($relations))->generated(new WriteSelect('SELECT 1 AS "a", NULL AS "g"'), 't', ['a', 'g']);
        $shadow = $pdo->query("SELECT a, g, typeof(g) FROM ({$select->select})");
        self::assertNotFalse($shadow);

        self::assertSame([[1, 10, 'integer']], $shadow->fetchAll(PDO::FETCH_NUM));
    }

    public function testGeneratedFailsAWriteWhoseGeneratedValueAStrictColumnRefusesWhenSqliteDoes(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['a', 'g'],
            'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || 'x')"],
        ]]);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE t (a TEXT, g INT AS (a || 'x')) STRICT");
        $select = (new StoredRow($relations))->of(new WriteSelect('SELECT \'1\' AS "a", NULL AS "g"'), 't', ['a', 'g'], ['a' => 'a', 'g' => 'g']);
        $native = 'stored';
        $shadow = 'stored';
        try {
            $pdo->exec("INSERT INTO t (a) VALUES ('1')");
        } catch (PDOException $exception) {
            $native = $exception->errorInfo[2] ?? null;
        }
        try {
            $pdo->query($select->select);
        } catch (PDOException $exception) {
            $shadow = $exception->errorInfo[2] ?? null;
        }

        self::assertIsString($native);
        self::assertIsString($shadow);
        self::assertStringContainsString($native, $shadow);
        self::assertSame($native === 'stored', $shadow === 'stored');
    }

    public function testGeneratedLeavesTheGeneratedColumnsOfAStrictTableToBeComputedWhenReadWhereSqliteDoesNotCheckThem(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['a', 'g'],
            'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || 'x')"],
        ]]);
        $select = new WriteSelect('SELECT \'1\' AS "a", NULL AS "g"');

        self::assertSame($select, (new StoredRow($relations, new LinkedSqlite(false, null)))->generated($select, 't', ['a', 'g']));
    }

    public function testGeneratedLeavesTheGeneratedColumnsOfOtherTablesToBeComputedWhenRead(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['a', 'g'],
            'columnTypes' => ['g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')],
            'generatedExpressions' => ['g' => '(a * 2)'],
        ]]);
        $select = new WriteSelect('SELECT 1 AS "a", NULL AS "g"');

        self::assertSame($select, (new StoredRow($relations))->generated($select, 't', ['a', 'g']));
        self::assertSame($select, (new StoredRow($relations))->generated($select, 'missing', ['a', 'g']));
    }
}
