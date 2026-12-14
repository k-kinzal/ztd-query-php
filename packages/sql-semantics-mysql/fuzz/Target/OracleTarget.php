<?php

declare(strict_types=1);

namespace Fuzz\Target;

use PDO;
use PDOException;
use RuntimeException;
use SqlSemantics\AnalysisContext;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Semantics;

/**
 * Live MySQL server oracle comparing static analysis against real PDO execution.
 */
final class OracleTarget
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Semantics $semantics,
        private readonly bool $supportsMySql8Features,
        private readonly bool $supportsGeneratedColumns,
        private readonly bool $rejectsDatabaseOfDerivedRelations = false,
    ) {
    }

    public static function forVersion(PDO $pdo, ?string $version = null): self
    {
        if ($version === null) {
            $serverVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $version = self::matchRelease($serverVersion);
        }

        $semantics = new Semantics($version);
        $grammar = $semantics->profile()->grammar;
        $supports8 = $grammar !== GrammarRelease::MySql5651 && $grammar !== GrammarRelease::MySql5744;

        return new self($pdo, $semantics, $supports8, $grammar !== GrammarRelease::MySql5651, $grammar === GrammarRelease::MySql910);
    }

    private static function matchRelease(string $serverVersion): ?string
    {
        if (str_starts_with($serverVersion, '5.6.')) {
            return '5.6.51';
        }
        if (str_starts_with($serverVersion, '5.7.')) {
            return '5.7.44';
        }
        if (str_starts_with($serverVersion, '8.0.')) {
            return '8.0.44';
        }
        if (str_starts_with($serverVersion, '8.4.')) {
            return '8.4.7';
        }
        if (str_starts_with($serverVersion, '9.1.')) {
            return '9.1.0';
        }

        return null;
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
        foreach ($this->validSelectQueries() as $label => $sql) {
            $this->verifyValidSelect($label, $sql, $ctx);
            $validCount++;
        }
        foreach ($this->validDmlQueries() as $label => $sql) {
            $this->verifyValidDml($label, $sql, $ctx);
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
        $ddls = [
            'CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL, age INT)',
            'CREATE TABLE orders (id INT PRIMARY KEY, user_id INT NOT NULL, amount DECIMAL(10, 2) NOT NULL)',
            'CREATE VIEW user_totals AS SELECT u.id AS user_id, u.name, SUM(o.amount) AS total FROM users u LEFT JOIN orders o ON o.user_id = u.id GROUP BY u.id, u.name',
        ];
        if ($this->supportsGeneratedColumns) {
            $ddls[] = 'CREATE TABLE gen_items (id INT PRIMARY KEY, base INT NOT NULL, doubled INT GENERATED ALWAYS AS (base * 2) STORED)';
        }

        return $ddls;
    }

    /**
     * @param list<string> $ddls
     */
    private function resetSchema(array $ddls): void
    {
        $this->pdo->exec('DROP VIEW IF EXISTS user_totals');
        $this->pdo->exec('DROP TABLE IF EXISTS gen_items, orders, users');
        foreach ($ddls as $ddl) {
            $this->pdo->exec($ddl);
        }
        $this->pdo->exec("INSERT INTO users VALUES (1, 'Alice', 30), (2, 'Bob', NULL)");
        $this->pdo->exec('INSERT INTO orders VALUES (10, 1, 99.50)');
        if ($this->supportsGeneratedColumns) {
            $this->pdo->exec('INSERT INTO gen_items (id, base) VALUES (1, 5)');
        }
    }

    /**
     * @return array<string, string>
     */
    private function validSelectQueries(): array
    {
        $queries = [
            'simple select' => 'SELECT id, name, age FROM users',
            'qualified order by and limit' => 'SELECT u.id FROM users u WHERE u.age > 1 ORDER BY u.age DESC, u.id LIMIT 1',
            'derived table with union' => 'SELECT d.id FROM (SELECT id FROM users UNION SELECT user_id FROM orders ORDER BY 1) AS d',
            'parenthesized join list' => 'SELECT x.id, y.amount FROM (users x, orders y) WHERE x.id = y.user_id',
            'commented identifiers' => 'SELECT /* c1 */ name FROM /* c2 */ users',
            'inner join with alias' => 'SELECT u.id, o.amount AS amt FROM users u INNER JOIN orders o ON u.id = o.user_id',
            'view star expansion' => 'SELECT * FROM user_totals ORDER BY user_id',
            'using join coalescing' => 'SELECT id, name, amount FROM users JOIN orders USING (id)',
            'using join star expansion' => 'SELECT * FROM users JOIN orders USING (id)',
            'natural join star expansion' => 'SELECT * FROM users NATURAL JOIN orders',
            'union all with cast' => 'SELECT id, name FROM users UNION ALL SELECT id, CAST(amount AS CHAR) FROM orders',
        ];

        if ($this->supportsGeneratedColumns) {
            $queries['select generated column'] = 'SELECT id, doubled FROM gen_items';
        }
        if ($this->supportsMySql8Features && !$this->rejectsDatabaseOfDerivedRelations) {
            $queries['database-qualified cte column'] = 'WITH c AS (SELECT 1 AS a) SELECT other_db.c.a FROM c';
        }
        if ($this->supportsMySql8Features) {
            $queries['cte with column aliases'] = 'WITH top_users(uid, uname) AS (SELECT id, name FROM users WHERE age > 10) SELECT uid, uname FROM top_users';
            $queries['window function'] = 'SELECT id, COUNT(*) OVER (PARTITION BY name) AS cnt FROM users';
            $queries['lateral derived table'] = 'SELECT u.id, d.val FROM users u, LATERAL (SELECT u.age AS val) d';
            $queries['values row'] = 'VALUES ROW(1, 2), ROW(3, 4)';
        }

        return $queries;
    }

    /**
     * @return array<string, string>
     */
    private function validDmlQueries(): array
    {
        $queries = [
            'insert values' => "INSERT INTO users (id, name, age) VALUES (3, 'Cara', 25)",
            'insert on duplicate key update' => "INSERT INTO users (id, name, age) VALUES (1, 'Alice', 31) ON DUPLICATE KEY UPDATE age = VALUES(age)",
            'insert set' => "INSERT INTO users SET id = 4, name = 'Dan', age = 40",
            'replace into' => "REPLACE INTO users (id, name, age) VALUES (1, 'Alice2', 32)",
            'update simple' => 'UPDATE users SET age = age + 1 WHERE id = 1',
            'multi-table update' => "UPDATE users u JOIN orders o ON u.id = o.user_id SET u.name = 'Buyer'",
            'delete simple' => 'DELETE FROM orders WHERE id = 10',
            'multi-table delete of one table' => 'DELETE o FROM orders o JOIN users u ON u.id = o.user_id',
            'multi-table delete naming a table without alias' => 'DELETE orders FROM orders JOIN users u ON u.id = orders.user_id',
            'multi-table delete with USING' => 'DELETE FROM o.* USING orders o JOIN users u ON u.id = o.user_id',
            'update assigning a column twice' => "UPDATE users SET name = 'a', name = 'b' WHERE id = 1",
        ];

        if ($this->supportsMySql8Features) {
            $queries['update joining cte'] = "WITH c AS (SELECT id FROM users) UPDATE users u JOIN c ON u.id = c.id SET u.name = 'z'";
        }

        return $queries;
    }

    /**
     * @return array<string, string>
     */
    private function invalidQueries(): array
    {
        $queries = [
            'unknown table' => 'SELECT id FROM nonexistent_table',
            'table qualifier in union order by' => 'SELECT u.id FROM users u UNION SELECT id FROM orders ORDER BY u.id',
            'unknown column' => 'SELECT nope FROM users',
            'ambiguous column' => 'SELECT id FROM users JOIN orders ON users.id = orders.user_id',
            'unknown insert column' => 'INSERT INTO users (id, nope) VALUES (9, 1)',
            'non-lateral sibling derived table' => 'SELECT * FROM users u, (SELECT u.id) d',
            'column of a table in another database' => 'SELECT other_db.users.id FROM users',
            'derived table as update target' => 'UPDATE (SELECT id FROM users) d SET d.id = 3',
            'duplicate insert column' => 'INSERT INTO users (id, id) VALUES (9, 9)',
            'duplicate derived table column' => 'SELECT * FROM (SELECT 1 AS a, 2 AS a) d',
            'duplicate create table column' => 'CREATE TABLE dup_t (id INT, ID INT)',
            'delete target naming no table' => 'DELETE x FROM orders',
            'delete target naming an aliased table by its name' => 'DELETE orders FROM orders o',
            'delete target listed twice' => 'DELETE orders, orders FROM orders',
        ];
        if ($this->supportsGeneratedColumns) {
            $queries['generated column update'] = 'UPDATE gen_items SET doubled = 20 WHERE id = 1';
            $queries['generated column insert'] = 'INSERT INTO gen_items (id, base, doubled) VALUES (2, 3, 6)';
            $queries['generated column over an unknown column'] = 'CREATE TABLE gen_t (id INT, g INT AS (nosuch * 2))';
        }
        if ($this->rejectsDatabaseOfDerivedRelations) {
            $queries['database-qualified cte column'] = 'WITH c AS (SELECT 1 AS a) SELECT other_db.c.a FROM c';
        }
        if ($this->supportsMySql8Features) {
            $queries['cte as update target'] = "WITH c AS (SELECT id, name FROM users) UPDATE c SET name = 'x'";
            $queries['cte as delete target'] = 'WITH c AS (SELECT id FROM users) DELETE FROM c';
            $queries['delete target naming a cte the from clause does not read'] = 'WITH c AS (SELECT id FROM users) DELETE c FROM orders';
            $queries['delete target naming a table of a subquery'] = 'DELETE users FROM orders WHERE user_id IN (SELECT id FROM users)';
            $queries['check on an unknown column'] = 'CREATE TABLE chk_t (id INT, CHECK (nosuch > 0))';
        }

        return $queries;
    }

    private function verifyValidSelect(string $label, string $sql, AnalysisContext $ctx): void
    {
        $stmt = $this->semantics->inspect($sql, $ctx);
        $this->assertCleanStatement($label, $sql, $stmt);

        $pdoStmt = $this->pdo->query($sql);
        if ($pdoStmt === false) {
            throw new RuntimeException("[$label] MySQL query returned false");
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

    private function verifyValidDml(string $label, string $sql, AnalysisContext $ctx): void
    {
        $stmt = $this->semantics->inspect($sql, $ctx);
        $this->assertCleanStatement($label, $sql, $stmt);
        if ($stmt->writeTargets() === [] || $stmt->writeClauses() === []) {
            throw new RuntimeException("[$label] Expected writeTargets and writeClauses for DML: $sql");
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec($sql);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    private function assertCleanStatement(string $label, string $sql, \SqlSemantics\Statement $stmt): void
    {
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
    }

    private function verifyInvalid(string $label, string $sql, AnalysisContext $ctx): void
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
            throw new RuntimeException("[$label] Expected real MySQL to reject query: $sql");
        }

        $inspected = $this->semantics->inspect($sql, $ctx);
        if (!$inspected->hasErrors()) {
            throw new RuntimeException("[$label] Expected analyzer to reject query like MySQL: $sql");
        }
    }
}
