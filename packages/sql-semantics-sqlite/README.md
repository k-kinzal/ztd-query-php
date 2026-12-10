# SQL Semantics for SQLite

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics-sqlite.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics-sqlite)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics--sqlite-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics-sqlite/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics for SQLite adds SQLite support to [SQL Semantics](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md): lossless CST parsing of the official SQLite grammar with 100% production coverage (409/409 productions, zero `Opaque` nodes), SQLite name resolution, affinity/type inference, CTE and `RETURNING` binding, DDL schema effects, and span-anchored semantic overlays. No database connection or `sqlite3`/`pdo_sqlite` extension is required.

## Requirements

- PHP 8.1+
- No PHP extension; the `sqlite3` and `pdo_sqlite` extensions are not used

## Support Syntax

The following grammar release is supported. Pass the version tag as the first argument of `Semantics`; omitting it selects the default.

| Version | Version tag | Default |
|---------|-------------|---------|
| 3.47.2 | `sqlite-3.47.2` | Yes |

## Installation

```bash
composer require k-kinzal/sql-semantics-sqlite
```

## Usage

```php
use SqlSemantics\Overlay\Binding\WriteKind;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT)');
$insert = $semantics->analyze("insert or replace into users (id, name) values (1, 'Alice') returning id", [$users]);

$insert->overlay()->kind;                  // => StatementKind::Insert
$insert->toString();                       // => "insert or replace into users (id, name) values (1, 'Alice') returning id"
$insert->overlay()->writeTargets[0]->kind; // => WriteKind::Insert
$insert->field('id')?->nullability;        // => Nullability::NonNull
$semantics->analyze('INSERT INTO users (id) VALUES (1, 2)', [$users]); // throws SemanticException
```

See the [SQL Semantics documentation](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md) for the shared `Overlay` model, `AnalysisContext`, lossless CST preservation, and guarantees.

### Types and Affinity

Declared column types preserve their SQLite type text in `TypeHint::$declaredType` and map to portable `TypeCategory` values following SQLite type affinity rules (`INTEGER` / `INT` → `Integer`, `CHAR` / `CLOB` / `TEXT` → `Text`, `BLOB` → `Binary`, `REAL` / `FLOA` / `DOUB` → `Float`, numeric → `Numeric`).

```php
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$table = $semantics->analyze('CREATE TABLE t (a VARCHAR(10), b INTEGER, c REAL)')->declarations()[0];

$table->columns[0]->type->category; // => TypeCategory::Text
$table->columns[1]->type->category; // => TypeCategory::Integer
$table->columns[2]->type->category; // => TypeCategory::Float
```

### Names and Implicit Columns

- Relation, schema, column, and output field names are compared ASCII case-insensitively.
- `CREATE TABLE` declarations expose SQLite's implicit pseudo-columns (`rowid`, `_rowid_`, `oid`) unless declared `WITHOUT ROWID`, resolving as `ColumnResolutionKind::Implicit` without appearing in `SELECT *`.
- Unaliased result columns preserve SQLite's expression naming (column name for bare/qualified column references; exact expression text otherwise).

```php
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

$q = $semantics->analyze('SELECT rowid, NAME FROM USERS', [$users]);
$q->overlay()->columnReferences[0]->resolution; // => ColumnResolutionKind::Implicit
$q->field('name')?->sourceColumn === $users->declarations()[0]->columns[1]; // => true
```

### Search Path

SQLite searches unqualified table names in `main` followed by any attached schemas supplied in `SearchPath` (a `SearchPath` must start with `main`).

```php
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Contract\SearchPath;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics(null, null, ParameterStyle::Native, new SearchPath('main', 'archive'));
$semantics->context()->catalog->searchPath; // => ['main', 'archive']
```

### Parameters

SQLite natively reads `?`, `?NNN`, `:name`, `@name`, and `$name` parameter markers, recording each in `$overlay->parameters` with its exact source `Span`, `ParameterKind`, `raw` spelling, and 1-based ordinal or name.

```php
use SqlSemantics\Platform\Sqlite\Semantics;

$query = (new Semantics())->analyze('SELECT ?, ?2, :name, @tag, $id');
count($query->overlay()->parameters); // => 5
```

### Views and Generated Columns

- `CREATE VIEW` declares a `RelationKind::View` whose columns are derived from its defining query when base tables are declared.
- Columns with `GENERATED ALWAYS AS (...)` / `AS (...)` are marked `ColumnDeclaration::$generated === true`.
- `Semantics::apply($ddlOp, $context)` applies DDL `SchemaEffect`s (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP TABLE`, `DROP VIEW`, `CREATE INDEX`, `DROP INDEX`) immutably to produce a new `AnalysisContext`.

## Limitations

- `INSERT`, `UPDATE`, and `DELETE` on a view are not rejected because writability depends on `INSTEAD OF` triggers, which contexts do not store.
- Virtual table module-specific restrictions and application-defined SQL functions are outside static analysis.
- A `SearchPath` must start with `main`.

See [Guarantees](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/guarantees.md) for limitations that apply to all databases.

## License

MIT License. See [LICENSE](LICENSE) for details.
