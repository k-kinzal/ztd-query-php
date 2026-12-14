<?php

declare(strict_types=1);

namespace Tests\Unit;

use Fuzz\Target\RoundTripTarget;
use Fuzz\Target\SchemaTarget;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\AnalysisException;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\SemanticException;
use SqlSemantics\Platform\Sqlite\Contract\Splitter;
use SqlSemantics\Platform\Sqlite\Lowering\Analyzer;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CompoundOrderBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\BindingVerifier;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\ProductionLedger;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeCategory;

#[CoversClass(Semantics::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(SemanticException::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CompoundOrderBinder::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(TableBodyChecker::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Statement::class)]
#[UsesClass(Splitter::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReturnsDefaultSqliteRelease(): void
    {
        $s = new Semantics();
        self::assertSame('sqlite', $s->profile()->grammar->database());
    }

    public function testContextBuildsCatalogFromDdlStatements(): void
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
        self::assertTrue($inspected->hasErrors());
        self::assertSame(DiagnosticCode::UnknownTable, $inspected->diagnostics()[0]->code);
    }

    public function testAnalyzeThrowsOnSemanticErrorAndResolvesValidQueries(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)')]);

        $op = $s->analyze('SELECT u.id, u.name, rowid FROM users AS u WHERE u.id = ?', $ctx);
        self::assertSame(StatementKind::Select, $op->kind());
        self::assertCount(3, $op->fields());
        self::assertCount(1, $op->parameters());
        self::assertSame(TableResolutionKind::Declared, $op->tableReferences()[0]->resolution);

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
        self::assertTrue($op->hasErrors());
        self::assertSame(DiagnosticCode::AmbiguousColumn, $op->diagnostics()[0]->code);
    }

    public function testAnalyzeAllProcessesScriptAgainstContext(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)')]);
        $ops = $s->analyzeAll("INSERT INTO t (id, v) VALUES (1, 'hi'); SELECT * FROM t;", $ctx);

        self::assertCount(2, $ops);
        self::assertSame(StatementKind::Insert, $ops[0]->kind());
        self::assertSame(StatementKind::Select, $ops[1]->kind());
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
        yield 'qualified order by and limit' => ['SELECT u.id FROM users u WHERE u.age > 1 ORDER BY u.age DESC, u.id LIMIT 1'];
        yield 'derived table with union' => ['SELECT d.id FROM (SELECT id FROM users UNION SELECT user_id FROM orders ORDER BY 1) AS d'];
        yield 'compound order by resolved through the first branch' => ['SELECT u.id FROM users u UNION SELECT id FROM orders ORDER BY u.id'];
        yield 'compound order by alias and collation' => ['SELECT name AS label FROM users UNION SELECT CAST(amount AS TEXT) FROM orders ORDER BY label COLLATE NOCASE DESC'];
        yield 'inner join with alias' => ['SELECT u.id, o.amount AS amt FROM users u INNER JOIN orders o ON u.id = o.user_id'];
        yield 'view star expansion' => ['SELECT * FROM user_totals ORDER BY user_id'];
        yield 'cte with column aliases' => ['WITH top_users(uid, uname) AS (SELECT id, name FROM users WHERE age > 10) SELECT uid, uname FROM top_users'];
        yield 'cte forward reference' => ['WITH a AS (SELECT id, name FROM b), b AS (SELECT id, name FROM users) SELECT id, name FROM a'];
        yield 'using join coalescing' => ['SELECT id, name, amount FROM users JOIN orders USING (id)'];
        yield 'using join star expansion' => ['SELECT * FROM users JOIN orders USING (id)'];
        yield 'natural join star expansion' => ['SELECT * FROM users NATURAL JOIN orders'];
        yield 'union all with cast' => ['SELECT id, name FROM users UNION ALL SELECT id, CAST(amount AS TEXT) FROM orders'];
        yield 'window function' => ['SELECT id, COUNT(*) OVER (PARTITION BY name) AS cnt FROM users'];
        yield 'insert returning' => ["INSERT INTO users (id, name, age) VALUES (3, 'Cara', 25) RETURNING id, name"];
        yield 'upsert without conflict target' => ["INSERT INTO users (id, name, age) VALUES (1, 'Alice', 31) ON CONFLICT DO UPDATE SET age = excluded.age WHERE excluded.id > 0 RETURNING id, age"];
        yield 'update with shadowing cte' => ["WITH users AS (SELECT 1 AS id, 'x' AS name, 10 AS age) UPDATE users SET age = 99 WHERE id = 1 RETURNING id, age"];
        yield 'update returning' => ['UPDATE users SET age = age + 1 WHERE id = 1 RETURNING id, age'];
        yield 'delete returning' => ['DELETE FROM orders WHERE id = 10 RETURNING id'];
        yield 'select generated column' => ['SELECT id, doubled FROM gen_items'];
        yield 'schema-qualified columns of a table and its alias' => ['SELECT main.users.id, MAIN.u.age FROM users, users u'];
        yield 'boolean literals' => ['SELECT TRUE, FALSE FROM users'];
        yield 'unresolved double-quoted identifier read as a string' => ['SELECT "nosuch" AS label, id FROM users'];
        yield 'double-quoted string in VALUES' => ['VALUES ("x")'];
        yield 'double-quoted string in inserted values' => ['INSERT INTO users (id, name) VALUES (3, "Cara") RETURNING id, name'];
        yield 'double-quoted string in an assignment' => ['UPDATE users SET name = "Bea" WHERE id = 2 RETURNING name'];
        yield 'upsert reading the target table unqualified' => ["INSERT INTO users (id, name, age) VALUES (1, 'A', 1) ON CONFLICT (id) DO UPDATE SET name = excluded.name || name WHERE name <> (SELECT 'x' FROM orders WHERE amount > age) RETURNING id"];
        yield 'update from returning only the target columns' => ['UPDATE users AS u SET age = 1 FROM orders o WHERE o.user_id = u.id RETURNING *'];
        yield 'update from returning a target column the from table also has' => ['UPDATE users AS u SET age = 1 FROM orders o WHERE o.user_id = u.id RETURNING id'];
        yield 'schema table' => ['SELECT * FROM sqlite_schema'];
        yield 'legacy schema table name in another case' => ['SELECT name, tbl_name FROM SQLITE_MASTER'];
        yield 'schema table of main' => ['SELECT type, rootpage, sql FROM main.sqlite_schema'];
        yield 'temp schema table' => ['SELECT * FROM sqlite_temp_schema'];
        yield 'legacy temp schema table name' => ['SELECT name FROM sqlite_temp_master'];
        yield 'schema table of temp under the main name' => ['SELECT name FROM temp.sqlite_master'];
    }

    #[DataProvider('providerValidOracleQueries')]
    public function testAnalyzeMatchesRealSqliteEngine(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ddl1 = 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)';
        $ddl2 = 'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), amount REAL NOT NULL)';
        $ddl3 = 'CREATE VIEW user_totals AS SELECT u.id AS user_id, u.name, SUM(o.amount) AS total FROM users u LEFT JOIN orders o ON o.user_id = u.id GROUP BY u.id, u.name';
        $ddl4 = 'CREATE TABLE gen_items (id INTEGER PRIMARY KEY, base INTEGER NOT NULL, doubled INTEGER GENERATED ALWAYS AS (base * 2) STORED)';
        $pdo->exec($ddl1);
        $pdo->exec($ddl2);
        $pdo->exec($ddl3);
        $pdo->exec($ddl4);
        $pdo->exec("INSERT INTO users VALUES (1, 'Alice', 30), (2, 'Bob', NULL)");
        $pdo->exec('INSERT INTO orders VALUES (10, 1, 99.5)');
        $pdo->exec('INSERT INTO gen_items (id, base) VALUES (1, 5)');

        $s = new Semantics();
        $u = $s->analyze($ddl1);
        $o = $s->analyze($ddl2, [$u]);
        $v = $s->analyze($ddl3, [$u, $o]);
        $g = $s->analyze($ddl4);
        $ctx = $s->context([$u, $o, $v, $g]);

        $op = $s->analyze($sql, $ctx);
        self::assertSame($sql, $op->toString());
        self::assertFalse($op->hasErrors());
        self::assertSame([], array_filter($op->tableReferences(), static fn ($r): bool => $r->resolution === TableResolutionKind::Missing));
        self::assertSame([], array_filter($op->columnReferences(), static fn ($c): bool => $c->resolution === ColumnResolutionKind::Missing));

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
        yield 'compound order by a column outside the result' => ['SELECT id FROM users UNION SELECT id FROM orders ORDER BY amount'];
        yield 'compound order by an out-of-range column number' => ['SELECT id FROM users UNION SELECT id FROM orders ORDER BY 2'];
        yield 'unknown column' => ['SELECT nope FROM users'];
        yield 'ambiguous column' => ['SELECT id FROM users JOIN orders ON users.id = orders.user_id'];
        yield 'unknown insert column' => ['INSERT INTO users (id, nope) VALUES (9, 1)'];
        yield 'generated column update' => ['UPDATE gen_items SET doubled = 20 WHERE id = 1'];
        yield 'generated column insert' => ['INSERT INTO gen_items (id, base, doubled) VALUES (2, 3, 6)'];
        yield 'non-lateral sibling derived table' => ['SELECT * FROM users u, (SELECT u.id) d'];
        yield 'column of a table in another schema' => ['SELECT temp.users.id FROM users'];
        yield 'schema-qualified cte column' => ['WITH c AS (SELECT 1 AS a) SELECT main.c.a FROM c'];
        yield 'duplicate column in create table' => ['CREATE TABLE bad (id INT, ID INT)'];
        yield 'duplicate cte name the statement never reads' => ['WITH c AS (SELECT 1), c AS (SELECT 2) SELECT 3'];
        yield 'duplicate cte name before an unread cte' => ['WITH c AS (SELECT 1), d AS (SELECT 2), c AS (SELECT 3) SELECT 1'];
        yield 'unknown double-quoted update target' => ['UPDATE users SET "nope" = 1'];
        yield 'unknown double-quoted insert column' => ['INSERT INTO users ("nope") VALUES (1)'];
        yield 'unknown double-quoted qualified column' => ['SELECT users."nope" FROM users'];
        yield 'update from returning a column of the from table' => ['UPDATE users AS u SET age = 1 FROM orders o RETURNING o.amount'];
        yield 'unknown column of the schema table' => ['SELECT nosuch FROM sqlite_master'];
        yield 'temp schema table in main' => ['SELECT * FROM main.sqlite_temp_master'];
        yield 'column in an attached file name expression' => ['ATTACH aux || id AS x'];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerStatementsSqlitePrepares(): array
    {
        return [
            'attach naming the file and schema bare' => ['ATTACH aux AS x'],
            'attach naming them quoted' => ['ATTACH DATABASE "aux" AS [x] KEY secret'],
            'attach naming the file in parentheses' => ['ATTACH (aux) AS x'],
            'detach' => ['DETACH aux'],
            'detach database' => ['DETACH DATABASE "aux"'],
        ];
    }

    #[DataProvider('providerStatementsSqlitePrepares')]
    public function testInspectAcceptsWhatSqlitePreparesInACompleteContext(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->prepare($sql);

        $s = new Semantics();

        self::assertSame([], $s->inspect($sql, $s->context([]))->diagnostics());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerColumnsOfAScopeWithoutTables(): array
    {
        return [
            'select without from' => ['SELECT id'],
            'values' => ['VALUES (id)'],
            'where without from' => ['SELECT 1 WHERE id = 1'],
            'inserted values' => ['INSERT INTO t VALUES (id)'],
        ];
    }

    #[DataProvider('providerColumnsOfAScopeWithoutTables')]
    public function testInspectReportsAColumnOfAScopeWithoutTablesWhateverTheContext(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER)');
        $sqliteFailed = false;
        try {
            $pdo->prepare($sql);
        } catch (PDOException) {
            $sqliteFailed = true;
        }
        self::assertTrue($sqliteFailed);

        $codes = array_map(static fn ($d): DiagnosticCode => $d->code, (new Semantics())->inspect($sql)->diagnostics());

        self::assertSame([DiagnosticCode::UnknownColumn], $codes);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function providerAlterations(): array
    {
        $create = [
            'CREATE TABLE parent (id INTEGER PRIMARY KEY, code TEXT, UNIQUE (code, id))',
            "CREATE TABLE child (pid INTEGER REFERENCES parent(id), c TEXT, d INT CHECK (d > 0), FOREIGN KEY (c, pid) REFERENCES parent(code, id), CHECK (c <> ''))",
            'CREATE TABLE node (id INTEGER PRIMARY KEY, up INTEGER REFERENCES node(id))',
        ];

        return [
            'rename a referenced column' => [[...$create, 'ALTER TABLE parent RENAME COLUMN id TO pk']],
            'rename a referencing column' => [[...$create, 'ALTER TABLE child RENAME COLUMN pid TO parent_id']],
            'rename a column a table references in itself' => [[...$create, 'ALTER TABLE node RENAME COLUMN id TO node_id']],
            'rename a referenced table' => [[...$create, 'ALTER TABLE parent RENAME TO mother']],
            'rename a table that references itself' => [[...$create, 'ALTER TABLE node RENAME TO tree']],
            'drop a column with its own check' => [[...$create, 'ALTER TABLE child DROP COLUMN d']],
            'add a column with constraints' => [[...$create, 'ALTER TABLE child ADD COLUMN e INT REFERENCES parent(id) CHECK (e > 1)']],
        ];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerAlterations')]
    public function testApplyKeepsTheConstraintsSqliteKeeps(array $statements): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $s = new Semantics();
        $context = array_reduce(
            $statements,
            static function ($context, string $sql) use ($pdo, $s) {
                $pdo->exec($sql);

                return $s->apply($s->inspect($sql, $context), $context);
            },
            $s->context([]),
        );
        $sorted = static function (array $items): array {
            $items = array_map(static fn ($item): string => (string) json_encode($item), $items);
            sort($items);

            return $items;
        };
        $constraints = static fn (?TableDeclaration $t): array => $t === null ? [] : [
            'primary key' => $t->primaryKey,
            'unique' => $sorted(array_map(static fn ($u): array => $u->columns, $t->uniqueConstraints)),
            'foreign keys' => $sorted(array_map(static fn ($f): array => [$f->columns, $f->referencedTable->name, $f->referencedColumns], $t->foreignKeys)),
            'checks' => $sorted(array_map(static fn ($c): string => $c->expression, $t->checkConstraints)),
        ];
        $stored = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertNotFalse($stored);
        /** @var array<string, string> $tables */
        $tables = $stored->fetchAll(PDO::FETCH_KEY_PAIR);

        $expected = array_map(static fn (string $sql): array => $constraints($s->inspect($sql)->schemaEffects()[0]->declaration), $tables);
        $actual = array_map(
            static fn (string $name): array => $constraints($context->catalog->resolve(new QualifiedName(null, $name))->declaration),
            array_combine(array_keys($tables), array_keys($tables)),
        );

        self::assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerLongStatements(): array
    {
        return [
            'rows of inserted values' => ['INSERT INTO t (a, b) VALUES ' . implode(', ', array_fill(0, 3000, "(1, 'x')"))],
            'rows of a values query' => ['VALUES ' . implode(', ', array_fill(0, 3000, '(1)'))],
            'in list' => ['SELECT a FROM t WHERE a IN (' . implode(', ', range(1, 3000)) . ')'],
            'result columns' => ['SELECT ' . implode(', ', array_fill(0, 2000, 'a')) . ' FROM t'],
            'ordering terms' => ['SELECT a FROM t ORDER BY ' . implode(', ', array_fill(0, 1000, 'a'))],
            'compound terms' => [implode(' UNION ALL ', array_fill(0, 500, 'SELECT 1'))],
            'case branches' => ['SELECT CASE a ' . str_repeat('WHEN 1 THEN 2 ', 1000) . 'END FROM t'],
            'assignments' => ['UPDATE t SET ' . implode(', ', array_fill(0, 1000, 'a = 1'))],
            'common table expressions' => ['WITH ' . implode(', ', array_map(static fn (int $i): string => "c{$i} AS (SELECT 1)", range(1, 600))) . ' SELECT 1'],
            'columns of a table' => ['CREATE TABLE w (' . implode(', ', array_map(static fn (int $i): string => "c{$i} INT", range(1, 2000))) . ')'],
            'disjunction' => ['SELECT a FROM t WHERE ' . implode(' OR ', array_fill(0, 999, 'a = 1'))],
            'concatenation' => ['SELECT ' . implode(' || ', array_fill(0, 999, "'x'"))],
        ];
    }

    #[DataProvider('providerLongStatements')]
    public function testInspectAnalyzesAsLongAStatementAsSqlitePrepares(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (a INTEGER, b TEXT)');
        $pdo->prepare($sql);
        $s = new Semantics();

        $statement = $s->inspect($sql, [$s->analyze('CREATE TABLE t (a INTEGER, b TEXT)')]);

        self::assertSame([], $statement->diagnostics());
        self::assertSame($sql, $statement->toString());
    }

    public function testInspectLeavesAColumnOfAnOuterUndeclaredTableOpen(): void
    {
        $statement = (new Semantics())->inspect('SELECT (SELECT id) FROM t');

        self::assertSame([], $statement->diagnostics());
        self::assertSame(ColumnResolutionKind::Undeclared, $statement->columnReferences()[0]->resolution);
    }

    #[DataProvider('providerInvalidOracleQueries')]
    public function testInspectRejectsInvalidQueriesLikeSqlite(string $badSql): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ddl1 = 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)';
        $ddl2 = 'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), amount REAL NOT NULL)';
        $ddl3 = 'CREATE TABLE gen_items (id INTEGER PRIMARY KEY, base INTEGER NOT NULL, doubled INTEGER GENERATED ALWAYS AS (base * 2) STORED)';
        $pdo->exec($ddl1);
        $pdo->exec($ddl2);
        $pdo->exec($ddl3);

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
        $g = $s->analyze($ddl3);
        $inspected = $s->inspect($badSql, $s->context([$u, $o, $g]));
        self::assertTrue($inspected->hasErrors());
    }

    public function testRewritesCteShadowingAndDmlWithoutTouchingCst(): void
    {
        $s = new Semantics();
        $ddl = 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER DEFAULT 0)';
        $ctx = $s->context([$s->analyze($ddl)]);
        $shadowCte = "users(id, name, age) AS (SELECT 1, 'Alice', 30 UNION ALL SELECT 2, 'Bob', 40)";

        $selectSql = 'WITH seniors AS (SELECT id, name FROM users WHERE age >= 35) SELECT id, name FROM seniors';
        $selectStmt = $s->analyze($selectSql, $ctx);
        $withClause = $selectStmt->withClauses()[0];
        $mergedSelect = substr_replace($selectStmt->toString(), $shadowCte . ', ', $withClause->ctes[0]->span->start, 0);

        $updateSql = "UPDATE users SET age = age + 5, name = 'Alice M.' WHERE id = 1 RETURNING id, name, age";
        $updateStmt = $s->analyze($updateSql, $ctx);
        $updateClause = $updateStmt->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $updateClause);
        self::assertNotNull($updateClause->whereSpan);
        self::assertNotNull($updateClause->returningSpan);
        $assignMap = array_combine(
            array_map(static fn ($a): string => $a->column, $updateClause->assignments),
            array_map(static fn ($a): string => trim($a->valueSpan->slice($updateSql)), $updateClause->assignments),
        );
        $rewrittenUpdate = 'WITH ' . $shadowCte
            . ' SELECT id, ' . $assignMap['name'] . ' AS name, ' . $assignMap['age'] . ' AS age'
            . ' FROM ' . $updateClause->targets[0]->name->name
            . ' WHERE ' . trim($updateClause->whereSpan->slice($updateSql));

        $insertSql = "INSERT INTO users (id, name, age) VALUES (3, 'Cara', 25) ON CONFLICT (id) DO UPDATE SET age = excluded.age RETURNING id, name, age";
        $insertStmt = $s->analyze($insertSql, $ctx);
        $insertClause = $insertStmt->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insertClause);
        self::assertSame(InsertSourceKind::Values, $insertClause->sourceKind);
        self::assertSame(UpsertAction::DoUpdate, $insertClause->upsert?->action);
        self::assertSame(['id'], $insertClause->upsert->conflictColumns);
        $rowValues = array_map(
            static fn ($sp): string => trim($sp->slice($insertSql)),
            $insertClause->valueRows[0]->valueSpans,
        );
        $rewrittenInsert = 'SELECT ' . implode(', ', array_map(
            static fn (string $v, string $c): string => $v . ' AS ' . $c,
            $rowValues,
            $insertClause->targetColumns,
        ));

        $deleteSql = 'DELETE FROM users WHERE id = 2 RETURNING id';
        $deleteStmt = $s->analyze($deleteSql, $ctx);
        $deleteClause = $deleteStmt->writeClauses()[0];
        self::assertInstanceOf(DeleteClause::class, $deleteClause);
        self::assertNotNull($deleteClause->whereSpan);
        self::assertNotNull($deleteClause->returningSpan);
        $rewrittenDelete = 'WITH ' . $shadowCte
            . ' SELECT ' . trim($deleteClause->returningSpan->slice($deleteSql))
            . ' FROM ' . $deleteClause->targets[0]->name->name
            . ' WHERE ' . trim($deleteClause->whereSpan->slice($deleteSql));

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $q1 = $pdo->query($mergedSelect);
        self::assertNotFalse($q1);
        self::assertSame([['id' => 2, 'name' => 'Bob']], $q1->fetchAll(PDO::FETCH_ASSOC));
        $q2 = $pdo->query($rewrittenUpdate);
        self::assertNotFalse($q2);
        self::assertSame([['id' => 1, 'name' => 'Alice M.', 'age' => 35]], $q2->fetchAll(PDO::FETCH_ASSOC));
        $q3 = $pdo->query($rewrittenInsert);
        self::assertNotFalse($q3);
        self::assertSame([['id' => 3, 'name' => 'Cara', 'age' => 25]], $q3->fetchAll(PDO::FETCH_ASSOC));
        $q4 = $pdo->query($rewrittenDelete);
        self::assertNotFalse($q4);
        self::assertSame([['id' => 2]], $q4->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testExposesRichSchemaConstraintsAndTypesWithoutTouchingCst(): void
    {
        $s = new Semantics();
        $parent = $s->analyze('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, email VARCHAR(120) NOT NULL UNIQUE)');
        $childSql = 'CREATE TABLE invoices ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE ON UPDATE RESTRICT, '
            . 'amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00, '
            . 'tax DECIMAL(10, 2) GENERATED ALWAYS AS (amount * 0.1) STORED, '
            . 'CONSTRAINT chk_amount CHECK (amount >= 0)'
            . ')';
        $child = $s->analyze($childSql, [$parent]);
        $ctx = $s->context([$parent, $child]);
        $idxStmt = $s->analyze('CREATE UNIQUE INDEX uq_inv_acc ON invoices (account_id, amount) WHERE amount > 0', $ctx);
        $viewStmt = $s->analyze('CREATE VIEW open_invoices AS SELECT id, amount FROM invoices WHERE amount > 0', $ctx);

        $table = $child->declarations()[0];
        self::assertSame(['id'], $table->primaryKey);
        self::assertTrue($table->findColumns('id')[0]->autoIncrement);
        self::assertSame(10, $table->findColumns('amount')[0]->type->precision);
        self::assertSame(2, $table->findColumns('amount')[0]->type->scale);
        self::assertSame('0.00', $table->findColumns('amount')[0]->defaultExpression);
        self::assertTrue($table->findColumns('tax')[0]->generated);
        self::assertSame('amount * 0.1', $table->findColumns('tax')[0]->generatedExpression);
        self::assertSame(GeneratedStorage::Stored, $table->findColumns('tax')[0]->generatedStorage);
        self::assertCount(1, $table->foreignKeys);
        self::assertSame('accounts', $table->foreignKeys[0]->referencedTable->name);
        self::assertSame(ReferentialAction::Cascade, $table->foreignKeys[0]->onDelete);
        self::assertSame(ReferentialAction::Restrict, $table->foreignKeys[0]->onUpdate);
        self::assertCount(1, $table->checkConstraints);
        self::assertSame('chk_amount', $table->checkConstraints[0]->name);
        self::assertSame('amount >= 0', $table->checkConstraints[0]->expression);

        $index = $idxStmt->schemaEffects()[0]->index;
        self::assertNotNull($index);
        self::assertTrue($index->unique);
        self::assertSame(['account_id', 'amount'], $index->columns);
        self::assertNotNull($index->whereSpan);
        self::assertSame('amount > 0', trim($index->whereSpan->slice($idxStmt->toString())));

        $view = $viewStmt->declarations()[0];
        self::assertNotNull($view->querySpan);
        self::assertSame('SELECT id, amount FROM invoices WHERE amount > 0', trim($view->querySpan->slice($viewStmt->toString())));
    }

    public function testExposesScopeHierarchyAndParametersWithoutTouchingCst(): void
    {
        $s = new Semantics();
        $ctx = $s->context([
            $s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, org_id INTEGER)'),
            $s->analyze('CREATE TABLE orgs (id INTEGER PRIMARY KEY, active INTEGER)'),
        ]);
        $sql = 'WITH active_orgs AS (SELECT id FROM orgs WHERE active = ?) '
            . 'SELECT d.id FROM (SELECT id, org_id FROM users) AS d '
            . 'WHERE EXISTS (SELECT 1 FROM active_orgs WHERE active_orgs.id = d.org_id)';
        $stmt = $s->analyze($sql, $ctx);

        $kinds = array_map(static fn ($sc): QueryScopeKind => $sc->kind, $stmt->scopes());
        self::assertSame([
            QueryScopeKind::Root,
            QueryScopeKind::CommonTable,
            QueryScopeKind::DerivedTable,
            QueryScopeKind::Subquery,
        ], $kinds);
        self::assertSame(1, $stmt->scopes()[0]->id);
        self::assertSame(1, $stmt->scopes()[1]->parentId);
        self::assertSame('active_orgs', $stmt->scopes()[1]->label);
        self::assertSame(1, $stmt->scopes()[2]->parentId);
        self::assertSame('d', $stmt->scopes()[2]->label);
        self::assertSame(1, $stmt->scopes()[3]->parentId);
        self::assertCount(1, $stmt->parameters());
        self::assertSame(1, $stmt->parameters()[0]->position);
        self::assertSame(['orgs', 'users'], array_map(
            static fn ($r): string => $r->name->name,
            $stmt->externalTableReferences(),
        ));
    }

    public function testCoalescesUsingAndNaturalJoinColumns(): void
    {
        $s = new Semantics();
        $ctx = $s->context([
            $s->analyze('CREATE TABLE a (x INT, id INT NOT NULL, y TEXT)'),
            $s->analyze('CREATE TABLE b (z INT, id INT NOT NULL, w TEXT)'),
        ]);
        $usingStar = $s->analyze('SELECT * FROM a JOIN b USING (id)', $ctx);
        $usingCol = $s->analyze('SELECT id FROM a JOIN b USING (id)', $ctx);
        $naturalStar = $s->analyze('SELECT * FROM a NATURAL JOIN b', $ctx);
        $naturalCol = $s->analyze('SELECT id FROM a NATURAL JOIN b', $ctx);

        self::assertFalse($usingStar->hasErrors());
        self::assertSame(['x', 'id', 'y', 'z', 'w'], array_map(static fn ($f): ?string => $f->name, $usingStar->fields()));
        self::assertFalse($usingCol->hasErrors());
        self::assertFalse($naturalStar->hasErrors());
        self::assertSame(['x', 'id', 'y', 'z', 'w'], array_map(static fn ($f): ?string => $f->name, $naturalStar->fields()));
        self::assertFalse($naturalCol->hasErrors());
    }

    public function testDetectsGeneratedColumnWritesAndIsolatesNonLateralDerivedTables(): void
    {
        $s = new Semantics();
        $ctx = $s->context([
            $s->analyze('CREATE TABLE users (id INT, name TEXT, full_name TEXT GENERATED ALWAYS AS (name) STORED)'),
        ]);
        $genUpdate = $s->inspect("UPDATE users SET full_name = 'x'", $ctx);
        $genInsert = $s->inspect("INSERT INTO users (id, full_name) VALUES (1, 'x')", $ctx);
        $siblingRef = $s->inspect('SELECT * FROM users u, (SELECT u.id) d', $ctx);

        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $genUpdate->diagnostics()[0]->code);
        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $genInsert->diagnostics()[0]->code);
        self::assertTrue($siblingRef->hasErrors());
    }

    public function testResolvesCteWriteTargetToBaseTableAndAllowsForwardCteAndOmittedUpsertTarget(): void
    {
        $s = new Semantics();
        $ctx = $s->context([
            $s->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)'),
        ]);
        $cteWrite = $s->analyze("WITH users AS (SELECT 1 AS id) UPDATE users SET name = 'a' WHERE id = 1", $ctx);
        $fwdCte = $s->analyze('WITH a AS (SELECT * FROM b), b AS (SELECT 1 AS v) SELECT * FROM a', $ctx);
        $omittedUpsert = $s->analyze("INSERT INTO users (id, name) VALUES (1, 'a') ON CONFLICT DO UPDATE SET name = excluded.name WHERE excluded.id > 0", $ctx);

        self::assertFalse($cteWrite->hasErrors());
        self::assertSame(TableResolutionKind::Declared, $cteWrite->writeTargets()[0]->table->resolution);
        self::assertFalse($fwdCte->hasErrors());
        self::assertSame(['v'], array_map(static fn ($f): ?string => $f->name, $fwdCte->fields()));
        self::assertFalse($omittedUpsert->hasErrors());
    }

    public function testProfileAcceptsVersionWithOrWithoutTagPrefix(): void
    {
        self::assertSame('sqlite-3.47.2', (new Semantics('3.47.2'))->profile()->grammar->value);
        self::assertSame('sqlite-3.47.2', (new Semantics('sqlite-3.47.2'))->profile()->grammar->value);
    }

    public function testReadsBareTrueAndFalseAsLiteralsWhenNoDeclaredColumnHasTheirName(): void
    {
        $semantics = new Semantics();

        $open = $semantics->analyze('SELECT TRUE, FALSE, "true" FROM unknown_tbl');
        $declared = $semantics->analyze('CREATE TABLE flags ("true" INT)');
        $column = $semantics->analyze('SELECT TRUE FROM flags', [$declared]);

        self::assertSame(['true'], array_map(static fn ($c): string => $c->name, $open->columnReferences()));
        self::assertSame([ColumnResolutionKind::Declared], array_map(static fn ($c): ColumnResolutionKind => $c->resolution, $column->columnReferences()));
    }

    public function testDowngradesDiagnosticsOfCtesTheStatementNeverReads(): void
    {
        $semantics = new Semantics();
        $sql = 'WITH a AS (SELECT nosuch FROM nosuch), b AS (SELECT * FROM a) SELECT 1';

        $unread = $semantics->analyze($sql, $semantics->context([]));
        $read = $semantics->inspect('WITH a AS (SELECT nosuch FROM nosuch), b AS (SELECT * FROM a) SELECT * FROM b', $semantics->context([]));

        self::assertSame([DiagnosticSeverity::Warning], array_map(static fn ($d): DiagnosticSeverity => $d->severity, $unread->diagnostics()));
        self::assertSame([DiagnosticSeverity::Error], array_map(static fn ($d): DiagnosticSeverity => $d->severity, $read->diagnostics()));
        self::assertSame(['a AS (SELECT nosuch FROM nosuch)', 'b AS (SELECT * FROM a)'], array_map(static fn ($c): string => $c->span->slice($sql), $unread->ctes()));
    }

    public function testInspectRecordsDeclaredTypesAsSqliteDoes(): void
    {
        $columns = (new Semantics())->inspect('CREATE TABLE t (a VARCHAR(255), b decimal  ( 10 ,2 ), c "my type", d INTEGER)')->declarations()[0]->columns;

        self::assertSame(
            ['VARCHAR(255)', 'decimal  ( 10 ,2 )', 'my type', 'INTEGER'],
            array_map(static fn ($column): ?string => $column->type->declaredType, $columns),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerZeroLengthNames(): array
    {
        return [
            'column' => ['CREATE TABLE t ("" INTEGER)'],
            'table' => ['CREATE TABLE "" (a)'],
            'added column' => ['ALTER TABLE t ADD COLUMN "" INTEGER'],
            'index' => ['CREATE INDEX "" ON t (a)'],
            'common table expression' => ['WITH ""(a) AS (SELECT 1) SELECT * FROM ""'],
            'unreferenced common table expression' => ["WITH '' AS (SELECT 1 AS a) SELECT 2"],
            'unreferenced bracketed common table expression' => ['WITH [] AS (SELECT 1 AS a) SELECT 2'],
            'recursive common table expression' => ["WITH RECURSIVE '' AS (SELECT 1) SELECT 2"],
            'later common table expression' => ["WITH c AS (VALUES (?1)), '' AS (VALUES (?1)) REPLACE INTO t VALUES (?1)"],
            'duplicate common table expressions' => ["WITH '' AS (SELECT 1), '' AS (SELECT 2) SELECT 3"],
            'common table expression in a view' => ["CREATE VIEW v AS WITH '' AS (SELECT 1) VALUES (1)"],
            'view column' => ['CREATE VIEW v AS SELECT 1 AS ""'],
        ];
    }

    #[DataProvider('providerZeroLengthNames')]
    public function testInspectReportsZeroLengthNamesAsAnalysisFailures(string $sql): void
    {
        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('zero-length name');
        (new Semantics())->inspect($sql);
    }

    public function testInspectAcceptsZeroLengthAliases(): void
    {
        self::assertSame(StatementKind::Select, (new Semantics())->inspect('SELECT "" FROM (SELECT 1 AS "") AS ""')->kind());
    }

    public function testInspectAcceptsZeroLengthCteColumnNames(): void
    {
        $statement = (new Semantics())->inspect('WITH c("") AS (SELECT 1) SELECT "" FROM c');

        self::assertSame([''], array_map(static fn ($field): ?string => $field->name, $statement->ctes()[0]->shape->fields));
        self::assertSame([ColumnResolutionKind::CommonTable], array_map(static fn ($ref): ColumnResolutionKind => $ref->resolution, $statement->columnReferences()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerUnknownTableOptions(): array
    {
        return [
            'unknown word' => ['CREATE TABLE t (id INTEGER PRIMARY KEY) bogus'],
            'unknown WITHOUT' => ['CREATE TABLE t (id INTEGER PRIMARY KEY) WITHOUT oid'],
            'quoted rowid' => ['CREATE TABLE t (id INTEGER PRIMARY KEY) WITHOUT "rowid"'],
            'quoted strict' => ['CREATE TABLE t (id INTEGER) "strict"'],
        ];
    }

    #[DataProvider('providerUnknownTableOptions')]
    public function testInspectCannotAnalyzeATableWithAnOptionTheLanguageDoesNotDefine(string $sql): void
    {
        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('is not a table option');
        (new Semantics())->inspect($sql);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function providerPrimaryKeyColumns(): array
    {
        return [
            'column INTEGER PRIMARY KEY' => ['CREATE TABLE t (x INTEGER PRIMARY KEY, y TEXT)', true, false],
            'column INTEGER PRIMARY KEY ASC' => ['CREATE TABLE t (x INTEGER PRIMARY KEY ASC, y TEXT)', true, false],
            'column INTEGER PRIMARY KEY DESC' => ['CREATE TABLE t (x INTEGER PRIMARY KEY DESC, y TEXT)', false, true],
            'table PRIMARY KEY' => ['CREATE TABLE t (x INTEGER, y TEXT, PRIMARY KEY (x))', true, false],
            'table PRIMARY KEY DESC' => ['CREATE TABLE t (x INTEGER, y TEXT, PRIMARY KEY (x DESC))', true, false],
            'lower-case integer' => ['CREATE TABLE t (x integer primary key, y TEXT)', true, false],
            'quoted INTEGER' => ['CREATE TABLE t (x "INTEGER" PRIMARY KEY, y TEXT)', true, false],
            'INT is not INTEGER' => ['CREATE TABLE t (x INT PRIMARY KEY, y TEXT)', false, true],
            'composite key' => ['CREATE TABLE t (x INTEGER, y TEXT, PRIMARY KEY (x, y))', false, true],
            'WITHOUT ROWID integer key' => ['CREATE TABLE t (x INTEGER PRIMARY KEY, y TEXT) WITHOUT ROWID', false, false],
            'WITHOUT ROWID text key' => ['CREATE TABLE t (x TEXT, y TEXT, PRIMARY KEY (x)) WITHOUT ROWID', false, false],
        ];
    }

    #[DataProvider('providerPrimaryKeyColumns')]
    public function testAnalyzeDeclaresPrimaryKeyColumnsAsSqliteFillsThem(string $ddl, bool $aliasesRowid, bool $acceptsNull): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec($ddl);
        try {
            $pdo->exec("INSERT INTO t (y) VALUES ('v')");
            $rows = $pdo->query('SELECT x FROM t');
            self::assertNotFalse($rows);
            $x = $rows->fetchColumn();
            self::assertSame([$aliasesRowid, $acceptsNull], [$x === 1, $x === null], 'SQLite fills x differently');
        } catch (PDOException) {
            self::assertSame([false, false], [$aliasesRowid, $acceptsNull], 'SQLite refuses to leave x out');
        }

        $x = (new Semantics())->analyze($ddl)->declarations()[0]->columns[0];

        self::assertSame($aliasesRowid, $x->autoIncrement);
        self::assertSame($aliasesRowid, $x->hasDefault);
        self::assertSame($acceptsNull, $x->nullability === Nullability::Nullable);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerDeclaredTypes(): array
    {
        return [
            'plain' => ['VARCHAR(30)'],
            'several words' => ['unsigned big int'],
            'quoted' => ['"my type"'],
            'quoted with numbers' => ["'text' (5)"],
            'two quoted words' => ['"x" "real"'],
            'doubled quote' => ["'a''b' x"],
            'bracketed with numbers' => ['[x y] (3)'],
            'before GENERATED ALWAYS' => ['INTEGER GENERATED ALWAYS AS (1)'],
        ];
    }

    #[DataProvider('providerDeclaredTypes')]
    public function testAnalyzeRecordsTheDeclaredTypeSqliteRecords(string $type): void
    {
        $ddl = "CREATE TABLE t (c {$type}, d INT)";
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec($ddl);
        $rows = $pdo->query("SELECT type FROM pragma_table_xinfo('t')");
        self::assertNotFalse($rows);

        self::assertSame($rows->fetchColumn(), (new Semantics())->analyze($ddl)->declarations()[0]->columns[0]->type->declaredType);
    }

    public function testInspectAcceptsTheTableOptionsSqliteKnows(): void
    {
        self::assertSame(StatementKind::CreateTable, (new Semantics())->inspect('CREATE TABLE t (id INTEGER PRIMARY KEY) without ROWID, Strict')->kind());
    }

    public function testInspectCannotAnalyzeATableDeclaringASecondPrimaryKey(): void
    {
        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('Table "t" declares a second primary key');
        (new Semantics())->inspect('CREATE TABLE t (a INTEGER PRIMARY KEY, b INTEGER, PRIMARY KEY (b))');
    }

    public function testInspectAnalyzesATableOfOnlyGeneratedColumns(): void
    {
        $statement = (new Semantics())->inspect('CREATE TABLE t (id GENERATED ALWAYS AS (1))');
        $columns = $statement->declarations()[0]->columns;

        self::assertSame([], $statement->diagnostics());
        self::assertSame([['id', true]], array_map(static fn ($column): array => [$column->name, $column->generated], $columns));
    }

    public function testInspectRecordsTheTypeOfAGeneratedColumnAsSqliteDoes(): void
    {
        $columns = (new Semantics())->inspect('CREATE TABLE t (x, id GENERATED ALWAYS AS (1), y INTEGER GENERATED AS (2))')->declarations()[0]->columns;

        self::assertSame([null, null, 'INTEGER GENERATED'], array_map(static fn ($column): ?string => $column->type->declaredType, $columns));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerRoundTrips(): array
    {
        return [
            '#645' => ['ATTACH DATABASE "a" AS $value'],
            '#659' => ['ATTACH ( ( name ( * ) ) ) AS "Z"'],
            '#690 #930 #1466' => ['ATTACH "a" AS ?1'],
            '#703' => ['DETACH """aaZ猫aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"'],
            '#720' => ['ATTACH DATABASE NULL IS NULL AS """"""""""""""""" aaa0aaaaaaaaaaaaaaaaaaaaa" KEY [Za] ( * )'],
            '#753' => ['ATTACH "Z" AS - ( ( name ) ) KEY NULL'],
            '#815' => ["ATTACH DATABASE \"a\" AS X'00'"],
            '#850' => ['ATTACH DATABASE NULL AS "a" KEY 1.5'],
            '#864' => ['ATTACH "a" AS 1.5'],
            '#875' => ["ATTACH DATABASE \"\"\"\\\" AS X'' * NULL"],
            '#901' => ["ATTACH DATABASE \"a\" AS 'a''b'"],
            '#909' => ['ATTACH "\\\\\\\\\\aaaaaaaaaaa" AS 1'],
            '#920' => ['ATTACH DATABASE NULL AS ( ?1 ) KEY """"'],
            '#952' => ['ATTACH "a" AS ?'],
            '#974' => ['ATTACH "猫" AS "a" ( DISTINCT ) FILTER ( WHERE NULL || NULL ) OVER ( )'],
            '#1035' => ['ATTACH " " AS NULL KEY ( CAST ( ( NULL LIKE ( RIGHT ( * ) ) ESCAPE NULL ) AS ) ) LIKE ?1 ESCAPE ?'],
            '#1083' => ['ATTACH "a" AS INDEXED'],
            '#1094' => ['ATTACH DATABASE ( "aaaaaaaaaaa" ) AS CAST ( :value AS )'],
            '#1131 #1156 #1201' => ['DETACH DATABASE "a"'],
            '#1169' => ['ATTACH ( ( ( ( ( "a" ) ) ) ) ) AS ?'],
            '#1226' => ['ATTACH "aaaaaaaa""""""""""""""""""""""""aaaaaaa" AS ?1'],
            '#1237' => ['ATTACH NULL AS "a"'],
            '#1267' => ['ATTACH DATABASE ( "a" ) AS ?1'],
            '#1355' => ['ATTACH INDEXED ( ORDER BY NULL ASC ) AS "\\\\\\  aaaaa\\\\\\\\\\a""\\\\ aaaaaaaa"'],
            '#1433' => ['DETACH DATABASE ( "a" )'],
            '#1480' => ["ATTACH DATABASE X'00' AS \"a\" KEY ( ( ( ( ( ( CAST ( NULL AS ) ) + ?1 ) + ? ) + ? ) + \$value ) + ?1 ) + ?1"],
            '#1499' => ['DETACH DATABASE "猫                   猫猫猫猫猫aaaaaaaaaaaaaaaa"'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerSchemas(): array
    {
        return [
            '#552' => ["CREATE TABLE '''c>>iK''\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01' ( 'a''b' REFERENCES 'a''b' )"],
            '#566' => ["CREATE TABLE IF NOT EXISTS 'text' ( `Zéa猫\"aéaZaaaa` REFERENCES 'a''b' )"],
        ];
    }

    #[DataProvider('providerRoundTrips')]
    public function testRoundTripHoldsForStatementsTheFuzzerReported(string $sql): void
    {
        $semantics = new Semantics('sqlite-3.47.2');

        (new RoundTripTarget($semantics, 'sqlite-3.47.2'))->verify($sql, '');

        self::assertSame($sql, $semantics->inspect($sql)->toString());
    }

    #[DataProvider('providerSchemas')]
    public function testSchemaHoldsForTablesTheFuzzerReported(string $sql): void
    {
        $semantics = new Semantics('sqlite-3.47.2');

        (new SchemaTarget($semantics, 'sqlite-3.47.2'))->verify($sql, '');

        self::assertSame($sql, $semantics->inspect($sql)->toString());
    }
}
