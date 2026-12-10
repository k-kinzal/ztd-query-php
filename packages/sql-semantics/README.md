# SQL Semantics

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics analyzes SQL of a specific database release into an immutable, CST-anchored semantic overlay. An analyzed statement is an `Operation`: the lossless concrete syntax tree (CST) from [SQL Parser](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-parser/README.md) paired with an immutable semantic `Overlay` anchored to exact byte spans in the original SQL text.

The model is read-only. Analyzing a statement never mutates an analysis context, never requires a database connection, and never alters or re-renders the input SQL (`$operation->toString() === $sql`). Every grammar production of every shipped release is handled with zero `Opaque` escape hatches.

This package defines the common interfaces (`Analyzer`, `Query`, `AnalysisContext`, `AnalysisException`) and the shared `SqlSemantics\Overlay\*` model. Each database package supplies the dialect analyzer, language profile, grammar production ledger, and platform bindings. Install the package of your database: [MySQL](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-mysql/README.md), [PostgreSQL](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-postgres/README.md) or [SQLite](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-sqlite/README.md).

## Requirements

- PHP 8.1+
- The database implementations are pure PHP and read the grammar artifacts of [SQL Parser](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-parser/README.md).
- One of the database packages listed below

## Support Syntax

The following grammar releases are available. Pass a version tag to your database package’s `Semantics` constructor; omitting the tag selects the default. A statement is read with the grammar of the selected release only, and each release is pinned by the SHA-256 digests of its grammar and keyword artifacts.

### MySQL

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

### PostgreSQL

| Version | Version tag | Default |
|---------|-------------|---------|
| 16.6 | `pg-16.6` | |
| 17.2 | `pg-17.2` | Yes |

### SQLite

| Version | Version tag | Default |
|---------|-------------|---------|
| 3.47.2 | `sqlite-3.47.2` | Yes |

## Installation

Install the package of your database. It installs `k-kinzal/sql-semantics` and `k-kinzal/sql-parser`. Libraries that operate across dialects against `Analyzer`, `Query`, `AnalysisContext`, or `SqlSemantics\Overlay\*` can require `k-kinzal/sql-semantics` directly.

MySQL:

```bash
composer require k-kinzal/sql-semantics-mysql
```

PostgreSQL:

```bash
composer require k-kinzal/sql-semantics-postgres
```

SQLite:

```bash
composer require k-kinzal/sql-semantics-sqlite
```

## Usage

### Analyzing a statement

`Semantics` fixes a language profile: the database, the grammar release, the session mode (MySQL), the parameter style, and the search path. `analyze()` returns a `SqlSemantics\Query` implemented by the database package’s `Operation`.

```php
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$query = $semantics->analyze('select   id, name  from users -- active users');

$query->overlay()->kind; // => StatementKind::Select
$query->toString();      // => 'select   id, name  from users -- active users'
$semantics->profile()->grammar->value; // => 'sqlite-3.47.2'
```

`$query->tree()` returns the lossless `SqlParser\Parser\Node` CST; `toString()` returns the exact original SQL byte-for-byte. See [Lossless CST & Span-Anchored Rewriting](docs/rendering.md).

### Reading fields, bindings, and spans

The bindings in an `Overlay` depend on the declarations passed in the context. A `CREATE TABLE` or `CREATE VIEW` operation exposes its declarations via `declarations()`; pass the operation (or `TableDeclaration` values, or a prepared `AnalysisContext`) as the context of subsequent analyses.

```php
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT)');
$query = $semantics->analyze('SELECT u.id, upper(name) AS label, email FROM users AS u WHERE u.id = ?', [$users]);

count($query->fields());                       // => 3
$query->field('label')?->type->category;       // => TypeCategory::Text
$query->field('email')?->nullability;          // => Nullability::Nullable
$query->field('email')?->sourceColumn?->name;  // => 'email'

$overlay = $query->overlay();
$overlay->tableReferences[0]->resolution;      // => TableResolutionKind::Declared
$overlay->tableReferences[0]->effectiveName(); // => 'u'
$overlay->tableReferences[0]->span->slice($query->toString()); // => 'users'
$overlay->columnReferences[0]->resolution;     // => ColumnResolutionKind::Declared
$overlay->parameters[0]->raw;                  // => '?'
```

