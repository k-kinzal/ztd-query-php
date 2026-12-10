# Contexts

Bindings, row shapes, types, and diagnostics depend on what is known about the database schema. That schema snapshot is passed explicitly as an immutable `AnalysisContext` pairing a `LanguageProfile` with a `SqlSemantics\Overlay\Schema\Catalog`. Nothing is read from a live connection, the host locale, the clock, or mutable global state, and analyzing a statement never mutates a context.

## Creating Contexts

Pass declarations directly to `analyze()` / `inspect()`, or prepare a reusable `AnalysisContext` with `Semantics::context()`:

| Argument | Resulting Context |
|----------|-------------------|
| `null` (default) | Open (`complete: false`): no declarations; referenced relations may exist at runtime |
| A list (`[$op1, $op2]` or `[]`) | Complete (`complete: true`): enumerates every existing relation |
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
$semantics->analyze('SELECT name FROM users', $context)->context === $context; // => true
count($context->catalog->tables);                  // => 1
```

## Declarations

There are two ways to populate a context:

**From DDL statements.** Analyzing `CREATE TABLE`, `CREATE VIEW`, or `CREATE MATERIALIZED VIEW` produces `TableDeclaration` objects accessible through `$operation->declarations()` and `$operation->overlay()->schemaEffects`. Passing the `Operation` directly in a context array contributes those declarations automatically.

**Programmatically from your own catalog.** Construct `TableDeclaration` and `ColumnDeclaration` directly under `SqlSemantics\Overlay\Schema`:

```php
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Semantics;

$semantics = new Semantics();
$users = new TableDeclaration(
    new QualifiedName(null, 'users'),
    RelationKind::BaseTable,
    [
        new ColumnDeclaration('id', TypeHint::fromDeclaredType('INTEGER'), Nullability::NonNull, primaryKey: true),
        new ColumnDeclaration('name', TypeHint::fromDeclaredType('TEXT'), Nullability::Nullable),
    ],
);

$query = $semantics->analyze('SELECT name FROM users', [$users]);
$query->field('name')?->sourceColumn === $users->columns[1]; // => true
```

A table whose column list is only partially known can be declared with `complete: false`. Its listed columns bind as `Declared`, unlisted column names resolve as `Undeclared`, and `SELECT *` produces an open `RowShape` (`complete: false`).

## Relation Kinds and Generated Columns

`TableDeclaration::$kind` is a `SqlSemantics\Overlay\RelationKind`:

- `BaseTable` — ordinary table (`CREATE TABLE`)
- `TemporaryTable` — temporary table (`CREATE TEMPORARY TABLE`)
- `View` — view (`CREATE VIEW`), deriving its output `RowShape` from its defining query when base tables are declared
- `MaterializedView` — materialized view (`CREATE MATERIALIZED VIEW`, PostgreSQL)

`ColumnDeclaration` records `name`, `type: TypeHint`, `nullability: Nullability`, `hasDefault`, `generated` (`GENERATED ALWAYS AS (...)`), and `primaryKey`. Tables can also expose dialect-specific `implicitColumns` (such as SQLite's `rowid`/`_rowid_`/`oid` or PostgreSQL's `ctid`/`tableoid`/`xmin`/`xmax`/`cmin`/`cmax`), which resolve as `ColumnResolutionKind::Implicit` without appearing in `SELECT *` expansion.

## Identity and Conflicts

Resolved `TableReference::$declaration` and `ColumnReference::$column` hold the exact `TableDeclaration` and `ColumnDeclaration` objects supplied in the context without copying. When two distinct declarations conflict in the same schema or search-path position, catalog lookup returns `CatalogLookupKind::Conflicting`, producing `TableResolutionKind::Conflicting` and `DiagnosticCode::AmbiguousTable`.

## Search Paths and Name Comparison

Each platform's `Semantics::context()` configures the `Catalog` with dialect-accurate lookup rules:

| Database | Default Schema | Search Path | Name Comparison |
|----------|---------------|-------------|-----------------|
| MySQL | `(current)` (or named via `SearchPath`) | Single current database | Column names ASCII case-insensitive; table names exact (`lower_case_table_names=0`) |
| PostgreSQL | `public` | Ordered schemas in `SearchPath` (default `['public']`) | Unquoted identifiers folded to lowercase; case-sensitive after folding |
| SQLite | `main` | `main` followed by attached schemas in `SearchPath` | Table and column names ASCII case-insensitive |

## Immutable Schema Transitions

Analyzing a DDL statement never mutates an `AnalysisContext`. Instead, DDL statements (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP TABLE`, `DROP VIEW`, `CREATE INDEX`, `DROP INDEX`) record declarative `SchemaEffect` items in `$operation->overlay()->schemaEffects`.

Callers that want to advance schema state across a migration or session do so explicitly and immutably with `Semantics::apply()` or `AnalysisContext::applyEffects()`:

```php
$ctx = $semantics->context([]);

$create = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)', $ctx);
$ctx = $semantics->apply($create, $ctx);

$alter = $semantics->analyze('ALTER TABLE users ADD COLUMN email TEXT', $ctx);
$ctx = $semantics->apply($alter, $ctx);

$query = $semantics->analyze('SELECT email FROM users', $ctx);
```

A context belongs to one `LanguageProfile`. Passing a context or declaring operation from another database or an incompatible profile throws `InvalidArgumentException`.
