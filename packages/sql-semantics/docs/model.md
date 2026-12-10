# Model

`Semantics::analyze()` and `Semantics::inspect()` return a `SqlSemantics\Query` implemented as an `Operation` in the selected database package. Every value described on this page is immutable with `readonly` properties and lives under `SqlSemantics\Overlay\*`, shared across MySQL, PostgreSQL, and SQLite.

## Operations

An `Operation` pairs two immutable artifacts:

1. **The lossless CST** (`$operation->tree(): SqlParser\Parser\Node`) produced by the official grammar in `k-kinzal/sql-parser`, preserving every token, comment, and byte of whitespace (`$operation->toString() === $sql`).
2. **The semantic `Overlay`** (`$operation->overlay(): SqlSemantics\Overlay\Overlay`), which attaches resolved declarations, bindings, shapes, write targets, parameters, schema effects, and diagnostics to exact byte `Span`s in the original SQL text.

| Member | Content |
|--------|---------|
| `$operation->context` | The `AnalysisContext` (language profile and schema `Catalog`) used during analysis. See [Contexts](contexts.md). |
| `$operation->tree` / `tree()` | The root `SqlParser\Parser\Node` of the lossless CST. |
| `$operation->overlay` / `overlay()` | The CST-anchored semantic `Overlay`. |
| `toString()` | The exact original SQL text verbatim from the CST (`$tree->toString()`). |
| `profile()` | The fixed `LanguageProfile`: grammar release, lexical settings, and parameter style. |
| `declarations()` | The `list<TableDeclaration>` introduced by DDL statements (`CREATE TABLE`, `CREATE VIEW`, etc.). |
| `fields()` | The ordered `list<Field>` of result columns produced by the statement (empty if the statement returns no rows). |
| `field(string $name)` | The first `Field` matching `$name` under the platform's identifier comparison rule, or `null`. |

## Span

Every semantic object carries a `Span(int $start, int $end)` representing a half-open byte range `[start, end)` into `$operation->toString()`:

- `$span->slice($sql)` extracts the exact source substring.
- `$span->length()` returns `$end - $start`.
- `$span->contains(Span $other)` checks whether `$other` lies inside `$span`.
- `$span->overlaps(Span $other)` checks whether two spans intersect.

## Overlay

`SqlSemantics\Overlay\Overlay` holds the complete semantic projection of one analyzed statement:

