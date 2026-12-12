# SQL Semantics for PostgreSQL

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics-postgres.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics-postgres)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics--postgres-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics-postgres/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics for PostgreSQL adds PostgreSQL support to [SQL Semantics](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md): lossless CST parsing of the official PostgreSQL grammars with 100% production coverage (3,432/3,432 productions across `pg-16.6` and `pg-17.2`, zero `Opaque` nodes), PostgreSQL identifier folding, search-path resolution, CTE/lateral/RETURNING/MERGE binding, DDL schema effects, and span-anchored semantic analysis. No database connection is required.

## Requirements

- PHP 8.1+
- No PHP extension

## Support Syntax

The following grammar releases are supported. Pass the version tag as the first argument of `Semantics`; omitting it selects the default.

| Version | Version tag | Default |
|---------|-------------|---------|
| 16.6 | `pg-16.6` | |
| 17.2 | `pg-17.2` | Yes |

## Installation

```bash
composer require k-kinzal/sql-semantics-postgres
```

## Usage

```php
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\TypeCategory;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id integer NOT NULL PRIMARY KEY, name text)');
$stmt = $semantics->analyze('select ID, upper(name) as label from Users where id > $1', [$users]);

$stmt->toString();                       // => 'select ID, upper(name) as label from Users where id > $1'
$stmt->field('id')?->type->category;     // => TypeCategory::Integer
$stmt->field('id')?->nullability;        // => Nullability::NonNull
$stmt->field('label')?->type->category;  // => TypeCategory::Text
$semantics->analyze('SELECT "ID" FROM users', [$users]); // throws SemanticException
```

See the [SQL Semantics documentation](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md) for the shared `Statement` model, `AnalysisContext`, lossless CST preservation, and guarantees.

### Releases

`pg-16.6` and `pg-17.2` are parsed with their own pinned grammar artifacts. PostgreSQL has no lexical session mode flag, so passing a non-null `Mode` is refused with `InvalidArgumentException`.

```php
use SqlSemantics\Platform\PostgreSql\Semantics;

(new Semantics('pg-16.6'))->profile()->grammar->value; // => 'pg-16.6'
(new Semantics('17.2'))->profile()->grammar->value; // => 'pg-17.2'
```

A version may be written with or without the `pg-` prefix.

### Names and System Columns

- Unquoted identifiers fold to lowercase (`Users` → `users`, `ID` → `id`); double-quoted identifiers preserve case (`"ID"` → `ID`). Comparisons are case-sensitive after folding.
- Base tables expose PostgreSQL system columns (`ctid`, `tableoid`, `xmin`, `xmax`, `cmin`, `cmax`) as `implicitColumns`, resolving as `ColumnResolutionKind::Implicit` without appearing in `SELECT *`.
- Unaliased output columns follow PostgreSQL's naming rules (column name, function name, cast target type name, or `?column?`).

```php
use SqlSemantics\Platform\PostgreSql\Semantics;

$semantics = new Semantics();
$q = $semantics->analyze('SELECT 1 + 2, now(), 42::text');
[$q->fields()[0]->name, $q->fields()[1]->name, $q->fields()[2]->name]; // => ['?column?', 'now', 'text']
```

### Declared Types

A column's declared type (`TypeHint::$declaredType`) is the type name with its tokens as written, however the type was spaced: one space before a word that follows a word, `)` or `]`, nothing before `(`, `)`, `,`, `[`, `]` or `.`, and nothing after `(`, `,`, `[` or `.`. For example `numeric(10,2)`, `int[]`, `character varying(10)[]`, `timestamp(3) with time zone` and `public.my_domain`.

```php
use SqlSemantics\Platform\PostgreSql\Semantics;

$table = (new Semantics())->analyze('CREATE TABLE t (price numeric( 10, 2 ), tags int [])')->declarations()[0];
[$table->columns[0]->type->declaredType, $table->columns[1]->type->declaredType]; // => ['numeric(10,2)', 'int[]']
```

### Search Path

