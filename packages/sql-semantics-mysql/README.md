# SQL Semantics for MySQL

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics-mysql.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics-mysql)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics--mysql-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics-mysql/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics for MySQL adds MySQL support to [SQL Semantics](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md): lossless CST parsing of the official MySQL grammars with 100% production coverage (4,920/4,920 productions across all 9 releases from MySQL 5.6.51 through 9.1.0, zero `Opaque` nodes), `sql_mode`-aware lexical analysis, MySQL table/column/CTE/`VALUES ROW(...)`/`JSON_TABLE`/multi-table DML binding, DDL schema effects, and span-anchored semantic analysis. No database connection is required.

## Requirements

- PHP 8.1+
- No PHP extension

## Support Syntax

The following grammar releases are supported. Pass the version tag, or the version number alone, as the first argument of `Semantics`; omitting it selects the default.

| Version | Version tag | Default |
|---------|-------------|---------|
| 5.6.51 | `mysql-5.6.51` | |
| 5.7.44 | `mysql-5.7.44` | |
| 8.0.44 | `mysql-8.0.44` | |
| 8.1.0 | `mysql-8.1.0` | |
| 8.2.0 | `mysql-8.2.0` | |
| 8.3.0 | `mysql-8.3.0` | |
| 8.4.7 | `mysql-8.4.7` | Yes |
| 9.0.1 | `mysql-9.0.1` | |
| 9.1.0 | `mysql-9.1.0` | |

## Installation

```bash
composer require k-kinzal/sql-semantics-mysql
```

## Usage

```php
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\TypeCategory;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INT NOT NULL PRIMARY KEY, name VARCHAR(40))');
$stmt = $semantics->analyze('select id, upper(name) as label from users where id > 10', [$users]);

$stmt->toString();                       // => 'select id, upper(name) as label from users where id > 10'
$stmt->field('label')?->type->category;  // => TypeCategory::Text
$stmt->field('id')?->nullability;        // => Nullability::NonNull
$semantics->analyze('SELECT missing FROM users', [$users]); // throws SemanticException
```

See the [SQL Semantics documentation](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md) for the shared `Statement` model, `AnalysisContext`, lossless CST preservation, and guarantees.

### Releases

Each release is parsed with its own pinned grammar and keyword artifacts, and version comments (`/*!80000 ... */`) are interpreted according to the selected release:

```php
use SqlSemantics\Platform\MySql\Semantics;

(new Semantics('8.0.44'))->profile()->grammar->value; // => 'mysql-8.0.44'
(new Semantics('mysql-8.4.7'))->analyze('SELECT /*!80000 1 + */ 2 AS n')->field('n')?->name; // => 'n'
```

### Session Modes

Five `sql_mode` settings affect tokenization: `ANSI_QUOTES`, `PIPES_AS_CONCAT`, `HIGH_NOT_PRECEDENCE`, `NO_BACKSLASH_ESCAPES`, and `IGNORE_SPACE`. Pass a `Mode` as the second argument of `Semantics`. `Mode::fromString()` accepts a `@@SESSION.sql_mode` string (including composite modes such as `ANSI`) and retains the five lexical flags.

```php
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Semantics;

Mode::fromString('STRICT_TRANS_TABLES,ansi_quotes')->toString(); // => 'ANSI_QUOTES'
Mode::fromString('ANSI')->toString(); // => 'ANSI_QUOTES,PIPES_AS_CONCAT,IGNORE_SPACE'

$ansi = new Semantics(null, Mode::fromString('ANSI_QUOTES'));
$ansi->analyze('SELECT "order" FROM t')->fields()[0]->name; // => 'order'
```

The mode is part of the `LanguageProfile`; contexts or declarations from a different mode are rejected with `InvalidArgumentException`.

### Current Database

MySQL searches unqualified table names in a single current database. Name it with `SearchPath`; without one, the default schema is `(current)`.

```php
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics(null, null, ParameterStyle::Native, new SearchPath('shop'));
$users = $semantics->analyze('CREATE TABLE users (id INT)');
$stmt = $semantics->analyze('SELECT id FROM shop.users', [$users]);

$stmt->tableReferences()[0]->resolution; // => TableResolutionKind::Declared
new Semantics(null, null, ParameterStyle::Native, new SearchPath('shop', 'other')); // throws InvalidArgumentException
```

