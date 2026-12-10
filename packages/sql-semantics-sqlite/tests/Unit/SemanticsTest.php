<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Platform\Sqlite\Contract\SemanticException;
use SqlSemantics\Platform\Sqlite\Semantics;

#[CoversClass(Semantics::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReturnsDefaultSqliteRelease(): void
    {
        $s = new Semantics();
        self::assertSame('sqlite', $s->profile()->grammar->database());
    }

    public function testContextBuildsCatalogFromDdlOperations(): void
    {
        $s = new Semantics();
        $users = $s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, score REAL)');
        $view = $s->analyze('CREATE VIEW active_users AS SELECT id, name FROM users', [$users]);
        $ctx = $s->context([$users, $view]);

        self::assertSame(TableResolutionKind::Declared, $ctx->catalog->resolve(new QualifiedName(null, 'users'))->kind);
        self::assertSame(TableResolutionKind::Declared, $ctx->catalog->resolve(new QualifiedName(null, 'active_users'))->kind);
    }

    public function testApplyEvolvesContextThroughCreateAlterDrop(): void
    {
        $s = new Semantics();
        $ctx = $s->context([]);
        $ctx = $s->apply($s->analyze('CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT)', $ctx), $ctx);
        $ctx = $s->apply($s->analyze('ALTER TABLE t ADD COLUMN b REAL', $ctx), $ctx);

        $op = $s->analyze('SELECT id, a, b FROM t', $ctx);
        self::assertCount(3, $op->fields());
        self::assertSame(TypeCategory::Float, $op->field('b')?->type->category);

        $ctx = $s->apply($s->analyze('DROP TABLE t', $ctx), $ctx);
        $inspected = $s->inspect('SELECT id FROM t', $ctx);
        self::assertTrue($inspected->overlay()->hasErrors());
        self::assertSame(DiagnosticCode::UnknownTable, $inspected->overlay()->diagnostics[0]->code);
    }

    public function testAnalyzeThrowsOnSemanticErrorAndResolvesValidQueries(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)')]);

        $op = $s->analyze('SELECT u.id, u.name, rowid FROM users AS u WHERE u.id = ?', $ctx);
        self::assertSame(StatementKind::Select, $op->overlay()->kind);
        self::assertCount(3, $op->fields());
        self::assertCount(1, $op->overlay()->parameters);
        self::assertSame(TableResolutionKind::Declared, $op->overlay()->tableReferences[0]->resolution);

        $this->expectException(SemanticException::class);
        $s->analyze('SELECT nope FROM users', $ctx);
    }

    public function testInspectReturnsDiagnosticsWithoutThrowing(): void
    {
        $s = new Semantics();
        $ctx = $s->context([
            $s->analyze('CREATE TABLE a (id INTEGER, x TEXT)'),
            $s->analyze('CREATE TABLE b (id INTEGER, y TEXT)'),
        ]);

        $op = $s->inspect('SELECT id FROM a JOIN b ON a.id = b.id', $ctx);
        self::assertTrue($op->overlay()->hasErrors());
        self::assertSame(DiagnosticCode::AmbiguousColumn, $op->overlay()->diagnostics[0]->code);
    }

    public function testAnalyzeAllProcessesScriptAgainstContext(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)')]);
        $ops = $s->analyzeAll("INSERT INTO t (id, v) VALUES (1, 'hi'); SELECT * FROM t;", $ctx);

        self::assertCount(2, $ops);
        self::assertSame(StatementKind::Insert, $ops[0]->overlay()->kind);
        self::assertSame(StatementKind::Select, $ops[1]->overlay()->kind);
        self::assertSame(['id', 'v'], array_map(static fn (Field $f): ?string => $f->name, $ops[1]->fields()));
    }

    public function testSplitBreaksScriptIntoIndividualStatements(): void
    {
        $s = new Semantics();
        self::assertSame(['SELECT 1;', ' SELECT 2;'], $s->split('SELECT 1; SELECT 2;'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerValidOracleQueries(): iterable
    {
        yield 'simple select' => ['SELECT id, name, age FROM users'];
        yield 'inner join with alias' => ['SELECT u.id, o.amount AS amt FROM users u INNER JOIN orders o ON u.id = o.user_id'];
        yield 'view star expansion' => ['SELECT * FROM user_totals ORDER BY user_id'];
        yield 'cte with column aliases' => ['WITH top_users(uid, uname) AS (SELECT id, name FROM users WHERE age > 10) SELECT uid, uname FROM top_users'];
        yield 'union all with cast' => ['SELECT id, name FROM users UNION ALL SELECT id, CAST(amount AS TEXT) FROM orders'];
        yield 'window function' => ['SELECT id, COUNT(*) OVER (PARTITION BY name) AS cnt FROM users'];
        yield 'insert returning' => ["INSERT INTO users (id, name, age) VALUES (3, 'Cara', 25) RETURNING id, name"];
        yield 'update returning' => ['UPDATE users SET age = age + 1 WHERE id = 1 RETURNING id, age'];
        yield 'delete returning' => ['DELETE FROM orders WHERE id = 10 RETURNING id'];
    }

    #[DataProvider('providerValidOracleQueries')]
    public function testAnalyzeMatchesRealSqliteEngine(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ddl1 = 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)';
        $ddl2 = 'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), amount REAL NOT NULL)';
        $ddl3 = 'CREATE VIEW user_totals AS SELECT u.id AS user_id, u.name, SUM(o.amount) AS total FROM users u LEFT JOIN orders o ON o.user_id = u.id GROUP BY u.id, u.name';
        $pdo->exec($ddl1);
        $pdo->exec($ddl2);
        $pdo->exec($ddl3);
        $pdo->exec("INSERT INTO users VALUES (1, 'Alice', 30), (2, 'Bob', NULL)");
        $pdo->exec('INSERT INTO orders VALUES (10, 1, 99.5)');

        $s = new Semantics();
        $u = $s->analyze($ddl1);
        $o = $s->analyze($ddl2, [$u]);
        $v = $s->analyze($ddl3, [$u, $o]);
        $ctx = $s->context([$u, $o, $v]);

        $op = $s->analyze($sql, $ctx);
        self::assertSame($sql, $op->toString());
        self::assertFalse($op->overlay()->hasErrors());
        self::assertSame([], array_filter($op->overlay()->tableReferences, static fn ($r): bool => $r->resolution === TableResolutionKind::Missing));
        self::assertSame([], array_filter($op->overlay()->columnReferences, static fn ($c): bool => $c->resolution === ColumnResolutionKind::Missing));

        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);
        $realNames = array_map(
            static function (int $i) use ($stmt): string {
                $meta = $stmt->getColumnMeta($i);
                self::assertIsArray($meta);

                return $meta['name'];
            },
            range(0, $stmt->columnCount() - 1),
        );
        $stmt->closeCursor();

        $modelNames = array_map(static fn (Field $f): ?string => $f->name, $op->fields());
        self::assertSame($realNames, $modelNames);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerInvalidOracleQueries(): iterable
    {
        yield 'unknown table' => ['SELECT id FROM nonexistent_table'];
        yield 'unknown column' => ['SELECT nope FROM users'];
        yield 'ambiguous column' => ['SELECT id FROM users JOIN orders ON users.id = orders.user_id'];
        yield 'unknown insert column' => ['INSERT INTO users (id, nope) VALUES (9, 1)'];
    }

    #[DataProvider('providerInvalidOracleQueries')]
    public function testInspectRejectsInvalidQueriesLikeSqlite(string $badSql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ddl1 = 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)';
        $ddl2 = 'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), amount REAL NOT NULL)';
        $pdo->exec($ddl1);
        $pdo->exec($ddl2);

        $sqliteFailed = false;
        try {
            $pdo->prepare($badSql);
        } catch (PDOException) {
            $sqliteFailed = true;
        }
        self::assertTrue($sqliteFailed);

        $s = new Semantics();
        $u = $s->analyze($ddl1);
        $o = $s->analyze($ddl2, [$u]);
        $inspected = $s->inspect($badSql, $s->context([$u, $o]));
        self::assertTrue($inspected->overlay()->hasErrors());
    }
}
