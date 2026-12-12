<?php

declare(strict_types=1);

namespace Fuzz\Target;

use PDO;
use PDOException;
use RuntimeException;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Contract\SearchPath;
use SqlSemantics\Platform\PostgreSql\Semantics;

/**
 * Live PostgreSQL server oracle comparing static analysis against real PDO execution.
 */
final class OracleTarget
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Semantics $semantics,
    ) {
    }

    public static function forVersion(PDO $pdo, ?string $version = null): self
    {
        return new self($pdo, new Semantics($version, null, ParameterStyle::Native, new SearchPath('oracle_pg_test')));
    }

    /**
     * @return array{valid: int, invalid: int}
     */
    public function run(): array
    {
        $ddls = $this->schemaDdls();
        $this->resetSchema($ddls);

        $declarations = [];
        foreach ($ddls as $ddl) {
            $declarations[] = $this->semantics->analyze($ddl, $declarations);
        }
        $ctx = $this->semantics->context($declarations);

        $validCount = 0;
        foreach ($this->validQueries() as $label => $sql) {
            $this->verifyValid($label, $sql, $ctx);
            $validCount++;
        }

        $invalidCount = 0;
        foreach ($this->invalidQueries() as $label => $sql) {
            $this->verifyInvalid($label, $sql, $ctx);
            $invalidCount++;
        }

        return ['valid' => $validCount, 'invalid' => $invalidCount];
    }

    /**
     * @return list<string>
     */
    private function schemaDdls(): array
    {
        $longTable = str_repeat('t', 65);
        $longCol = str_repeat('c', 65);

        return [
            'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)',
            'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id), amount NUMERIC(10, 2) NOT NULL)',
            'CREATE VIEW user_totals AS SELECT u.id AS user_id, u.name, SUM(o.amount) AS total FROM users u LEFT JOIN orders o ON o.user_id = u.id GROUP BY u.id, u.name',
            'CREATE TABLE gen_items (id INTEGER PRIMARY KEY, base INTEGER NOT NULL, doubled INTEGER GENERATED ALWAYS AS (base * 2) STORED)',
            sprintf('CREATE TABLE %s (%s INTEGER PRIMARY KEY, label TEXT NOT NULL)', $longTable, $longCol),
        ];
    }

    /**
     * @param list<string> $ddls
     */
    private function resetSchema(array $ddls): void
    {
        $this->pdo->exec('DROP SCHEMA IF EXISTS oracle_pg_test CASCADE');
        $this->pdo->exec('CREATE SCHEMA oracle_pg_test');
        $this->pdo->exec('SET search_path TO oracle_pg_test');
        foreach ($ddls as $ddl) {
            $this->pdo->exec($ddl);
        }
        $this->pdo->exec("INSERT INTO users VALUES (1, 'Alice', 30), (2, 'Bob', NULL)");
        $this->pdo->exec('INSERT INTO orders VALUES (10, 1, 99.50)');
        $this->pdo->exec('INSERT INTO gen_items (id, base) VALUES (1, 5)');
        $longTable = str_repeat('t', 65);
        $this->pdo->exec(sprintf("INSERT INTO %s VALUES (1, 'ok')", $longTable));
    }

    /**
     * @return array<string, string>
     */
    private function validQueries(): array
    {
        $truncTable = str_repeat('t', 63);
        $truncCol = str_repeat('c', 63);

        return [
            'simple select' => 'SELECT id, name, age FROM users',
            'qualified order by and limit' => 'SELECT u.id FROM users u WHERE u.age > 1 ORDER BY u.age DESC, u.id LIMIT 1',
            'derived table with union' => 'SELECT d.id FROM (SELECT id FROM users UNION SELECT user_id FROM orders ORDER BY 1) AS d',
            'inner join with alias' => 'SELECT u.id, o.amount AS amt FROM users u INNER JOIN orders o ON u.id = o.user_id',
            'view star expansion' => 'SELECT * FROM user_totals ORDER BY user_id',
            'cte with column aliases' => 'WITH top_users(uid, uname) AS (SELECT id, name FROM users WHERE age > 10) SELECT uid, uname FROM top_users',
            'recursive cte forward reference' => 'WITH RECURSIVE a AS (SELECT id, name FROM b), b AS (SELECT id, name FROM users) SELECT id, name FROM a',
            'using join coalescing' => 'SELECT id, name, amount FROM users JOIN orders USING (id)',
            'using join star expansion' => 'SELECT * FROM users JOIN orders USING (id)',
            'natural join star expansion' => 'SELECT * FROM users NATURAL JOIN orders',
            'lateral derived table' => 'SELECT u.id, d.val FROM users u, LATERAL (SELECT u.age AS val) d',
            'unicode escape identifiers' => 'SELECT U&"id", U&"\\006Eame" FROM U&"users"',
            'namedatalen 63-byte truncation' => sprintf('SELECT %s, label FROM %s', $truncCol, $truncTable),
            'union all with cast' => 'SELECT id, name FROM users UNION ALL SELECT id, CAST(amount AS TEXT) FROM orders',
            'window function' => 'SELECT id, COUNT(*) OVER (PARTITION BY name) AS cnt FROM users',
            'insert returning' => "INSERT INTO users (id, name, age) VALUES (3, 'Cara', 25) RETURNING id, name",
            'update returning' => 'UPDATE users SET age = age + 1 WHERE id = 1 RETURNING id, age',
            'delete returning' => 'DELETE FROM orders WHERE id = 10 RETURNING id',
            'data modifying cte' => 'WITH moved AS (DELETE FROM orders WHERE id = 10 RETURNING id, amount) SELECT id, amount FROM moved',
            'select generated column' => 'SELECT id, doubled FROM gen_items',
            'schema-qualified column of an unaliased table' => 'SELECT oracle_pg_test.users.id FROM users',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function invalidQueries(): array
    {
        return [
            'unknown table' => 'SELECT id FROM nonexistent_table',
            'table qualifier in union order by' => 'SELECT u.id FROM users u UNION SELECT id FROM orders ORDER BY u.id',
            'unknown column' => 'SELECT nope FROM users',
            'ambiguous column' => 'SELECT id FROM users JOIN orders ON users.id = orders.user_id',
            'unknown insert column' => 'INSERT INTO users (id, nope) VALUES (9, 1)',
            'generated column update' => 'UPDATE gen_items SET doubled = 20 WHERE id = 1',
            'generated column insert' => 'INSERT INTO gen_items (id, base, doubled) VALUES (2, 3, 6)',
            'non-lateral sibling derived table' => 'SELECT * FROM users u, (SELECT u.id) d',
            'non-recursive cte forward reference' => 'WITH a AS (SELECT id FROM b), b AS (SELECT id FROM users) SELECT id FROM a',
            'column of a table in another schema' => 'SELECT other.users.id FROM users',
            'schema-qualified column of an aliased table' => 'SELECT oracle_pg_test.u.id FROM users u',
            'duplicate insert column' => 'INSERT INTO users (id, id) VALUES (9, 9)',
            'update assigning a column twice' => "UPDATE users SET name = 'a', name = 'b'",
            'duplicate create table column' => 'CREATE TABLE dup_t (id INT, ID INT)',
            'duplicate view column' => 'CREATE VIEW dup_v AS SELECT 1, 2',
            'check on an unknown column' => 'CREATE TABLE chk_t (id INT, CHECK (nosuch > 0))',
            'reference to a missing table' => 'CREATE TABLE ref_t (id INT REFERENCES nosuch (id))',
        ];
    }

    private function verifyValid(string $label, string $sql, \SqlSemantics\AnalysisContext $ctx): void
    {
        $stmt = $this->semantics->inspect($sql, $ctx);
        if ($stmt->toString() !== $sql) {
            throw new RuntimeException("[$label] Round-trip mismatch");
        }
        if ($stmt->hasErrors()) {
            throw new RuntimeException("[$label] Unexpected errors: " . $stmt->diagnostics()[0]->message);
        }
        foreach ($stmt->tableReferences() as $ref) {
            if ($ref->resolution === TableResolutionKind::Missing) {
                throw new RuntimeException("[$label] Missing table reference: {$ref->name->name}");
            }
        }
        foreach ($stmt->columnReferences() as $ref) {
            if ($ref->resolution === ColumnResolutionKind::Missing || $ref->resolution === ColumnResolutionKind::Ambiguous) {
                throw new RuntimeException("[$label] Unresolved column reference: {$ref->name}");
            }
        }

        $this->pdo->beginTransaction();
        try {
            $pdoStmt = $this->pdo->query($sql);
            if ($pdoStmt === false) {
                throw new RuntimeException("[$label] PostgreSQL query returned false");
            }
            $realNames = [];
            for ($i = 0; $i < $pdoStmt->columnCount(); $i++) {
                $meta = $pdoStmt->getColumnMeta($i);
                if (!is_array($meta) || !isset($meta['name']) || !is_string($meta['name'])) {
                    throw new RuntimeException("[$label] Missing column metadata at index $i");
                }
                $realNames[] = $meta['name'];
            }
            $pdoStmt->closeCursor();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        $modelNames = array_map(static fn (Field $f): ?string => $f->name, $stmt->fields());
        if ($realNames !== $modelNames) {
            throw new RuntimeException(sprintf(
                '[%s] Field mismatch: server=%s model=%s',
                $label,
                json_encode($realNames),
                json_encode($modelNames),
            ));
        }
    }

    private function verifyInvalid(string $label, string $sql, \SqlSemantics\AnalysisContext $ctx): void
    {
        $serverFailed = false;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec($sql);
        } catch (PDOException) {
            $serverFailed = true;
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
        if (!$serverFailed) {
            throw new RuntimeException("[$label] Expected real PostgreSQL to reject query: $sql");
        }

        $inspected = $this->semantics->inspect($sql, $ctx);
        if (!$inspected->hasErrors()) {
            throw new RuntimeException("[$label] Expected analyzer to reject query like PostgreSQL: $sql");
        }
    }
}
