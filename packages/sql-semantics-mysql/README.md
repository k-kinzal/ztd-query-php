# SQL Semantics for MySQL

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/sql-semantics-mysql.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/sql-semantics-mysql)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-sql--semantics--mysql-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/sql-semantics-mysql/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

SQL Semantics for MySQL adds MySQL support to [SQL Semantics](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md): lossless CST parsing of the official MySQL grammars with 100% production coverage (4,920/4,920 productions across all 9 releases from MySQL 5.6.51 through 9.1.0, zero `Opaque` nodes), `sql_mode`-aware lexical analysis, MySQL table/column/CTE/`VALUES ROW(...)`/`JSON_TABLE`/multi-table DML binding, DDL schema effects, and span-anchored semantic overlays. No database connection is required.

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
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INT NOT NULL PRIMARY KEY, name VARCHAR(40))');
$query = $semantics->analyze('select id, upper(name) as label from users where id > 10', [$users]);

$query->toString();                       // => 'select id, upper(name) as label from users where id > 10'
$query->field('label')?->type->category;  // => TypeCategory::Text
$query->field('id')?->nullability;        // => Nullability::NonNull
$semantics->analyze('SELECT missing FROM users', [$users]); // throws SemanticException
```

See the [SQL Semantics documentation](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/README.md) for the shared `Overlay` model, `AnalysisContext`, lossless CST preservation, and guarantees.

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
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics(null, null, ParameterStyle::Native, new SearchPath('shop'));
$users = $semantics->analyze('CREATE TABLE users (id INT)');
$query = $semantics->analyze('SELECT id FROM shop.users', [$users]);

$query->overlay()->tableReferences[0]->resolution; // => TableResolutionKind::Declared
new Semantics(null, null, ParameterStyle::Native, new SearchPath('shop', 'other')); // throws InvalidArgumentException
```

### Parameters

`ParameterStyle::Native` reads `?` markers. `ParameterStyle::Named` also accepts `:name` markers (as used by PDO). Every placeholder is recorded in `$overlay->parameters` with its exact source `Span`.

```php
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Semantics;

$named = new Semantics(null, null, ParameterStyle::Named);
$named->analyze('SELECT :id, ?')->overlay()->parameters[0]->name; // => 'id'
(new Semantics())->analyze('SELECT :id'); // throws AnalysisException
```

### Names, Result Columns, and Modern MySQL Features

- Table and database names are compared case-sensitively (`lower_case_table_names=0`). Column names and output field names are compared ASCII case-insensitively.
- Unaliased select items preserve MySQL's column naming (column name for bare/qualified column references; exact expression text otherwise).
- MySQL 8.0+ constructs — including `WITH` / `WITH RECURSIVE` CTEs, `LATERAL` derived tables, `VALUES ROW(...)` (`column_0`, `column_1`, ...), `TABLE t`, `JSON_TABLE(...) COLUMNS(...)`, window clauses, `INSERT ... ON DUPLICATE KEY UPDATE`, `REPLACE`, and multi-table `UPDATE`/`DELETE` — are bound with exact source spans.
- `CREATE TABLE` and `CREATE VIEW` produce `TableDeclaration`s (marking `GENERATED ALWAYS AS (...)` columns with `$generated === true`), and `Semantics::apply($ddlOp, $context)` applies DDL `SchemaEffect`s immutably.

## Limitations

- Table and database names are compared case-sensitively (`lower_case_table_names=0`); `lower_case_table_names` settings 1 and 2 are not modeled.
- Column names are compared ASCII case-insensitively (non-ASCII Unicode case-folding is not applied).
- Optimizer hints (`/*+ ... */`) are preserved verbatim in the CST (`toString()`), and are not interpreted semantically.
- View updatability, foreign-key storage-engine checks, triggers, and stored routines are outside static analysis.

See [Guarantees](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/guarantees.md) for limitations that apply to all databases.

## License

MIT License. See [LICENSE](LICENSE) for details.
