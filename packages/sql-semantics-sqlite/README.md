# SQL Semantics for SQLite

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics-sqlite.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics-sqlite)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics--sqlite-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics-sqlite/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics for SQLite adds SQLite support to [SQL Semantics](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md): lossless CST parsing of the official SQLite grammar with 100% production coverage (409/409 productions, zero `Opaque` nodes), SQLite name resolution, affinity/type inference, CTE and `RETURNING` binding, DDL schema effects, and span-anchored semantic analysis. No database connection or `sqlite3`/`pdo_sqlite` extension is required.

## Requirements

- PHP 8.1+
- No PHP extension; the `sqlite3` and `pdo_sqlite` extensions are not used

## Support Syntax

The following grammar release is supported. Pass the version tag as the first argument of `Semantics`; omitting it selects the default.

| Version | Version tag | Default |
|---------|-------------|---------|
| 3.47.2 | `sqlite-3.47.2` | Yes |

A version may be written with or without the `sqlite-` prefix (`3.47.2` or `sqlite-3.47.2`).

## Installation

```bash
composer require k-kinzal/sql-semantics-sqlite
```

## Usage

```php
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\StatementKind;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT)');
$insert = $semantics->analyze("insert or replace into users (id, name) values (1, 'Alice') returning id", [$users]);

$insert->kind();                  // => StatementKind::Replace
$insert->toString();              // => "insert or replace into users (id, name) values (1, 'Alice') returning id"
$insert->writeTargets()[0]->kind; // => WriteKind::Replace
$insert->field('id')?->nullability; // => Nullability::NonNull
$semantics->analyze('INSERT INTO users (id) VALUES (1, 2)', [$users]); // throws SemanticException
```

See the [SQL Semantics documentation](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md) for the shared `Statement` model, `AnalysisContext`, lossless CST preservation, and guarantees.

### Types and Affinity

Declared column types preserve their SQLite type text in `TypeHint::$declaredType`, as SQLite records it: the text as written, without the quotes around a quoted type name (`VARCHAR(10)`, `decimal ( 10, 2 )`, `"my type"` → `my type`). They map to portable `TypeCategory` values following SQLite type affinity rules (`INTEGER` / `INT` → `Integer`, `CHAR` / `CLOB` / `TEXT` → `Text`, `BLOB` → `Binary`, `REAL` / `FLOA` / `DOUB` → `Float`, numeric → `Numeric`).

```php
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\TypeCategory;

$semantics = new Semantics();
$table = $semantics->analyze('CREATE TABLE t (a VARCHAR(10), b INTEGER, c REAL)')->declarations()[0];

$table->columns[0]->type->category; // => TypeCategory::Text
$table->columns[1]->type->category; // => TypeCategory::Integer
$table->columns[2]->type->category; // => TypeCategory::Float
$table->columns[0]->type->declaredType; // => 'VARCHAR(10)'
```

### Names and Implicit Columns

- Relation, schema, column, and output field names are compared ASCII case-insensitively.
- `CREATE TABLE` declarations expose SQLite's implicit pseudo-columns (`rowid`, `_rowid_`, `oid`) unless declared `WITHOUT ROWID`, resolving as `ColumnResolutionKind::Implicit` without appearing in `SELECT *`.
- Unaliased result columns preserve SQLite's expression naming (column name for bare/qualified column references; exact expression text otherwise).

```php
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

$stmt = $semantics->analyze('SELECT rowid, NAME FROM USERS', [$users]);
$stmt->columnReferences()[0]->resolution; // => ColumnResolutionKind::Implicit
$stmt->field('name')?->sourceColumn === $users->declarations()[0]->columns[1]; // => true
```

- A bare `TRUE` or `FALSE` names a column only when a visible relation declares a column of that name; otherwise it is a boolean literal, even when a table of an open context could have such a column.
- A column reference may name the schema too (`main.users.id`). It names a table, aliased or not, in the schema the table belongs to; a CTE or a derived table cannot be named with a schema.
- A column name repeated in a `CREATE TABLE` column list is reported with `DiagnosticCode::DuplicateColumn`. SQLite accepts repeated names in views, derived tables, CTEs, `INSERT` column lists, and `UPDATE` assignments, and so does the analysis.
- SQLite resolves a CTE only when the statement reads it, so the diagnostics inside a CTE the statement never reads are warnings.

```php
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY)');

$semantics->analyze('SELECT main.u.id FROM users u', [$users])->hasErrors(); // => false
$semantics->inspect('SELECT temp.users.id FROM users', [$users])->hasErrors(); // => true
$semantics->analyze('SELECT TRUE FROM unknown_table')->columnReferences(); // => []
```

### Search Path

SQLite searches unqualified table names in `temp`, then `main`, then any attached schemas supplied in `SearchPath` (a `SearchPath` must start with `main`).

```php
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Contract\SearchPath;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics(null, null, ParameterStyle::Native, new SearchPath('main', 'archive'));
$semantics->context()->catalog->searchPath; // => ['temp', 'main', 'archive']
```

### Parameters

SQLite natively reads `?`, `?NNN`, `:name`, `@name`, and `$name` parameter markers, recording each in `$statement->parameters()` with its exact source `Span`, `ParameterKind`, `raw` spelling, and 1-based ordinal or name.

```php
use SqlSemantics\Platform\Sqlite\Semantics;

$stmt = (new Semantics())->analyze('SELECT ?, ?2, :name, @tag, $id');
count($stmt->parameters()); // => 5
```

### Views and Generated Columns

- `CREATE VIEW` declares a `RelationKind::View` whose columns are derived from its defining query when base tables are declared.
- Columns with `GENERATED ALWAYS AS (...)` / `AS (...)` are marked `ColumnDeclaration::$generated === true`.
- `Semantics::apply($ddlStatement, $context)` applies DDL `SchemaEffect`s (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP TABLE`, `DROP VIEW`, `CREATE INDEX`, `DROP INDEX`) immutably to produce a new `AnalysisContext`.

## Limitations

- `INSERT`, `UPDATE`, and `DELETE` on a view are not rejected because writability depends on `INSTEAD OF` triggers, which contexts do not store.
- Virtual table module-specific restrictions and application-defined SQL functions are outside static analysis.
- A `SearchPath` must start with `main`.
- SQLite accepts a zero-length name (`""`) for a table, view, index, common table expression or column, but the model names each of them, so `inspect()` and `analyze()` throw `AnalysisException` for such a statement. A zero-length alias is accepted.
- A term of the `ORDER BY` of a compound `SELECT` names a column of the compound result, so it produces no column reference. As in SQLite, the term must be a column number, the alias of a result column of any branch, or an expression equal to a result expression of a branch; otherwise the statement gets an `UnknownColumn` or `InvalidOrdinal` diagnostic.

See [Guarantees](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/guarantees.md) for limitations that apply to all databases.

## License

MIT License. See [LICENSE](LICENSE) for details.