| Property | Type | Description |
|----------|------|-------------|
| `kind` | `StatementKind` | Statement classification (`Select`, `Insert`, `Update`, `Delete`, `Replace`, `Merge`, `CreateTable`, `CreateView`, `CreateIndex`, `AlterTable`, `DropTable`, `DropView`, `DropIndex`, `Ddl`, `Explain`, `Transaction`, `Session`, `ObjectCommand`, `Admin`) |
| `span` | `Span` | Byte span of the statement |
| `declarations` | `list<TableDeclaration>` | Table or view declarations introduced by DDL |
| `schemaEffects` | `list<SchemaEffect>` | Declarative catalog effects of DDL statements |
| `ctes` | `list<CteDefinition>` | Common Table Expressions defined in `WITH` clauses |
| `tableReferences` | `list<TableReference>` | All table/relation references in source order |
| `columnReferences` | `list<ColumnReference>` | All column references in source order |
| `writeTargets` | `list<WriteTarget>` | DML mutation targets (`INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `MERGE`) |
| `parameters` | `list<ParameterReference>` | Bound parameter placeholders in source order |
| `shape` | `?RowShape` | Output row shape when the statement returns rows |
| `diagnostics` | `list<Diagnostic>` | Static semantic diagnostics in derivation order |

Helper methods on `Overlay`:

- `hasErrors(): bool` — true when any diagnostic has `DiagnosticSeverity::Error`.
- `tableReferencesIn(Span $span): list<TableReference>` — table references contained in `$span`.
- `columnReferencesIn(Span $span): list<ColumnReference>` — column references contained in `$span`.
- `externalTableReferences(): list<TableReference>` — table references that do not resolve to a CTE or derived table.

## RowShape and Field

When a statement returns rows (`SELECT`, `VALUES`, `TABLE`, `INSERT/UPDATE/DELETE ... RETURNING`, `CREATE VIEW`), `$overlay->shape` is a `RowShape`:

- `fields: list<Field>` — ordered output columns.
- `complete: bool` — `true` when every output column is known; `false` when an unexpanded `*` or `t.*` targets an undeclared or incomplete relation.
- `field(int|string $key, bool $caseInsensitive = true): ?Field` — lookup by zero-based ordinal or column name.
- `matching(string $name, bool $caseInsensitive = true): list<Field>` — all output columns matching `$name` (SQL permits duplicate output names).
- `count(): int` — number of known output fields.

Each `Field` carries:

| Property | Type | Meaning |
|----------|------|---------|
| `name` | `?string` | Exposed output column name, or `null` when unnamed |
| `span` | `Span` | Byte span of the select item (or `*` when expanded from a wildcard) |
| `type` | `TypeHint` | Inferred type category and declared SQL type |
| `nullability` | `Nullability` | `NonNull`, `Nullable`, or `Unknown` |
| `sourceTable` | `?TableDeclaration` | Origin catalog table declaration when traced |
| `sourceColumn` | `?ColumnDeclaration` | Origin catalog column declaration when traced |
| `fromStar` | `bool` | Whether the field came from wildcard expansion |
| `qualifier` | `?string` | Table or alias qualifier when present |

## TableReference

Each `TableReference` anchors a relation occurrence in `FROM`, `JOIN`, DML write targets, or DDL/object commands:

- `span: Span`, `name: QualifiedName`, `alias: ?string`, `effectiveName(): string` (`$alias ?? $name->name`).
- `declaration: ?TableDeclaration` when bound to the catalog; `cte: ?CteDefinition` when bound to a CTE.
- `writeTarget: bool` — `true` when targeted by a DML write.
- `resolution: TableResolutionKind`:
  - `Declared` — resolved to a `TableDeclaration` in the `Catalog`.
  - `CommonTable` — resolved to an in-scope `CteDefinition`.
  - `Derived` — subquery, `VALUES`, or table function in `FROM`.
  - `Undeclared` — not found in an open or partial (`complete: false`) context.
  - `Missing` — not found in a complete (`complete: true`) context (with `DiagnosticCode::UnknownTable`).
  - `Conflicting` — matched conflicting declarations in the catalog (with `DiagnosticCode::AmbiguousTable`).

## ColumnReference

Each `ColumnReference` anchors a column identifier in `SELECT`, `WHERE`, `JOIN ON`, `USING`, `GROUP BY`, `HAVING`, `ORDER BY`, `WINDOW`, `SET`, `INSERT` column lists, `ON CONFLICT` / `ON DUPLICATE KEY`, or `RETURNING`:

- `span: Span`, `qualifier: ?string`, `name: string`.
- `table: ?TableDeclaration`, `column: ?ColumnDeclaration`.
- `type: TypeHint`, `nullability: Nullability`.
- `resolution: ColumnResolutionKind`:
  - `Declared` — bound to a declared catalog column.
  - `CommonTable` — bound to a CTE column.
  - `Derived` — bound to a derived table or table function column.
  - `OutputAlias` — bound to a `SELECT` output alias (e.g., in `ORDER BY`, `GROUP BY`, or `HAVING`).
  - `Implicit` — bound to a dialect pseudo-column (such as SQLite `rowid`/`_rowid_`/`oid` or PostgreSQL `ctid`/`tableoid`/`xmin`/`xmax`).
  - `Undeclared` — unresolved in an open context or against an incomplete relation.
  - `Ambiguous` — matched columns in multiple visible relations (with `DiagnosticCode::AmbiguousColumn`).
  - `Missing` — not found in any visible complete relation (with `DiagnosticCode::UnknownColumn`).

## WriteTarget, CteDefinition, and ParameterReference

- **`WriteTarget`**: `span`, `kind` (`WriteKind::Insert`, `Update`, `Delete`, `Replace`, `Merge`), `table: TableReference`, `targetColumns: list<string>`, `returning: ?RowShape`.
- **`CteDefinition`**: `span`, `bodySpan`, `name`, `recursive: bool`, `columnAliases: list<string>`, `shape: RowShape`.
- **`ParameterReference`**: `span`, `kind` (`ParameterKind::Positional`, `Numbered`, `Named`), `raw` (`?`, `$1`, `:id`, `@name`), `position: ?int` (1-based), `name: ?string`.

## Types and Nullability

`TypeHint` pairs a coarse portable `TypeCategory` (`Integer`, `Numeric`, `Float`, `Boolean`, `Text`, `Binary`, `DateTime`, `Json`, `Array`, `Unknown`) with the optional dialect-native `declaredType: ?string` (for example `'VARCHAR(64)'` or `'INTEGER'`).

`Nullability` is `NonNull`, `Nullable`, or `Unknown`. Outer joins widen non-nullable columns from the nullable side to `Nullable`, and `Nullability::widen()` merges branches across `UNION` and `CASE` expressions. When a type or nullability cannot be determined statically, the model reports `Unknown` rather than guessing.

## Diagnostics

Each `Diagnostic` records:

| Property | Type | Description |
|----------|------|-------------|
| `code` | `DiagnosticCode` | `UnknownTable`, `AmbiguousTable`, `UnknownColumn`, `AmbiguousColumn`, `DuplicateColumn`, `ColumnCountMismatch`, `InvalidOrdinal`, `DuplicateAlias`, or `UnknownSchema` |
| `message` | `string` | Human-readable description |
| `span` | `?Span` | Source byte span of the offending token or clause |
| `severity` | `DiagnosticSeverity` | `Error` or `Warning` |

`Semantics::analyze()` throws `SemanticException` when any `Error`-severity diagnostic is present. `Semantics::inspect()` returns the `Operation` with all diagnostics intact.
