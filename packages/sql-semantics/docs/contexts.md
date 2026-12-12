# Contexts

Bindings, row shapes, types, and diagnostics depend on what is known about the database schema. That schema snapshot is passed explicitly as an immutable `AnalysisContext` pairing a `LanguageProfile` with a `SqlSemantics\Schema\Catalog`. Nothing is read from a live connection, the host locale, the clock, or mutable global state, and analyzing a statement never mutates a context.

## Creating Contexts

Pass declarations directly to `analyze()` / `inspect()`, or prepare a reusable `AnalysisContext` with `Semantics::context()`:

| Argument | Resulting Context |
|----------|-------------------|
| `null` (default) | Open (`complete: false`): no declarations; referenced relations may exist at runtime |
| A list (`[$stmt1, $stmt2]` or `[]`) | Complete (`complete: true`): enumerates every existing relation |
| `$semantics->context($list, false)` | Partial (`complete: false`): supplied declarations bind; unlisted relations remain `Undeclared` |
| An `AnalysisContext` | Reused as-is after verifying profile compatibility |

```php
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
$context = $semantics->context([$users]);

$semantics->context()->catalog->complete;          // => false
$semantics->context([])->catalog->complete;        // => true
$semantics->context([$users], false)->catalog->complete; // => false
$semantics->analyze('SELECT name FROM users', $context)->tableReferences()[0]->declaration === $users->declarations()[0]; // => true
count($context->catalog->tables);                  // => 1
```

## Declarations

There are two ways to populate a context:

**From DDL statements.** Analyzing `CREATE TABLE`, `CREATE VIEW`, or `CREATE MATERIALIZED VIEW` produces `TableDeclaration` objects accessible through `$statement->declarations()` and `$statement->schemaEffects()`. Passing the `Statement` directly in a context array contributes those declarations automatically.

**Programmatically from your own catalog.** Construct `TableDeclaration` and `ColumnDeclaration` directly under `SqlSemantics\Schema`:

```php
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeHint;

$semantics = new Semantics();
$users = new TableDeclaration(
    new QualifiedName(null, 'users'),
    RelationKind::BaseTable,
    [
        new ColumnDeclaration('id', TypeHint::fromDeclaredType('INTEGER'), Nullability::NonNull, primaryKey: true),
        new ColumnDeclaration('name', TypeHint::fromDeclaredType('TEXT'), Nullability::Nullable),
    ],
);

$stmt = $semantics->analyze('SELECT name FROM users', [$users]);
$stmt->field('name')?->sourceColumn === $users->columns[1]; // => true
```

A table whose column list is only partially known can be declared with `complete: false`. Its listed columns bind as `Declared`, unlisted column names resolve as `Undeclared`, and `SELECT *` produces an open `RowShape` (`complete: false`).

## Relation Kinds and Generated Columns

`TableDeclaration::$kind` is a `SqlSemantics\RelationKind`:

- `BaseTable` — ordinary table (`CREATE TABLE`)
- `TemporaryTable` — temporary table (`CREATE TEMPORARY TABLE`)
- `View` — view (`CREATE VIEW`), deriving its output `RowShape` from its defining query when base tables are declared
- `MaterializedView` — materialized view (`CREATE MATERIALIZED VIEW`, PostgreSQL)

`ColumnDeclaration` records `name`, `type: TypeHint`, `nullability: Nullability`, `hasDefault`, `generated` (`GENERATED ALWAYS AS (...)`), and `primaryKey`. Tables can also expose dialect-specific `implicitColumns` (such as SQLite's `rowid`/`_rowid_`/`oid` or PostgreSQL's `ctid`/`tableoid`/`xmin`/`xmax`/`cmin`/`cmax`), which resolve as `ColumnResolutionKind::Implicit` without appearing in `SELECT *` expansion.

## Identity and Conflicts

Resolved `TableReference::$declaration` and `ColumnReference::$column` hold the exact `TableDeclaration` and `ColumnDeclaration` objects supplied in the context without copying. When two distinct declarations conflict in the same schema or search-path position, catalog lookup returns a `CatalogLookup` of kind `TableResolutionKind::Ambiguous`, and the reference reports `DiagnosticCode::AmbiguousTable`.

## Search Paths and Name Comparison

Each platform's `Semantics::context()` configures the `Catalog` with dialect-accurate lookup rules:

| Database | Default Schema | Search Path | Name Comparison |
|----------|---------------|-------------|-----------------|
| MySQL | `(current)` (or named via `SearchPath`) | Single current database | Column names ASCII case-insensitive; table names exact (`lower_case_table_names=0`) |
| PostgreSQL | `public` | Ordered schemas in `SearchPath` (default `['public']`) | Unquoted identifiers folded to lowercase; case-sensitive after folding |
| SQLite | `main` | `main` followed by attached schemas in `SearchPath` | Table and column names ASCII case-insensitive |

## Immutable Schema Transitions

Analyzing a DDL statement never mutates an `AnalysisContext`. Instead, DDL statements (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP TABLE`, `DROP VIEW`, `CREATE INDEX`, `DROP INDEX`) record declarative `SchemaEffect` items in `$statement->schemaEffects()`.

Callers that want to advance schema state across a migration or session do so explicitly and immutably with `Semantics::apply()` or `AnalysisContext::applyEffects()`:

```php
$ctx = $semantics->context([]);

$create = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)', $ctx);
$ctx = $semantics->apply($create, $ctx);

$alter = $semantics->analyze('ALTER TABLE users ADD COLUMN email TEXT', $ctx);
$ctx = $semantics->apply($alter, $ctx);

$stmt = $semantics->analyze('SELECT email FROM users', $ctx);
```

Applying `ALTER TABLE` carries the table's constraints along: a renamed column is renamed in the primary key, unique constraints and foreign keys, a dropped column leaves the primary key and the unique constraints (a unique constraint left without a column goes), a check declared on a dropped column is dropped with it, the constraints the statement drops by name are dropped, and the constraints the statement adds are added. A foreign key of any declared table that references the altered table follows its new name and its renamed columns.

The columns change in this order: a redefined column (MySQL `MODIFY` and `CHANGE`) takes its new declaration in its place, a renamed column its new name, and a changed default (`ALTER COLUMN ... SET DEFAULT` or `DROP DEFAULT`) applies to the column it names; added columns follow the existing ones, and each `FIRST` or `AFTER` placement then moves the column it names, in the order of the statement. A dropped primary key is gone and an added one replaces it, and when the key changes or a column is redefined, the columns of the resulting key are marked as key columns that cannot be null; a column that leaves the key keeps its nullability, as in MySQL.

A context belongs to one `LanguageProfile`. Passing a context or declaring statement from another database or an incompatible profile throws `InvalidArgumentException`.
