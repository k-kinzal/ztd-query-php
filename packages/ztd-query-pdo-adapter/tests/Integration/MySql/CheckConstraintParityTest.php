<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Failure;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 */
#[CoversNothing]
#[Large]
final class CheckConstraintParityTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>, string, string}>
     */
    public static function providerStatements(): iterable
    {
        $rows = ['CREATE TABLE t (id INT PRIMARY KEY, a INT NOT NULL, b INT, c INT, CONSTRAINT cb CHECK (b > 0), CONSTRAINT cc CHECK (c > 0))', 'INSERT INTO t VALUES (1, 1, 1, 1), (2, 1, 1, 1), (5, 1, 1, 1)'];
        yield 'left out: INSERT IGNORE INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1), (6, 1, 6, 6)' => [[], $rows, 'INSERT IGNORE INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1), (6, 1, 6, 6)', ''];
        yield 'left out: INSERT IGNORE INTO t SELECT id + 10, a, b - 1, c FROM t' => [[], $rows, 'INSERT IGNORE INTO t SELECT id + 10, a, b - 1, c FROM t', ''];
        yield 'left out: UPDATE IGNORE t SET b = CASE id WHEN 2 THEN -1 ELSE 9 END' => [[], $rows, 'UPDATE IGNORE t SET b = CASE id WHEN 2 THEN -1 ELSE 9 END', ''];
        yield 'left out: UPDATE IGNORE t SET c = CASE id WHEN 5 THEN -1 ELSE c END, id = CASE id WHEN 1 THEN 2 ELSE id + 10 END' => [[], $rows, 'UPDATE IGNORE t SET c = CASE id WHEN 5 THEN -1 ELSE c END, id = CASE id WHEN 1 THEN 2 ELSE id + 10 END', ''];
        yield 'left out: INSERT IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON DUPLICATE KEY UPDATE b = 7' => [[], $rows, 'INSERT IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON DUPLICATE KEY UPDATE b = 7', ''];
        yield 'left out: INSERT IGNORE INTO t VALUES (1, 1, 1, 1), (3, 1, 3, 3) ON DUPLICATE KEY UPDATE c = -7' => [[], $rows, 'INSERT IGNORE INTO t VALUES (1, 1, 1, 1), (3, 1, 3, 3) ON DUPLICATE KEY UPDATE c = -7', ''];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)', 'Check constraint \'cc\' is violated.'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)', 'Check constraint \'cb\' is violated.'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)', 'Check constraint \'cb\' is violated.'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1)', 'Check constraint \'cb\' is violated.'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END', 'Check constraint \'cc\' is violated.'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END', 'Check constraint \'cb\' is violated.'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1) ON DUPLICATE KEY UPDATE b = 7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1) ON DUPLICATE KEY UPDATE b = 7', 'Check constraint \'cb\' is violated.'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON DUPLICATE KEY UPDATE c = -7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON DUPLICATE KEY UPDATE c = -7', 'Check constraint \'cc\' is violated.'];
        yield 'the first row refused: REPLACE INTO t VALUES (3, 1, 1, -1), (1, 1, -1, 1)' => [[], $rows, 'REPLACE INTO t VALUES (3, 1, 1, -1), (1, 1, -1, 1)', 'Check constraint \'cc\' is violated.'];
        yield 'the first row refused: ALTER TABLE t ADD CONSTRAINT z1 CHECK (b < 0), ADD CONSTRAINT a1 CHECK (c < 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, b INT, c INT)', 'INSERT INTO t VALUES (1, 1, -5), (2, -5, 1)'], 'ALTER TABLE t ADD CONSTRAINT z1 CHECK (b < 0), ADD CONSTRAINT a1 CHECK (c < 0)', 'Check constraint \'z1\' is violated.'];
        yield 'declared in the session: INSERT INTO t VALUES (2000, -1, -1, -5, -1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (2000, -1, -1, -5, -1)', 'Check constraint \'aa\' is violated'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 1, 500, -6, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (2, 1, 500, -6, 1)', 'Check constraint \'t_chk_3\' is violated'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 5, 2, 6, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (2, 5, 2, 6, 1)', 'Check constraint \'t_chk_4\' is violated'];
        yield 'declared in the session: INSERT INTO t VALUES (-10, 5, 6, 6, -1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (-10, 5, 6, 6, -1)', 'Check constraint \'t_chk_6\' is violated'];
        yield 'declared in the session: INSERT INTO t VALUES (-10, 5, 6, 6, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (-10, 5, 6, 6, 1)', ''];
        yield 'declared in the session: INSERT INTO t VALUES (2, NULL, NULL, NULL, NULL)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (2, NULL, NULL, NULL, NULL)', ''];
        yield 'declared in the session: UPDATE t SET a = -1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'UPDATE t SET a = -1', 'Check constraint \'t_chk_1\' is violated'];
        yield 'declared in the session: UPDATE t SET b = 1000' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'UPDATE t SET b = 1000', 'Check constraint \'t_chk_3\' is violated'];
        yield 'declared in the session: UPDATE t SET b = 6 WHERE id = 1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'UPDATE t SET b = 6 WHERE id = 1', ''];
        yield 'declared in the session: INSERT INTO t VALUES (1, 5, 50, 60, 1) ON DUPLICATE KEY UPDATE a = -5' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t VALUES (1, 5, 50, 60, 1) ON DUPLICATE KEY UPDATE a = -5', 'Check constraint \'t_chk_1\' is violated'];
        yield 'declared in the session: REPLACE INTO t VALUES (1, -5, 50, 60, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'REPLACE INTO t VALUES (1, -5, 50, 60, 1)', 'Check constraint \'t_chk_1\' is violated'];
        yield 'declared in the session: INSERT INTO t SELECT 3, -1, 50, 60, 1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'INSERT INTO t SELECT 3, -1, 50, 60, 1', 'Check constraint \'t_chk_1\' is violated'];
        yield 'declared in the session: ALTER TABLE t ADD CONSTRAINT w2 CHECK (id > 10)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t ADD CONSTRAINT w2 CHECK (id > 10)', 'Check constraint \'w2\' is violated'];
        yield 'declared in the session: ALTER TABLE t ADD CHECK (id > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t ADD CHECK (id > 0)', ''];
        yield 'declared in the session: ALTER TABLE t ADD COLUMN e INT DEFAULT 0 CHECK (e > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t ADD COLUMN e INT DEFAULT 0 CHECK (e > 0)', 'Check constraint \'t_chk_7\' is violated'];
        yield 'declared in the session: ALTER TABLE t ADD COLUMN e INT DEFAULT 1 CHECK (e > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t ADD COLUMN e INT DEFAULT 1 CHECK (e > 0)', ''];
        yield 'declared in the session: ALTER TABLE t DROP COLUMN d' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t DROP COLUMN d', ''];
        yield 'declared in the session: ALTER TABLE t DROP COLUMN a' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t DROP COLUMN a', 'Check constraint \'t_chk_4\' uses column \'a\''];
        yield 'declared in the session: ALTER TABLE t RENAME COLUMN d TO dd' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t RENAME COLUMN d TO dd', 'Check constraint \'t_chk_6\' uses column \'d\''];
        yield 'declared in the session: ALTER TABLE t DROP CHECK t_chk_1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t DROP CHECK t_chk_1', ''];
        yield 'declared in the session: ALTER TABLE t ADD CONSTRAINT T_CHK_1 CHECK (a > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CONSTRAINT zz CHECK (c > 0), CHECK (b > a), CONSTRAINT aa CHECK (id < 1000), CHECK (id > -5) NOT ENFORCED, d INT CHECK (d > 0))', 'INSERT INTO t VALUES (1, 5, 50, 60, 1)'], 'ALTER TABLE t ADD CONSTRAINT T_CHK_1 CHECK (a > 0)', 'Duplicate check constraint name \'T_CHK_1\''];
        yield 'numbered after a dropped check: INSERT INTO t VALUES (2, 20)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0))', 'INSERT INTO t VALUES (1, 1)', 'ALTER TABLE t ADD CHECK (a < 10)', 'ALTER TABLE t DROP CHECK t_chk_1'], 'INSERT INTO t VALUES (2, 20)', 'Check constraint \'t_chk_2\' is violated'];
        yield 'numbered after a dropped check: INSERT INTO t VALUES (2, -1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0))', 'INSERT INTO t VALUES (1, 1)', 'ALTER TABLE t ADD CHECK (a < 10)', 'ALTER TABLE t DROP CHECK t_chk_1'], 'INSERT INTO t VALUES (2, -1)', ''];
        yield 'numbered after a dropped check: ALTER TABLE t ADD CHECK (a <> 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0))', 'INSERT INTO t VALUES (1, 1)', 'ALTER TABLE t ADD CHECK (a < 10)', 'ALTER TABLE t DROP CHECK t_chk_1'], 'ALTER TABLE t ADD CHECK (a <> 1)', 'Check constraint \'t_chk_3\' is violated'];
        yield 'read from the database: INSERT INTO t VALUES (3, -1, \'a\')' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'INSERT INTO t VALUES (3, -1, \'a\')', 'Check constraint \'t_chk_1\' is violated'];
        yield 'read from the database: UPDATE t SET qty = -1 WHERE id = 2' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'UPDATE t SET qty = -1 WHERE id = 2', 'Check constraint \'t_chk_1\' is violated'];
        yield 'read from the database: UPDATE t SET qty = qty - 5' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'UPDATE t SET qty = qty - 5', ''];
        yield 'read from the database: INSERT INTO t VALUES (3, 100, \'a\')' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'INSERT INTO t VALUES (3, 100, \'a\')', ''];
        yield 'read from the database: INSERT INTO t VALUES (3, 1, \'c\')' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'INSERT INTO t VALUES (3, 1, \'c\')', 'Check constraint \'t_chk_2\' is violated'];
        yield 'read from the database: INSERT INTO t VALUES (3, 1, NULL)' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT q2 CHECK (qty < 50) NOT ENFORCED, s VARCHAR(10) CHECK (s IN (\'a\', \'b\')))'], ['INSERT INTO t VALUES (1, 5, \'a\'), (2, 5, \'b\')'], 'INSERT INTO t VALUES (3, 1, NULL)', ''];
        yield 'copied by LIKE: INSERT INTO t VALUES (1)' => [[], ['CREATE TABLE s (a INT, CONSTRAINT zz CHECK (a <> 1), CONSTRAINT aa CHECK (a <> 2), CONSTRAINT B CHECK (a <> 3), CHECK (a <> 4) NOT ENFORCED)', 'CREATE TABLE t LIKE s'], 'INSERT INTO t VALUES (1)', 'Check constraint \'t_chk_4\' is violated'];
        yield 'copied by LIKE: INSERT INTO t VALUES (2)' => [[], ['CREATE TABLE s (a INT, CONSTRAINT zz CHECK (a <> 1), CONSTRAINT aa CHECK (a <> 2), CONSTRAINT B CHECK (a <> 3), CHECK (a <> 4) NOT ENFORCED)', 'CREATE TABLE t LIKE s'], 'INSERT INTO t VALUES (2)', 'Check constraint \'t_chk_1\' is violated'];
        yield 'copied by LIKE: INSERT INTO t VALUES (3)' => [[], ['CREATE TABLE s (a INT, CONSTRAINT zz CHECK (a <> 1), CONSTRAINT aa CHECK (a <> 2), CONSTRAINT B CHECK (a <> 3), CHECK (a <> 4) NOT ENFORCED)', 'CREATE TABLE t LIKE s'], 'INSERT INTO t VALUES (3)', 'Check constraint \'t_chk_2\' is violated'];
        yield 'copied by LIKE: INSERT INTO t VALUES (4)' => [[], ['CREATE TABLE s (a INT, CONSTRAINT zz CHECK (a <> 1), CONSTRAINT aa CHECK (a <> 2), CONSTRAINT B CHECK (a <> 3), CHECK (a <> 4) NOT ENFORCED)', 'CREATE TABLE t LIKE s'], 'INSERT INTO t VALUES (4)', ''];
        yield 'named twice: CREATE TABLE t (a INT CHECK (a>0), CONSTRAINT t_chk_1 CHECK (a<9))' => [[], [], 'CREATE TABLE t (a INT CHECK (a>0), CONSTRAINT t_chk_1 CHECK (a<9))', 'Duplicate check constraint name \'t_chk_1\''];
        yield 'named twice: CREATE TABLE t (a INT, CONSTRAINT t_chk_1 CHECK (a<9), CHECK (a>0))' => [[], [], 'CREATE TABLE t (a INT, CONSTRAINT t_chk_1 CHECK (a<9), CHECK (a>0))', 'Duplicate check constraint name \'t_chk_1\''];
        yield 'named twice: CREATE TABLE t (a INT, CONSTRAINT x CHECK (a>0), CONSTRAINT X CHECK (a<9))' => [[], [], 'CREATE TABLE t (a INT, CONSTRAINT x CHECK (a>0), CONSTRAINT X CHECK (a<9))', 'Duplicate check constraint name \'X\''];
        yield 'renamed with the table: INSERT INTO t VALUES (-1)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT s_chk_x CHECK (a < 9), CONSTRAINT S_CHK_5 CHECK (a <> 5))', 'ALTER TABLE s RENAME TO t'], 'INSERT INTO t VALUES (-1)', 'Check constraint \'t_chk_1\' is violated'];
        yield 'renamed with the table: INSERT INTO t VALUES (10)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT s_chk_x CHECK (a < 9), CONSTRAINT S_CHK_5 CHECK (a <> 5))', 'ALTER TABLE s RENAME TO t'], 'INSERT INTO t VALUES (10)', 'Check constraint \'t_chk_x\' is violated'];
        yield 'renamed with the table: INSERT INTO t VALUES (5)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT s_chk_x CHECK (a < 9), CONSTRAINT S_CHK_5 CHECK (a <> 5))', 'ALTER TABLE s RENAME TO t'], 'INSERT INTO t VALUES (5)', 'Check constraint \'S_CHK_5\' is violated'];
    }

    /**
     * @param list<string> $physical
     * @param list<string> $setup
     */
    #[DataProvider('providerStatements')]
    public function testZtdRefusesWhatMySqlRefuses(array $physical, array $setup, string $sql, string $refusal): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $native->exec(sprintf('CREATE DATABASE `%s`', $nativeDatabase));
        $native->exec(sprintf('USE `%s`', $nativeDatabase));
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw->exec(sprintf('CREATE DATABASE `%s`', $ztdDatabase));
        $raw->exec(sprintf('USE `%s`', $ztdDatabase));

        try {
            array_map(static fn (string $statement): int|false => $native->exec($statement), [...$physical, ...$setup]);
            $nativeRefusal = Failure::of($native, $sql);
            $expectedRows = PostgreSqlParity::outcome($native, 'SELECT * FROM t');

            array_map(static fn (string $statement): int|false => $raw->exec($statement), $physical);
            $ztd = ZtdPdo::fromPdo($raw);
            array_map(static fn (string $statement): int|false => $ztd->exec($statement), $setup);
            $ztdRefusal = Failure::of($ztd, $sql);
            $actualRows = PostgreSqlParity::outcome($ztd, 'SELECT * FROM t');
            $physicalRows = PostgreSqlParity::outcome($raw, 'SELECT * FROM t');
        } finally {
            $native->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $nativeDatabase));
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $ztdDatabase));
        }

        self::assertStringContainsString($refusal, $nativeRefusal);
        self::assertStringContainsString($refusal, $ztdRefusal);
        self::assertSame($nativeRefusal === '', $ztdRefusal === '');
        self::assertSame($expectedRows, $actualRows);
        self::assertContains($physicalRows, [['rows', []], ['error', 'failed']]);
    }
}
