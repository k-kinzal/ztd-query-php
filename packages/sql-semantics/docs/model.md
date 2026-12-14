# Model

`Semantics::analyze()` and `Semantics::inspect()` return a `SqlSemantics\Statement`, implemented by each database package's concrete `Statement` class. Every value described on this page is immutable with `readonly` properties and lives under `SqlSemantics\*`, shared across MySQL, PostgreSQL, and SQLite.

## Statements

A `Statement` pairs two immutable artifacts and exposes every semantic fact directly on itself:

1. **The lossless CST** (`$statement->tree(): SqlParser\Parser\Node`) produced by the official grammar in `k-kinzal/sql-parser`, preserving every token, comment, and byte of whitespace (`$statement->toString() === $sql`).
2. **CST-anchored semantic facts** — resolved declarations, bindings, row shapes, write targets, parameters, schema effects, and diagnostics anchored to exact byte `Span`s in the original SQL text.

| Method / Member | Return Type | Description |
|-----------------|-------------|-------------|
| `toString()` | `string` | Exact original SQL text verbatim from the CST (`$tree->toString()`) |
| `tree()` | `SqlParser\Parser\Node` | Root node of the lossless CST (on platform `Statement`) |
| `profile()` | `LanguageProfile` | Dialect profile (grammar release, lexical settings, parameter style) of the statement |
| `kind()` | `StatementKind` | Statement classification (`Select`, `Insert`, `Update`, `Delete`, `Replace`, `Merge`, `CreateTable`, `CreateView`, `CreateIndex`, `AlterTable`, `DropTable`, `DropView`, `DropIndex`, `Ddl`, `Explain`, `Transaction`, `Session`, `ObjectCommand`, `Admin`) |
| `span()` | `Span` | Byte span of the statement |
| `shape()` | `?RowShape` | Output row shape when the statement returns rows |
| `fields()` | `list<Field>` | Ordered result columns produced by the statement (empty if it returns no rows) |
| `field(string $name)` | `?Field` | First `Field` matching `$name` under the platform's identifier comparison rule, or `null` |
| `declarations()` | `list<TableDeclaration>` | Table or view declarations introduced by DDL (`CREATE TABLE`, `CREATE VIEW`, etc.) |
| `schemaEffects()` | `list<SchemaEffect>` | Declarative catalog effects of DDL statements |
| `ctes()` | `list<CteDefinition>` | Common Table Expressions defined in `WITH` clauses |
| `scopes()` | `list<QueryScope>` | Lexical query scopes in source order (root, CTEs, derived tables, subqueries, set-operation branches, view bodies) |
| `withClauses()` | `list<WithClause>` | `WITH` / `WITH RECURSIVE` clauses with insertion spans and their CTE definitions |
| `tableReferences()` | `list<TableReference>` | All table/relation references in source order |
| `columnReferences()` | `list<ColumnReference>` | All column references in source order |
| `externalTableReferences()` | `list<TableReference>` | Table references that do not resolve to a CTE or derived table |
| `tableReferencesIn(Span $span)` | `list<TableReference>` | Table references contained in `$span` |
| `columnReferencesIn(Span $span)` | `list<ColumnReference>` | Column references contained in `$span` |
| `writeTargets()` | `list<WriteTarget>` | DML mutation targets (`INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `MERGE`) |
| `writeClauses()` | `list<WriteClause>` | Span-anchored DML clause descriptors (`InsertClause`, `UpdateClause`, `DeleteClause`, `MergeClause`) |
| `parameters()` | `list<ParameterReference>` | Bound parameter placeholders in source order |
| `diagnostics()` | `list<Diagnostic>` | Static semantic diagnostics in derivation order |
| `hasErrors()` | `bool` | `true` when any diagnostic has `DiagnosticSeverity::Error` |

## Span

Every semantic object carries a `Span(int $start, int $end)` representing a half-open byte range `[start, end)` into `$statement->toString()`:

- `$span->slice($sql)` extracts the exact source substring.
- `$span->length()` returns `$end - $start`.
- `$span->contains(Span $other)` checks whether `$other` lies inside `$span`.
- `$span->overlaps(Span $other)` checks whether two spans intersect.

Spans follow the same boundaries in every database:

- A clause span covers the clause body without its keyword. For `UPDATE users SET name = 'x' WHERE id = 1 ORDER BY id LIMIT 2`, `whereSpan` slices `id = 1`, `orderBySpan` slices `id`, and `limitSpan` slices `2`; `fromSpan` and `returningSpan` likewise omit `FROM` and `RETURNING`.
- A query scope span covers the query without the parentheses around it. For `WITH c AS (SELECT id FROM users) SELECT * FROM (SELECT id FROM c) sub`, the `CommonTable` scope slices `SELECT id FROM users` and the `DerivedTable` scope slices `SELECT id FROM c`.

## RowShape and Field

When a statement returns rows (`SELECT`, `VALUES`, `TABLE`, `INSERT/UPDATE/DELETE ... RETURNING`, `CREATE VIEW`), `$statement->shape()` is a `RowShape`:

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
- `writeTarget: bool` — `true` when the statement writes the table. In a multi-table `UPDATE` or `DELETE`, only the tables it writes are `true`; the tables it only reads stay `false`, so the flag agrees with `writeTargets()`.
- `resolution: TableResolutionKind`:
  - `Declared` — resolved to a `TableDeclaration` in the `Catalog`.
  - `CommonTable` — resolved to an in-scope `CteDefinition`.
  - `Derived` — subquery, `VALUES`, or table function in `FROM`.
  - `Undeclared` — not found in an open or partial (`complete: false`) context.
  - `Missing` — not found in a complete (`complete: true`) context (with `DiagnosticCode::UnknownTable`).
  - `Ambiguous` — matched conflicting declarations in the catalog (with `DiagnosticCode::AmbiguousTable`).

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

## WriteTarget, QueryScope, WithClause, and ParameterReference

- **`WriteTarget`**: `span`, `kind` (`WriteKind::Insert`, `Update`, `Delete`, `Replace`, `Merge`), `table: TableReference`, `targetColumns: list<string>`, `returning: ?RowShape`.
- **`QueryScope`**: `id: int` (numbered from 1 in the order scopes open), `parentId: ?int`, `kind: QueryScopeKind` (`Root`, `CommonTable`, `DerivedTable`, `Subquery`, `SetOperationBranch`, `ViewBody`), `span: Span`, `label: ?string` (the CTE name or the derived table alias). Each query of a `UNION`, `INTERSECT`, or `EXCEPT` opens its own `SetOperationBranch` scope. Every `TableReference`, `ColumnReference`, `CteDefinition`, `WithClause`, and `WriteClause` carries a `?int` `scopeId` linking it to its lexical scope.
- **`WithClause`**: `span`, `recursive: bool`, `ctes: list<CteDefinition>`, `scopeId: ?int`.
- **`CteDefinition`**: `span`, `bodySpan`, `name`, `recursive: bool`, `columnAliases: list<string>`, `shape: RowShape`, `bodyKind: StatementKind` (`Select`, or `Insert`, `Update`, `Delete`, or `Merge` for data-modifying CTEs such as `WITH moved AS (DELETE ... RETURNING *)`), `scopeId: ?int`. `span` covers the whole definition, `c (a) AS (SELECT 1)`, and `bodySpan` the query inside the parentheses.
- **`ParameterReference`**: `span`, `kind` (`ParameterKind::Positional`, `Numbered`, `Named`), `raw` (`?`, `$1`, `:id`, `@name`), `position: ?int` (1-based), `name: ?string`.

## DML Clauses

`$statement->writeClauses()` returns span-anchored descriptors under `SqlSemantics\Clause\*` (all implementing `WriteClause`) for DML statements, including writes nested inside data-modifying CTEs:

- **`InsertClause`**: `span`, `isReplace: bool`, `ignore: bool`, `target`, `targetColumns`, `sourceKind: InsertSourceKind` (`Values`, `Query`, `DefaultValues`, `Assignments`), `valueRows: list<ValueRow>`, `querySpan`, `assignments: list<Assignment>`, `upsert: ?UpsertClause`, `returningSpan`, `returningShape`, `scopeId`.
- **`UpdateClause`**: `span`, `targets: list<TableReference>`, `assignments: list<Assignment>`, `fromSpan`, `whereSpan`, `orderBySpan`, `limitSpan`, `returningSpan`, `returningShape`, `scopeId`.
- **`DeleteClause`**: `span`, `targets: list<TableReference>`, `fromSpan`, `whereSpan`, `orderBySpan`, `limitSpan`, `returningSpan`, `returningShape`, `scopeId`.
- **`MergeClause`**: `span`, `target`, `sourceSpan`, `sourceTable`, `onSpan`, `whenClauses: list<MergeWhenClause>`, `returningSpan`, `returningShape`, `scopeId`.
- Supporting value objects: `Assignment` (`column`, `qualifier`, `targetSpan`, `valueSpan`, `isDefault`, `span`), `ValueRow` (`span`, `valueSpans`), `UpsertClause` (`span`, `action: UpsertAction`, `conflictColumns`, `conflictConstraint`, `conflictWhereSpan`, `assignments`, `whereSpan`, `rowAlias: ?string`, `rowAliasColumns: list<string>`), `MergeWhenClause` (`span`, `matched`, `conditionSpan`, `action: MergeActionKind`, `targetColumns`, `valueSpans`, `assignments`).
- `UpsertClause::$rowAlias` is the alias MySQL 8.0.19 and later give the incoming row in `INSERT ... VALUES (...) AS new` or `INSERT ... SET ... AS new`, and `rowAliasColumns` the column aliases of `AS new (a, b)`, in order. A reference to the incoming row binds to the target table and the column it inserts: it is qualified by the row alias (`new.value`, `qualifier` `'new'`) or is a column alias (`b`, `qualifier` `null`, `name` one of `rowAliasColumns`). A reference to the existing row is qualified by the table (`items.value`) or is an unqualified column of the table.

## Schema Metadata, Constraints, and Indexes

DDL statements populate rich metadata on `TableDeclaration`, `ColumnDeclaration`, and `SchemaEffect`:

- **`ColumnDeclaration`**: `name`, `type: TypeHint`, `nullability`, `hasDefault`, `generated`, `primaryKey`, `span`, `defaultExpression`, `defaultSpan`, `autoIncrement`, `generatedExpression`, `generatedSpan`, `generatedStorage: ?GeneratedStorage` (`Virtual` or `Stored`), `unique`.
- **`TableDeclaration`**: `name`, `kind`, `columns`, `complete`, `span`, `implicitColumns`, `primaryKey: list<string>`, `uniqueConstraints: list<UniqueConstraint>`, `foreignKeys: list<ForeignKeyConstraint>` (with `ReferentialAction` for `onDelete` / `onUpdate`), `checkConstraints: list<CheckConstraint>` (each with `column`, the column whose definition declares it, or `null` for a table constraint), `querySpan: ?Span` (for `CREATE VIEW` / `CREATE TABLE ... AS SELECT`).
- **`SchemaEffect`** of `ALTER TABLE`: `addedColumns`, `droppedColumns`, `renamedColumns`, `renamedTo`, the constraints the statement adds, `addedUniqueConstraints`, `addedForeignKeys` and `addedCheckConstraints`, and:
  - `redefinedColumns: array<string, ColumnDeclaration>`: the columns MySQL `MODIFY [COLUMN]` and `CHANGE [COLUMN]` redefine, keyed by their name before the statement. The declaration is the full new definition; for `CHANGE` it carries the new name, and the rename is also in `renamedColumns`.
  - `defaultChanges: list<ColumnDefaultChange>`: each `ALTER [COLUMN] c SET DEFAULT ...` or `DROP DEFAULT`. `ColumnDefaultChange` has `column`, `expression` and `expressionSpan`; `expression` is the default as `ColumnDeclaration::$defaultExpression` records it (`SET DEFAULT (a + 1)` gives `a + 1`), or `null` for `DROP DEFAULT`.
  - `addedPrimaryKey: ?list<string>` and `droppedPrimaryKey: bool`: `ADD [CONSTRAINT [name]] PRIMARY KEY (cols)`, or a column defined with `PRIMARY KEY`, and `DROP PRIMARY KEY`.
  - `droppedConstraints: list<string>`: the names `DROP FOREIGN KEY`, `DROP CONSTRAINT`, `DROP CHECK`, `DROP INDEX` and `DROP KEY` give.
  - `columnPositions: array<string, ?string>`: the `FIRST` and `AFTER col` placements of `ADD`, `MODIFY` and `CHANGE`, in the order of the statement, keyed by the column's name after the statement; the value is the column it follows, or `null` for `FIRST`.
- `defaultExpression` and `generatedExpression` are the SQL text of the expression as written: `DEFAULT 'it''s'` gives `'it''s'`, quotes and escapes included, and `DEFAULT CURRENT_TIMESTAMP` gives `CURRENT_TIMESTAMP`. The model does not evaluate them, so telling a literal from a computed default and decoding a literal are left to the caller.
- **`IndexDeclaration`**: `name`, `table`, `columns`, `unique`, `whereExpression`, `whereSpan`, `span` — attached to `SchemaEffect::$index` for `CREATE INDEX` statements.

## Types and Nullability

`TypeHint` pairs a coarse portable `TypeCategory` (`Integer`, `Numeric`, `Float`, `Boolean`, `Text`, `Binary`, `Blob`, `DateTime`, `Json`, `Array`, `Null`, `Unknown`) with optional dialect-native type metadata:

- `declaredType: ?string` (for example `'VARCHAR(64)'`, `'DECIMAL(10, 2)'`, or `'ENUM(\'a\', \'b\')'`)
- `length: ?int`, `precision: ?int`, `scale: ?int`
- `unsigned: bool`
- `enumValues: list<string>`

`Nullability` is `NonNull`, `Nullable`, or `Unknown`. Outer joins widen non-nullable columns from the nullable side to `Nullable`, and `Nullability::widen()` merges branches across `UNION` and `CASE` expressions. When a type or nullability cannot be determined statically, the model reports `Unknown` rather than guessing.

## Diagnostics

Each `Diagnostic` records:

| Property | Type | Description |
|----------|------|-------------|
| `code` | `DiagnosticCode` | `UnknownTable`, `AmbiguousTable`, `UnknownColumn`, `AmbiguousColumn`, `DuplicateColumn`, `ColumnCountMismatch`, `InvalidOrdinal`, `DuplicateAlias`, `GeneratedColumnWrite` (an `INSERT` or `UPDATE` assigns a value other than `DEFAULT` to a generated column), `NonUpdatableTarget` (an `UPDATE` or `DELETE` names a CTE or derived table as its target, which MySQL rejects), `UnknownDeleteTarget` (a multi-table `DELETE` lists a target that names no table of its `FROM` or `USING` clause, which MySQL rejects), or `InvalidRecursion` (a recursive CTE whose query the server cannot evaluate recursively, such as one without a `UNION`, which MySQL rejects) |
| `message` | `string` | Human-readable description |
| `span` | `?Span` | Source byte span of the offending token or clause |
| `severity` | `DiagnosticSeverity` | `Error` or `Warning` |

`Semantics::analyze()` throws `SemanticException` when any `Error`-severity diagnostic is present. `Semantics::inspect()` returns the `Statement` with all diagnostics intact.

A `Warning` reports a problem the server does not reject. MySQL and SQLite resolve a CTE only when the statement reads it, directly or through another CTE it reads, so the diagnostics inside a CTE the statement never reads are warnings: `WITH c AS (SELECT nosuch FROM nosuch) SELECT 1` runs. PostgreSQL resolves every CTE, so there they stay errors.

`DuplicateColumn` follows each server: a `CREATE TABLE` column list repeating a name is rejected by all three; a repeated `INSERT` target column by MySQL and PostgreSQL; a repeated `UPDATE` assignment by PostgreSQL only; a view, `CREATE TABLE ... AS`, derived table, or CTE whose result repeats a column name by MySQL, and a view or `CREATE TABLE ... AS` by PostgreSQL.

An `UPDATE` or `DELETE` whose target is reported with `NonUpdatableTarget` has no write target or write clause for that relation. A target of a multi-table `DELETE` reported with `UnknownDeleteTarget`, or with `DuplicateAlias` because it is listed twice or names two tables, is not a write target either.

A context lists tables, not schemas, and a schema can exist without tables, so a name in a schema the context does not know is reported as an unknown table, never as an unknown schema.
