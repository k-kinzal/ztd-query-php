<?php

declare(strict_types=1);

namespace Tests\Native;

use Container\Endpoint;
use Container\MySqlRelease;
use Fuzz\Target\BehaviorTarget;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;

/**
 * Replays statements against a MySQL server and ZTD over the same fixtures, through the fuzz behavior target.
 *
 * The server is the oracle. The suite needs Docker, so it is run by path rather than as part of the unit suite.
 */
#[CoversNothing]
#[Large]
#[RequiresPhpExtension('pdo_mysql')]
final class NativeParityTest extends TestCase
{
    /**
     * Statements a MySQL server and ZTD must agree on, over the same fixtures: the same rows, affected count or
     * rejection, the same tables left behind, and the physical database unchanged. They come from #459 and the
     * fuzz findings #499 #517 #531 #541 #554 #575 #582 #592 #602 #613 #622 #633 #647 #667 #680 #692 #707 #723 #738
     * #756 #772 #788 #798 #808 #820 #831 #853 #866 #879 #891 #905 #912 #923 #932 #942 #954 #966 #978 #991 #1004
     * #1014 #1025 #1037 #1049 #1061 #1073 #1085 #1098 #1122 #1146 #1173 #1187 #1205 #1215 #1229 #1240 #1253 #1283
     * #1298 #1314 #1328 #1344 #1359 #1374 #1405 #1437 #1453 #1467 #1484 #1539 #1542 #1565. A statement of a kind ZTD
     * does not simulate (#498 #819 #913 #990 #1228 #1391) agrees when ZTD refuses it for its kind and leaves every
     * table as the fixtures left it, whatever the server does with it.
     *
     * @return iterable<string, array{string}>
     */
    public static function providerStatements(): iterable
    {
        yield 'TABLE statement' => ['TABLE items'];
        yield 'TABLE statement with ORDER BY and LIMIT' => ['TABLE items ORDER BY id LIMIT 2'];
        yield 'TABLE statement in a derived table' => ['SELECT * FROM (TABLE items) AS t WHERE t.id > 1'];
        yield 'TABLE statement in a set operation' => ['TABLE items UNION TABLE items'];
        yield 'VALUES statement' => ['VALUES ROW(1, 2), ROW(3, 4)'];
        yield '#1160 #1539 CREATE TABLE of only a FOREIGN KEY' => ['CREATE TABLE _sqlfaker_identifier ( FOREIGN KEY ( _sqlfaker_identifier ) REFERENCES _sqlfaker_identifier ON DELETE RESTRICT )'];
        yield 'CREATE TABLE of only a key naming an unknown column' => ['CREATE TABLE t5 (PRIMARY KEY (x))'];
        yield 'CREATE TABLE of only a functional index naming an unknown column' => ['CREATE TABLE t5 (INDEX ((x + 1)))'];
        yield 'CREATE TABLE of only an invisible column' => ['CREATE TABLE t5 (a INT INVISIBLE)'];
        yield 'CREATE TABLE of an invisible column and a key naming an unknown column' => ['CREATE TABLE t5 (a INT INVISIBLE, UNIQUE (x))'];
        yield 'CREATE TABLE of an invisible column declared twice' => ['CREATE TABLE t5 (a INT INVISIBLE, a INT INVISIBLE)'];
        yield 'CREATE TABLE of invisible columns and a generated one naming an unknown column' => ['CREATE TABLE t5 (a INT INVISIBLE, b INT AS (x) INVISIBLE)'];
        yield 'CREATE TABLE IF NOT EXISTS without a visible column of a table that exists' => ['CREATE TABLE IF NOT EXISTS items (a INT INVISIBLE)'];
        yield 'CREATE TABLE with a duplicate column' => ['CREATE TABLE t5 (a INT, a INT)'];
        yield '#1565 CREATE TABLE with a duplicate key name' => ['CREATE TABLE t5 (a INT, KEY k (a), KEY k (a))'];
        yield '#1565 CREATE TABLE with a key named after an unnamed key before it' => ['CREATE TABLE t5 (a INT, b INT, UNIQUE (a), KEY a (b))'];
        yield '#1565 CREATE TABLE with a foreign key index named as a key' => ['CREATE TABLE t5 (a INT, b INT, KEY k (b), CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id))'];
        yield '#1565 CREATE TABLE with a second PRIMARY KEY' => ['CREATE TABLE t5 (a INT PRIMARY KEY, b INT, PRIMARY KEY (b))'];
        yield '#1565 CREATE TABLE with a column named twice in one key' => ['CREATE TABLE t5 (a INT, UNIQUE (a, A))'];
        yield '#1565 CREATE TABLE with a key named PRIMARY' => ['CREATE TABLE t5 (a INT, KEY `PRIMARY` (a))'];
        yield '#1565 CREATE TABLE with a FOREIGN KEY to a missing table' => ['CREATE TABLE t5 (a INT, FOREIGN KEY (a) REFERENCES nosuch (id))'];
        yield '#1565 CREATE TABLE with a FOREIGN KEY to a missing column' => ['CREATE TABLE t5 (a INT, FOREIGN KEY (a) REFERENCES items (nosuch))'];
        yield '#1565 CREATE TABLE with a FOREIGN KEY without referenced columns' => ['CREATE TABLE t5 (a INT, FOREIGN KEY (a) REFERENCES items)'];
        yield '#1565 CREATE TABLE with two FOREIGN KEYs of one name' => ['CREATE TABLE t5 (a INT, CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT c FOREIGN KEY (a) REFERENCES items (id))'];
        yield '#1565 CREATE TEMPORARY TABLE with a FOREIGN KEY' => ['CREATE TEMPORARY TABLE t5 (a INT, FOREIGN KEY (a) REFERENCES items (id))'];
        yield '#1565 CREATE TABLE of MyISAM with a FOREIGN KEY to a missing table' => ['CREATE TABLE t5 (a INT, FOREIGN KEY (a) REFERENCES nosuch (id)) ENGINE = MyISAM'];
        yield '#1565 CREATE TABLE with a CHECK naming a missing column before a duplicate column' => ['CREATE TABLE t5 (a INT, a INT, CHECK (x > 0))'];
        yield '#1565 CREATE TABLE with a column CHECK naming another column' => ['CREATE TABLE t5 (a INT CHECK (b > 0), b INT)'];
        yield '#1565 CREATE TABLE of a table that exists with a key naming a missing column' => ['CREATE TABLE items (a INT, PRIMARY KEY (x))'];
        yield '#1565 CREATE TABLE IF NOT EXISTS of a table that exists with a key naming a missing column' => ['CREATE TABLE IF NOT EXISTS items (a INT, PRIMARY KEY (x))'];
        yield '#1565 CREATE TABLE IF NOT EXISTS of a table that exists with a duplicate key name' => ['CREATE TABLE IF NOT EXISTS items (a INT, KEY k (a), KEY k (a))'];
        yield '#1565 CREATE TABLE with a duplicate key name before a missing key column' => ['CREATE TABLE t5 (a INT, KEY k (a), KEY k (x))'];
        yield '#1565 CREATE TABLE with the indexes of two foreign keys on one column' => ['CREATE TABLE t5 (a INT, b INT, CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT k2 FOREIGN KEY (a) REFERENCES items (id), KEY k2 (b))'];
        yield '#1565 CREATE TABLE with a column REFERENCES to a missing table' => ['CREATE TABLE t5 (a INT REFERENCES nosuch (id))'];
        yield '#1565 CREATE TABLE with a table CHECK before a column CHECK naming another column' => ['CREATE TABLE t5 (a INT, CHECK (x > 0), b INT CHECK (a > 0))'];
        yield '#1565 CREATE TABLE with a CHECK name declared twice and a generated column naming a missing column' => ['CREATE TABLE t5 (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1), b INT AS (x))'];
        yield '#1565 CREATE TABLE IF NOT EXISTS of a table that exists with a CHECK naming a missing column' => ['CREATE TABLE IF NOT EXISTS items (a INT, CHECK (x > 0))'];
        yield 'INSERT with VALUES ROW' => ["INSERT INTO items VALUES ROW(6, 1, 'r')"];
        yield 'INSERT of an unknown column' => ['INSERT INTO items (nosuch) VALUES (1)'];
        yield 'UPDATE of an unknown column' => ['UPDATE items SET nosuch = 1'];
        yield 'UPDATE to DEFAULT' => ['UPDATE items SET label = DEFAULT WHERE id = 1'];
        yield 'UPDATE rounds a decimal assigned to an INTEGER column' => ['UPDATE items SET value = 1.6 WHERE id = 1'];
        yield 'UPDATE of a value that converts to the value a row holds changes no row' => ['UPDATE items SET value = -2.4 WHERE id = 1'];
        yield 'UPDATE reads a value converted before it' => ['UPDATE items SET value = 2.5, label = value WHERE id = 3'];
        yield 'multi-table UPDATE rounds a decimal assigned to an INTEGER column' => ['UPDATE items AS i JOIN items AS j ON j.id = i.id + 1 SET i.value = 1.6'];
        yield 'DELETE with USING and an alias' => ['DELETE FROM i USING items AS i WHERE i.id = 3'];
        yield 'WITH before INSERT, which MySQL does not accept' => ['WITH x AS (SELECT 30 AS a) INSERT INTO items (id) SELECT a FROM x'];
        yield 'TRUNCATE affects no row' => ['TRUNCATE TABLE items'];
        yield 'DROP TABLE affects no row' => ['DROP TABLE items'];
        yield '#570 ADD COLUMN with a DEFAULT fills the existing rows' => ['ALTER TABLE items ADD COLUMN extra INT NOT NULL DEFAULT 5'];
        yield 'ADD COLUMN whose DEFAULT reads like a clause' => ["ALTER TABLE items ADD COLUMN note VARCHAR(10) DEFAULT 'ORDER BY x'"];
        yield '#663 ADD CONSTRAINT UNIQUE' => ['ALTER TABLE items ADD CONSTRAINT uq_label UNIQUE (label)'];
        yield 'ALTER COLUMN SET DEFAULT' => ['ALTER TABLE items ALTER COLUMN value SET DEFAULT 3'];
        yield 'RENAME COLUMN affects no row' => ['ALTER TABLE items RENAME COLUMN label TO title'];
        yield 'DROP COLUMN affects no row' => ['ALTER TABLE items DROP COLUMN label'];
        yield '#1542 CREATE TABLE ... LIKE of the table itself' => ['CREATE TABLE items LIKE items'];
        yield '#1542 CREATE TABLE IF NOT EXISTS ... LIKE of the table itself' => ['CREATE TABLE IF NOT EXISTS items LIKE items'];
        yield '#1542 CREATE TABLE ... LIKE of an unknown table itself' => ['CREATE TABLE nosuch LIKE nosuch'];
        yield '#1542 CREATE TABLE ... LIKE of an unknown table onto one that exists' => ['CREATE TABLE items LIKE nosuch'];
        yield '#1542 recursive CTE without a UNION as the target of a DELETE' => ['WITH RECURSIVE items AS (TABLE items) DELETE FROM items'];
        yield '#1542 recursive CTE without a UNION of an unknown name as the target of a DELETE' => ['WITH RECURSIVE _x AS (TABLE _x) DELETE FROM _x'];
        yield '#1542 recursive CTE without a UNION as the target of an UPDATE' => ['WITH RECURSIVE items AS (SELECT * FROM items) UPDATE items SET value = 1'];
        yield '#1542 recursive CTE without a UNION joined to an UPDATE' => ['WITH RECURSIVE r AS (SELECT id FROM r) UPDATE items JOIN r ON 1 SET items.value = 1'];
        yield '#1542 recursive CTE without a UNION read by INSERT ... SELECT' => ['INSERT INTO items WITH RECURSIVE r AS (SELECT id, value, label FROM r) SELECT * FROM r'];
        yield '#1542 recursive CTE reading itself first as the target of a DELETE' => ['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT 1) DELETE FROM r'];
        yield '#1542 recursive CTE without a UNION and a DELETE of an unknown table' => ['WITH RECURSIVE r AS (SELECT id FROM r) DELETE FROM nosuch WHERE id IN (SELECT id FROM r)'];
        yield '#1542 recursive CTE without a UNION the DELETE never reads' => ['WITH RECURSIVE r AS (SELECT id FROM r) DELETE FROM items WHERE id = 1'];
        yield '#498 KILL refused for its kind' => ['KILL ( ( ( ( ( USER ( ) ) ) ) ) = ( ( ( USER ( ) ) ) MEMBER ( ( CAST( ( ( ( ( ( USER ( ) ) ) ) ) ) AS SIGNED ARRAY ) ) ) ) ) IS TRUE'];
        yield '#913 KILL naming an unknown column refused for its kind' => ['KILL ( ( ( ( ( USER ( ) ) ) ) ) = ( ( ( USER ( ) ) ) MEMBER ( ( MATCH _sqlfaker_identifier AGAINST ( ( ( USER ( ) ) ) IN NATURAL LANGUAGE MODE ) ) ) ) ) IS TRUE'];
        yield '#819 ALTER LOGFILE GROUP refused for its kind' => ["ALTER LOGFILE GROUP SHARE ADD UNDOFILE 'text'"];
        yield '#990 ALTER LOGFILE GROUP refused for its kind' => ["ALTER LOGFILE GROUP SECONDARY_LOAD ADD UNDOFILE 'text'"];
        yield '#1228 CREATE FUNCTION refused for its kind' => ['CREATE DEFINER = CURRENT_USER FUNCTION _sqlfaker_identifier ( ) RETURNS CHAR ( 0 ) BINARY UNICODE LANGUAGE javascript AS $$text$$'];
        yield '#1391 GRANT of a role refused for its kind' => ['GRANT `name` TO CURRENT_USER'];
    }

    /**
     * Runs one statement on the server and through ZTD, and fails on the first difference the target reports.
     *
     * @param string $sql The statement to replay.
     * @return void Nothing; the target throws on a difference.
     */
    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithMySql(string $sql): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);

        (new BehaviorTarget("mysql:host={$endpoint->host};port={$endpoint->port}"))->verify($sql, '');

        $this->addToAssertionCount(1);
    }
}