A column reference may name the database too (`shop.users.id`). The database must be the one the table belongs to: its own qualifier, else the current database. For a CTE or a derived table, releases before 9.1 ignore the database, and 9.1 rejects any.

```php
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics('9.1.0', null, ParameterStyle::Native, new SearchPath('shop'));
$users = $semantics->analyze('CREATE TABLE users (id INT)');

$semantics->analyze('SELECT shop.u.id FROM users u', [$users])->hasErrors(); // => false
$semantics->inspect('SELECT other.users.id FROM users', [$users])->hasErrors(); // => true
```

### Parameters

`ParameterStyle::Native` reads `?` markers. `ParameterStyle::Named` also accepts `:name` markers (as used by PDO). Every placeholder is recorded in `$statement->parameters()` with its exact source `Span`.

```php
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Semantics;

$named = new Semantics(null, null, ParameterStyle::Named);
$named->analyze('SELECT :id, ?')->parameters()[0]->name; // => 'id'
(new Semantics())->analyze('SELECT :id'); // throws AnalysisException
```

### Names, Result Columns, and Modern MySQL Features

- Table and database names are compared case-sensitively (`lower_case_table_names=0`). Column names and output field names are compared ASCII case-insensitively.
- Unaliased select items preserve MySQL's column naming (column name for bare/qualified column references; exact expression text otherwise).
- MySQL 8.0+ constructs — including `WITH` / `WITH RECURSIVE` CTEs, `LATERAL` derived tables, `VALUES ROW(...)` (`column_0`, `column_1`, ...), `TABLE t`, `JSON_TABLE(...) COLUMNS(...)`, window clauses, `INSERT ... ON DUPLICATE KEY UPDATE`, `REPLACE`, and multi-table `UPDATE`/`DELETE` — are bound with exact source spans.
- `JSON_TABLE(...) AS j` is a relation named by its alias wherever it appears: at the top level, in a CTE, in a derived table, or in a subquery. Its columns are those of its `COLUMNS` clause, with the columns of each `NESTED PATH` in place; a `FOR ORDINALITY` column is a `BIGINT` and the others have their declared type. So `j.v` binds, and a column the clause does not declare is reported with `DiagnosticCode::UnknownColumn`. Its JSON argument, like the subquery of a `LATERAL` derived table, may read the tables before it in the `FROM` clause, the left side of a `JOIN` included.
- `CREATE TABLE` and `CREATE VIEW` produce `TableDeclaration`s (marking `GENERATED ALWAYS AS (...)` columns with `$generated === true`), and `Semantics::apply($ddlStatement, $context)` applies DDL `SchemaEffect`s immutably.
- In `CREATE TABLE`, generated-column expressions and `CHECK` constraints are bound against the columns of the table being created. MySQL 5.6 and 5.7 parse `CHECK` and ignore it, so it is not bound there. The columns of a `PRIMARY KEY`, `UNIQUE`, `INDEX`, `FULLTEXT`, or `SPATIAL` key and of a `FOREIGN KEY` are bound to the table too, and one the table lacks is reported with `DiagnosticCode::UnknownColumn`, as MySQL rejects it (error 1072); they are not checked in `CREATE TABLE ... AS SELECT`, whose query supplies columns. The table named by `REFERENCES` is recorded as a table reference without a diagnostic, because whether a missing one is an error depends on the session's `foreign_key_checks`.
- The row alias of `INSERT ... VALUES (...) AS new [(a, b)]` and `INSERT ... SET ... AS new` (MySQL 8.0.19 and later) names the incoming row in `ON DUPLICATE KEY UPDATE`. Its columns are the inserted columns, renamed by the column aliases at their positions, and a reference to one, `new.value` or `b`, binds to the target column it inserts; `UpsertClause::$rowAlias` and `$rowAliasColumns` record the alias. As in MySQL, an unqualified name that both the target and the row alias have is ambiguous, and the argument of `VALUES(col)` names a column of the target.
- `ALTER TABLE` gives one `SchemaEffect` describing every item that changes the columns, the primary key or the named keys and constraints: added, dropped, renamed and redefined (`MODIFY`, `CHANGE`) columns, default changes, `FIRST` and `AFTER` placements, the added and dropped primary key, the added unique constraints, foreign keys and checks, and the names of dropped keys and constraints; `Semantics::apply()` yields the table MySQL would have. Index-only items (`ADD INDEX`, `ADD FULLTEXT`, `RENAME INDEX`, `ALTER INDEX`) and table options leave no trace in the effect. When the table is declared, a column the statement modifies, changes, alters, drops, renames or places after, or that a key it adds names, is bound, and one the table lacks is reported with `DiagnosticCode::UnknownColumn`; a column the table would have twice is reported with `DiagnosticCode::DuplicateColumn`.
- `LOAD DATA` and `LOAD XML` keep their statement kind (`ObjectCommand`, or `Admin` for the MySQL 5.6 and 5.7 grammars) and write no `WriteClause`, but the table named by `INTO TABLE` is a table reference with `$writeTarget === true`, and the column list and the `SET` assignments bind to its columns. User variables (`@v`) in the column list are not columns.
- In a multi-table `UPDATE` or `DELETE`, only the tables the statement writes are write targets, and only their `TableReference::$writeTarget` is `true`.
- A CTE or derived table named as the target of an `UPDATE` or `DELETE` is reported with `DiagnosticCode::NonUpdatableTarget`, as MySQL rejects it (error 1288), and is not a write target.
- A target of a multi-table `DELETE` (`DELETE t1, t2 FROM ...`, `DELETE FROM t1, t2 USING ...`) names a table of its `FROM` or `USING` clause, as MySQL matches it: a table with an alias, a CTE, a derived table or a `JSON_TABLE` by its alias, and only by a target that names no database; a table without an alias by its name in its database, the current one when none is named. A target that names no table of the clause is reported with `DiagnosticCode::UnknownDeleteTarget`, as MySQL rejects it (error 1109, `Unknown table 'x' in MULTI DELETE`), and one listed twice or naming two tables with `DiagnosticCode::DuplicateAlias` (error 1066). Neither is a write target. A table of a subquery or a CTE the statement does not read in its `FROM` clause is not a table of the clause.
- A column name repeated in a `CREATE TABLE`, a view, a derived table, a CTE, or an `INSERT` column list is reported with `DiagnosticCode::DuplicateColumn`. Assigning one column twice in an `UPDATE` is accepted, as MySQL does.
- MySQL resolves a CTE only when the statement reads it, so the diagnostics inside a CTE the statement never reads are warnings.
- A CTE may have a zero-length name (``WITH `` AS (SELECT 1) SELECT 2``), as MySQL accepts it: its `CteDefinition::$name` and the label of its `CommonTable` scope are `''`.