### Checking diagnostics with `analyze()` vs. `inspect()`

`analyze()` throws `SemanticException` (which implements `SqlSemantics\AnalysisException`) when error-severity diagnostics are found against the supplied context. Use `inspect()` when you want the `Operation` and its `diagnostics` without throwing:

```php
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

$inspected = $semantics->inspect('SELECT nickname FROM users', [$users]);
$inspected->overlay()->hasErrors();            // => true
$inspected->overlay()->diagnostics[0]->code;   // => DiagnosticCode::UnknownColumn
```

### Open and complete contexts

The context states whether the supplied declarations enumerate every existing relation:

| Context | How to pass it | An undeclared table or column |
|---------|----------------|-------------------------------|
| Open | `analyze($sql)` or `analyze($sql, null)` | resolves as `Undeclared`; stars over it leave `RowShape::$complete === false` |
| Complete | `analyze($sql, [...])`, also `[]` | resolves as `Missing` and records an `UnknownTable` / `UnknownColumn` diagnostic |
| Partial | `analyze($sql, $semantics->context([...], false))` | declared tables bind; unlisted tables remain `Undeclared` |

See [Contexts](docs/contexts.md) for search paths, identifier comparison, relation kinds, and advancing contexts immutably with `apply()`.

### Scripts

`split()` splits a multi-statement script using the database grammar. `analyzeAll()` analyzes each statement against the same explicit context:

```php
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

$semantics->split("SELECT 1; SELECT ';'"); // => ['SELECT 1;', " SELECT ';'"]
count($semantics->analyzeAll('SELECT id FROM users; SELECT name FROM users', [$users])); // => 2
```

Every statement in `analyzeAll()` sees the same context; DDL earlier in the script does not mutate the context automatically. Call `$semantics->apply($ddlOp, $context)` to produce a new `AnalysisContext` with DDL `SchemaEffect`s applied.

## What It Does Not Do

- **No destructive AST re-rendering**: SQL Semantics does not lower SQL into a lossy abstract syntax tree and print it back. It preserves the lossless CST verbatim and anchors every semantic fact to byte `Span`s so downstream tools can inspect or rewrite surgically.
- **No execution or implicit catalog mutation**: analyzing DDL produces declarative `SchemaEffect` records without mutating any `AnalysisContext`.
- **No runtime evaluation**: triggers, constraints, stored routines, privileges, and data-dependent errors are outside static analysis.

## Failures

| Situation | Result |
|-----------|--------|
| SQL outside the selected grammar or lexical profile | `AnalysisException` |
| Semantic errors under `analyze()` (missing table/column, ambiguous column, column count mismatch, duplicate alias, etc.) | `SemanticException` (implements `SqlSemantics\AnalysisException`) carrying `list<Diagnostic>` |
| Semantic errors under `inspect()` | Returned on `$operation->overlay()->diagnostics` without throwing |
| Unknown grammar release, foreign mode, invalid search path, or incompatible context | `InvalidArgumentException` |

## Documentation

- [Model](docs/model.md) — `Operation`, `Overlay`, `Span`, `RowShape`, `Field`, `TableReference`, `ColumnReference`, `WriteTarget`, `CteDefinition`, `ParameterReference`, `TypeHint`, `Nullability`, and `Diagnostic`
- [Contexts](docs/contexts.md) — `AnalysisContext`, `Catalog`, `TableDeclaration`, `SchemaEffect`, completeness, search paths, name comparison, and immutable schema transitions
- [Rendering](docs/rendering.md) — Lossless CST preservation (`toString()` / `tree()`), span-anchored rewriting, and why SQL Semantics does not re-render an AST
- [Guarantees](docs/guarantees.md) — Core guarantees, 100% grammar production ledgers (zero `Opaque`), live database oracle verification, fuzzing, and known limitations

## License

MIT License. See [LICENSE](LICENSE) for details.