Unqualified relation names are searched in the schemas listed in `SearchPath` (defaulting to `['public']`). Unqualified DDL declarations belong to the first schema in the path; the declaration keeps its name as written.

```php
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Contract\SearchPath;
use SqlSemantics\Platform\PostgreSql\Semantics;

$app = new Semantics(null, null, ParameterStyle::Native, new SearchPath('app', 'public'));
$users = $app->analyze('CREATE TABLE users (id integer)');
$query = $app->analyze('SELECT id FROM app.users', [$users]);
$query->tableReferences()[0]->resolution; // => TableResolutionKind::Declared
$app->inspect('SELECT id FROM public.users', [$users])->hasErrors(); // => true
```

A column reference may name the schema too (`app.users.id`). As in PostgreSQL, it names only a table written without an alias, in the schema the table belongs to; a CTE, a derived table, or an aliased table cannot be named with a schema.

```php
use SqlSemantics\Platform\PostgreSql\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id integer)');

$semantics->analyze('SELECT public.users.id FROM users', [$users])->hasErrors(); // => false
$semantics->inspect('SELECT public.u.id FROM users u', [$users])->hasErrors(); // => true
```

### Parameters

`ParameterStyle::Native` reads `$1`, `$2`, ... placeholders. `ParameterStyle::Named` also accepts `:name` markers (as used by PDO). Every placeholder is recorded in `$statement->parameters()` with its exact source `Span`.

```php
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Semantics;

$named = new Semantics(null, null, ParameterStyle::Named);
$named->analyze('SELECT :id')->parameters()[0]->name; // => 'id'
(new Semantics())->analyze('SELECT :id'); // throws AnalysisException
```

### Views, Materialized Views, and Generated Columns

- `CREATE VIEW` declares `RelationKind::View` and `CREATE MATERIALIZED VIEW` declares `RelationKind::MaterializedView`, deriving output columns from their defining queries.
- Columns with `GENERATED ALWAYS AS (...) STORED` are marked `ColumnDeclaration::$generated === true`.
- `Semantics::apply($ddlStatement, $context)` applies DDL `SchemaEffect`s immutably to advance an `AnalysisContext`.
- In `CREATE TABLE`, `CHECK` and generated-column expressions are bound against the columns of the table being created, and the table named by `REFERENCES` is recorded as a table reference; a referenced table missing from a complete context is reported with `DiagnosticCode::UnknownTable`, as PostgreSQL rejects it.
- The tables a `CREATE TABLE` takes columns from (`LIKE`, `PARTITION OF`, `INHERITS`) are recorded as table references, and one missing from a complete context is reported with `DiagnosticCode::UnknownTable`. The declared table is incomplete (`TableDeclaration::$complete === false`), because its columns come from those tables.
- A column name repeated in a `CREATE TABLE`, a view, a materialized view, a `CREATE TABLE ... AS`, an `INSERT` column list, or the assignments of an `UPDATE` or `ON CONFLICT DO UPDATE` is reported with `DiagnosticCode::DuplicateColumn`. Assignments to different subscripts or fields of one column (`arr[1]`, `arr[2]`) are accepted.

```php
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id integer PRIMARY KEY, name text)');

$child = $semantics->analyze('CREATE TABLE child (id integer REFERENCES users (id), CHECK (id > 0))', [$users]);
$child->tableReferences()[0]->name->name; // => 'users'
$semantics->inspect("UPDATE users SET name = 'a', name = 'b'", [$users])->diagnostics()[0]->code; // => DiagnosticCode::DuplicateColumn
```

## Limitations

- Standard conforming strings (`standard_conforming_strings = on`) and UTF-8 encoding are assumed.
- Built-in system schemas (`pg_catalog`, `information_schema`) and user-defined functions/types are not preloaded unless declared in the context.
- Partitioned table constraints, triggers, foreign-data wrapper writability, and row-lock pushdown checks are outside static analysis.

See [Guarantees](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/guarantees.md) for limitations that apply to all databases.

## License

MIT License. See [LICENSE](LICENSE) for details.
