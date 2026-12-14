# ZTD Query MySQLi Adapter

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/ztd-query-mysqli-adapter.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/ztd-query-mysqli-adapter)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-ztd--query--mysqli--adapter-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/ztd-query-mysqli-adapter/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

ZTD Query is a Zero Table Dependency testing library for PHP: it runs the SQL of an application on a real database engine without reading or writing any physical table. Before a query reaches the database, every table it references is replaced by a CTE holding the rows the test has written, and every INSERT, UPDATE, and DELETE is turned into a SELECT whose result is kept in the session, so later queries see the change. Tests therefore need no migrations, seeding, or cleanup, and they can run in parallel against one empty database. This package is the mysqli adapter: `ZtdMysqli` extends `mysqli` and applies ZTD to every query it runs on MySQL.

## Requirements

- PHP 8.1+ with the mysqli extension
- MySQL 8.0–9.1

## Installation

MySQL:

```bash
composer require --dev k-kinzal/ztd-query-mysqli-adapter k-kinzal/ztd-query-mysql
```

## Usage

`ZtdMysqli` extends `mysqli`, so it can be passed wherever the application expects a mysqli connection. Tables are created and filled through the same connection; they exist only in the session.

```php
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

final class UserQueryTest extends TestCase
{
    public function testSelectsActiveUsers(): void
    {
        $mysqli = new ZtdMysqli('127.0.0.1', 'root', 'root', 'test');
        $mysqli->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL, active BOOLEAN NOT NULL)');
        $mysqli->query("INSERT INTO users (id, name, active) VALUES (1, 'Alice', TRUE), (2, 'Bob', FALSE)");

        $result = $mysqli->execute_query('SELECT name FROM users WHERE active = ? ORDER BY id', [1]);

        self::assertSame([['name' => 'Alice']], $result->fetch_all(MYSQLI_ASSOC));
    }
}
```

`ZtdMysqli::fromMysqli($mysqli)` wraps an existing connection instead of opening a new one, and `disableZtd()` and `enableZtd()` switch between the physical database and the session. A `ZtdMysqli` created with connection arguments, or connected with `real_connect()`, is itself the connection, so its properties (`errno`, `error`, `sqlstate`, `field_count`, `server_info`, ...) and those of its statements are the native ones; the wrapper `fromMysqli()` returns is not connected itself, so read them on the connection it wraps. The properties describe the SQL ZTD sent: after a simulated write, `affected_rows`, `insert_id`, `field_count` and `info` describe the SELECT that read the write's rows back. Read the number of rows a simulated write affected with `lastAffectedRows()`.

ZTD reads a session table from a CTE, and the server describes a CTE's columns by the values it holds. The result of `query()`, or of `store_result()` and `use_result()` after `real_query()` or `multi_query()`, reports in `fetch_fields()`, `fetch_field_direct()` and `fetch_field()` a column read as it is from a session table as MySQL reports the table's column: its type, length, flags, decimals, table and database. A session table does not keep its plain indexes, its columns' collations or `ON UPDATE` clauses, so the flags those give a column (`MULTIPLE_KEY` and `PART_KEY` of a non-unique index, `BINARY`, `ON_UPDATE_NOW`) are not reported. The server's metadata for the CTE is reported instead for a column computed from the table's columns, by the procedural `mysqli_fetch_field*()` functions, and for the result of a prepared statement (`mysqli_stmt::result_metadata()`, `mysqli_stmt::get_result()` and `execute_query()`), which mysqli builds from the statement itself: there an `INT` or a `BOOLEAN` column is `LONGLONG`, the length of a character column follows the values it holds, `NOT_NULL` is not the column's, and there is no key flag, table or database.

`query()` and `real_query()` send the rewritten SQL over the text protocol, as mysqli does, so a statement the prepared-statement protocol refuses, such as `SHOW WARNINGS`, runs as it would natively, and the values of a result have the same types. A simulated write answers `true`, and after `real_query()` a read's result is taken with `store_result()` or `use_result()`. A query sent with `MYSQLI_ASYNC` is reaped with `reap_async_query()`, and a simulated write is applied to the session then. `mysqli_poll()` polls a `ZtdMysqli` that is itself the connection; poll the wrapper `fromMysqli()` returns with `ZtdMysqli::poll()`, which polls the connection it wraps.

`multi_query()` runs its statements one at a time: the first at once, and each of the rest when `next_result()` moves to it, so every statement sees the writes of the ones before it. A statement prepared through `stmt_init()` and `mysqli_stmt::prepare()` runs against the session as one from `prepare()` does. `new ZtdMysqli()` without connection arguments leaves the connection unconnected, as `mysqli_init()` does, so `options()` can be set before `real_connect()`; the schema is read the first time ZTD is used.

## Configuration

```php
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;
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

$mysqli = new ZtdMysqli($host, $user, $password, $database, config: $config);
```

`Ignore` skips the statement, `Notice` skips it and raises a PHP notice, and `Exception` throws an exception, except that SQL ZTD cannot parse fails as MySQL fails a syntax error, in the mode `mysqli_report()` set.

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

Unsupported statements are handled as configured by `unsupportedBehavior`. The full specification is in [ztd-query-mysql](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/ztd-query-mysql/docs/spec.md).

## License

MIT License. See [LICENSE](LICENSE) for details.