```php
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INT, name VARCHAR(10))');

$semantics->inspect("WITH c AS (SELECT id, name FROM users) UPDATE c SET name = 'x'", [$users])->diagnostics()[0]->code; // => DiagnosticCode::NonUpdatableTarget
$semantics->inspect('DELETE users FROM users AS u', [$users])->diagnostics()[0]->code; // => DiagnosticCode::UnknownDeleteTarget
$semantics->inspect('INSERT INTO users (id, id) VALUES (1, 2)', [$users])->diagnostics()[0]->code; // => DiagnosticCode::DuplicateColumn
$semantics->analyze('WITH c AS (SELECT nosuch FROM users) SELECT 1', [$users])->hasErrors(); // => false
```

## Limitations

- Table and database names are compared case-sensitively (`lower_case_table_names=0`); `lower_case_table_names` settings 1 and 2 are not modeled.
- Column names are compared ASCII case-insensitively (non-ASCII Unicode case-folding is not applied).
- Optimizer hints (`/*+ ... */`) are preserved verbatim in the CST (`toString()`), and are not interpreted semantically.
- View updatability, foreign-key storage-engine checks, triggers, and stored routines are outside static analysis.

See [Guarantees](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/guarantees.md) for limitations that apply to all databases.

## License

MIT License. See [LICENSE](LICENSE) for details.
