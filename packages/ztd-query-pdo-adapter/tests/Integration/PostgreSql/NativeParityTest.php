<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Throwable;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * Runs one statement natively and through ZtdPdo over equal rows, and compares what each returns and leaves.
 *
 * Each case was found to differ from PostgreSQL because ZTD read the statement as text.
 *
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class NativeParityTest extends TestCase
{
    private const TABLE = 'CREATE TABLE items (id INTEGER PRIMARY KEY NOT NULL, value INTEGER, label VARCHAR(80))';

    private const ROWS = "INSERT INTO items VALUES (1, -2, 'first'), (2, 0, NULL), (3, 7, 'O''Brien')";

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerStatements(): iterable
    {
        yield '#459 TABLE statement' => ['TABLE items'];
        yield 'TABLE ONLY statement' => ['TABLE ONLY items'];
        yield 'TABLE statement in a derived table' => ['SELECT * FROM (TABLE items) AS t'];
        yield 'standalone VALUES' => ["VALUES (1, 'a')"];
        yield 'unquoted table name folded to lower case' => ['SELECT * FROM ITEMS'];
        yield 'WITH inside a subquery' => ['SELECT * FROM items WHERE EXISTS (WITH c AS (SELECT 1) SELECT * FROM c)'];
        yield 'INSERT with unquoted upper-case names' => ["INSERT INTO ITEMS (ID, LABEL) VALUES (8, 'u')"];
        yield 'INSERT with a dollar-quoted value holding a row separator' => ['INSERT INTO items (id, label) VALUES (4, $$a), (b$$)'];
        yield 'INSERT with an escape string holding a row separator' => ["INSERT INTO items (id, label) VALUES (8, E'a\\'),(9,\\'b')"];
        yield 'upsert reading the target through its alias' => ["INSERT INTO items AS t VALUES (1, 1, 'dup') ON CONFLICT (id) DO UPDATE SET label = t.label || '!'"];
        yield 'UPDATE of a column list from a row' => ["UPDATE items SET (value, label) = (1, 'x') WHERE id = 3"];
        yield 'UPDATE of a column list from a subquery' => ["UPDATE items SET (value, label) = (SELECT 9, 'y') WHERE id = 3"];
        yield 'UPDATE to DEFAULT' => ['UPDATE items SET value = DEFAULT WHERE id = 1'];
        yield 'UPDATE with unquoted upper-case names' => ["UPDATE ITEMS SET LABEL = 'q' WHERE ID = 2"];
        yield 'UPDATE of an unknown column' => ['UPDATE items SET nope = 1'];
        yield 'SELECT from a table of another schema' => ['SELECT items.label FROM public.items'];
    }

    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithPostgreSql(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = $this->schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = $this->schema($raw);

        try {
            $native->exec(self::TABLE);
            $native->exec(self::ROWS);
            $expected = $this->outcome($native, $sql);
            $expectedRows = $this->rows($native, 'SELECT * FROM items ORDER BY id');

            $raw->exec(self::TABLE);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec(self::ROWS);
            $actual = $this->outcome($ztd, $sql, $expected[0] === 'changed');
            $actualRows = $this->rows($ztd, 'SELECT * FROM items ORDER BY id');
            $physical = $this->rows($raw, 'SELECT * FROM items');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], $physical);
    }

    /**
     * Creates a schema of its own and puts it first on the search path.
     */
    private function schema(PDO $pdo): string
    {
        $name = 'ztd_' . bin2hex(random_bytes(8));
        $pdo->exec(sprintf('CREATE SCHEMA "%s"', $name));
        $pdo->exec(sprintf('SET search_path TO "%s"', $name));

        return $name;
    }

    /**
     * Returns the sorted rows of a result, the number of rows changed, or that the statement failed.
     *
     * Only the failure is compared, because ZTD reports in its own words what it refuses. A write is told
     * apart by PostgreSQL's own result, which has no columns: ZTD answers a write with the select that
     * computed it, so its column count does not tell.
     *
     * @return array{string, mixed}
     */
    private function outcome(PDO $pdo, string $sql, ?bool $changes = null): array
    {
        try {
            $statement = $pdo->query($sql);
            self::assertNotFalse($statement);
            if ($changes ?? $statement->columnCount() === 0) {
                return ['changed', $statement->rowCount()];
            }

            return ['rows', $this->sorted($statement->fetchAll())];
        } catch (PDOException|Throwable $failure) {
            return ['error', $failure instanceof PDOException ? 'failed' : $failure::class];
        }
    }

    /**
     * @return list<string>
     */
    private function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return $this->sorted($statement->fetchAll());
    }

    /**
     * @param array<mixed> $rows
     * @return list<string>
     */
    private function sorted(array $rows): array
    {
        $rows = array_map(static fn (mixed $row): string => (string) json_encode($row), $rows);
        sort($rows);

        return $rows;
    }
}
