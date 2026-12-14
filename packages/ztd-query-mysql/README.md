# ZTD Query MySQL

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/ztd-query-mysql.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/ztd-query-mysql)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-ztd--query--mysql-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/ztd-query-mysql/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

ZTD Query is a Zero Table Dependency testing library for PHP: it runs the SQL of an application on a real database engine without reading or writing any physical table. Before a query reaches the database, every table it references is replaced by a CTE holding the rows the test has written, and every INSERT, UPDATE, and DELETE is turned into a SELECT whose result is kept in the session, so later queries see the change. Tests therefore need no migrations, seeding, or cleanup, and they can run in parallel against one empty database. This package is the MySQL platform: it reads MySQL statements, rewrites them, and keeps track of the tables the session defines. Use it through the PDO or mysqli adapter.

## Requirements

- PHP 8.1+
- MySQL 8.0–9.1

## Installation

With PDO:

```bash
composer require --dev k-kinzal/ztd-query-pdo-adapter k-kinzal/ztd-query-mysql
```

With mysqli:

```bash
composer require --dev k-kinzal/ztd-query-mysqli-adapter k-kinzal/ztd-query-mysql
```

## Usage

`ZtdPdo` extends `PDO`, so it can be passed wherever the application expects a PDO connection. Tables are created and filled through the same connection; they exist only in the session.

```php
use PDO;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

final class UserQueryTest extends TestCase
{
    public function testSelectsActiveUsers(): void
    {
        $pdo = new ZtdPdo('mysql:host=127.0.0.1;dbname=test', 'root', 'root');
        $pdo->exec('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL, active BOOLEAN NOT NULL)');
        $pdo->exec("INSERT INTO users (id, name, active) VALUES (1, 'Alice', TRUE), (2, 'Bob', FALSE)");

        $statement = $pdo->prepare('SELECT name FROM users WHERE active = ? ORDER BY id');
        $statement->execute([1]);

        self::assertSame(['Alice'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }
}
```

`ZtdPdo::fromPdo($pdo)` wraps an existing connection instead of opening a new one, and `disableZtd()` and `enableZtd()` switch between the physical database and the session.

## Configuration

```php
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;

$config = new ZtdConfig(
    // Unsupported statements: Exception (default), Notice, or Ignore
    unsupportedBehavior: UnsupportedSqlBehavior::Exception,

    // Tables the session does not know: Passthrough to the database (default), or Exception
    unknownSchemaBehavior: UnknownSchemaBehavior::Exception,

    // Per-statement overrides of unsupportedBehavior; the first matching rule wins
    behaviorRules: [
        'CREATE INDEX' => UnsupportedSqlBehavior::Ignore,       // case-insensitive prefix
        '/^SET\s+/i' => UnsupportedSqlBehavior::Notice,          // regular expression
    ],
);

$pdo = new ZtdPdo($dsn, $user, $password, config: $config);
```

`Ignore` skips the statement, `Notice` skips it and raises a PHP notice, and `Exception` throws an exception.

## SQL Support

| Statement | MySQL |
|-----------|-------|
| SELECT, including joins, grouping, set operations, subqueries, CTEs, recursive CTEs, and window functions | Supported |
| INSERT with VALUES or SELECT | Supported |
| Upsert | `ON DUPLICATE KEY UPDATE`, `INSERT IGNORE`, `REPLACE` |
| UPDATE and DELETE | Supported, including multi-table forms and `ORDER BY ... LIMIT` |
| `RETURNING` | – |
| TRUNCATE | Supported |
| LOAD DATA | `LOCAL INFILE` only: without `LOCAL` the server reads a file of its own, which ZTD cannot read, so it is unsupported |
| CREATE TABLE, DROP TABLE | Supported |
| ALTER TABLE | Supported |
| BEGIN, COMMIT, ROLLBACK | Applied to the session: ROLLBACK discards the writes made since BEGIN |
| Views, indexes, routines, triggers, SET, and server or user administration | Unsupported |

Statements are read with the MySQL grammar of the connected server's version, under its session `sql_mode` (`ANSI_QUOTES`, for example, makes double-quoted text an identifier), so a statement the server would not parse is not rewritten either.

The tables ZTD holds belong to a database, and a statement reads and writes those of the connection's current database: after `USE` (which runs on the server) or `mysqli::select_db()`, it sees the tables of the database switched to, and the tables of the previous one are kept for when the connection switches back. A table qualified with another database, such as `other.users`, is not one of them: when the session holds a table of that name in that database, the statement is refused as unsupported, as is a statement that creates a table in another database; otherwise the table is unknown to the session, and `unknownSchemaBehavior` decides what happens. When the connection has no current database, a table qualified with any database is the held table of that name.

Unsupported statements are handled as configured by `unsupportedBehavior`. The full specification is in [docs/spec.md](docs/spec.md).

## License

MIT License. See [LICENSE](LICENSE) for details.
