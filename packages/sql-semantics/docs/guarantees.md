# Guarantees

SQL Semantics is designed so that **completeness and correctness are mechanically verifiable**, rather than asserted only from hand-picked examples.

## Conditions

Every guarantee holds for a fixed **language profile** (database, grammar release, lexical settings such as MySQL `sql_mode`, parameter style) and an explicit, immutable **`AnalysisContext`**. Nothing is read from the host, a live connection, the clock, or mutable global state.

## Core Guarantees

| ID | Guarantee | What backs it |
|----|-----------|---------------|
| G1 | **Zero `Opaque` escape hatches (100% grammar production coverage)** | Every production of every shipped grammar release is claimed in the platform's production ledger (`composer ledger`). Unclaimed or stale productions fail the check. |
| G2 | **Lossless source fidelity** | `$statement->toString() === $sql` holds byte-for-byte because the CST from `k-kinzal/sql-parser` is preserved untouched. |
| G3 | **Pinned grammar artifacts** | Each platform's `GrammarRelease` verifies the SHA-256 digests of its compiled grammar and keyword tables in `k-kinzal/sql-parser`. |
| G4 | **Pure, immutable analysis** | `AnalysisContext`, `Catalog`, and `Statement` are strictly immutable with `readonly` properties; DDL statements never mutate a context. |
| G5 | **Span integrity** | Every `Span` on a `Statement` satisfies `0 <= start <= end <= strlen($sql)` and slices the corresponding source token or clause. |
| G6 | **Complete-context soundness & open-context conservatism** | Against a complete context, missing or ambiguous tables/columns produce structured diagnostics; against an open context, unknown names remain `Undeclared` and unexpanded wildcards leave `RowShape::$complete === false`. |
| G7 | **Declaration identity** | Resolved `TableReference::$declaration` and `ColumnReference::$column` reference the exact objects supplied in the `AnalysisContext`. |

### Grammar Production Coverage

| Package | Shipped Releases | Covered Productions |
|---------|------------------|---------------------|
| `k-kinzal/sql-semantics-sqlite` | `sqlite-3.47.2` | 409 / 409 |
| `k-kinzal/sql-semantics-postgres` | `pg-16.6`, `pg-17.2` | 3,432 / 3,432 |
| `k-kinzal/sql-semantics-mysql` | `mysql-5.6.51` – `mysql-9.1.0` (9 releases) | 4,920 / 4,920 |

## Verification Pipeline

Each platform package is verified by these layers:

- **Production ledger (`composer ledger`)**: checks every compiled grammar release in `resources/productions` and fails on any unclaimed or stale production.
- **Runtime checks on every analysis**: before a `Statement` is returned, the analyzer checks that every node of the parse tree uses a claimed production, that query scopes are numbered from 1 and form a tree that every reference points into, that no write target resolves to a CTE, and that `INSERT`, `UPDATE`, `DELETE`, `CREATE TABLE`, and CTE nodes were bound. In MySQL it also checks that every table named in a `FROM` or `JOIN` item has a table reference. A failed check throws `RuntimeException` instead of returning an analysis that silently lacks part of the statement.
- **Static checks (`composer lint`)**: strict PSR-4 autoload verification, PHP-CS-Fixer, PHPStan level max with strict rules, PHP 8.1+ compatibility (PHPCS), Deptrac layer checks, file-size guard (`loc-guard`), and directory-structure guard (`tree-guard`).
- **Unit tests & doctests (`composer test`, `composer doctest`)**: unit tests for every source class plus executable `@example` PHPDoc tests.
- **Grammar-based fuzzing (`composer fuzz:smoke`)**: generates statements and schemas from the official grammars via [SQL Faker](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-faker/README.md) and checks CST round-trip fidelity, that every span lies inside the statement and follows the boundaries described in [Model](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics/docs/model.md#span), the scope tree, and that a declared table analyzes back to the same columns.
- **Server oracles**: fixed statements are run on the real database and analyzed against the same schema. SQLite runs in the unit tests on an in-memory PDO database; PostgreSQL 16.6 and 17.2 and MySQL 5.6.51, 5.7.44, 8.0.44, and 9.1.0 run in CI through `composer oracle`. For a statement the server accepts, the analysis must round-trip, report no error and no missing or ambiguous reference, and expose the same result column names as the server's cursor metadata; DML runs in a transaction that is rolled back. For a statement the server rejects, the analysis must report an error. The statements cover joins with `USING` and `NATURAL`, views, CTEs and forward references, derived tables and `LATERAL`, set operations and their `ORDER BY`, `RETURNING`, upserts, generated columns, CTEs and derived tables named as `UPDATE` or `DELETE` targets, repeated column names, `CHECK` and `REFERENCES` in `CREATE TABLE`, schema-qualified column references, and identifier spellings such as comments, Unicode escapes, and PostgreSQL's 63-byte truncation.

What these layers establish is bounded by their inputs: the oracles check only the statements they list, and fuzzing checks properties of generated statements rather than agreement with a server.

## Known Limitations

### All Databases

- **Runtime and server-dependent checks**: triggers, stored routines, check constraints, permissions, collation-specific coercions, and runtime data errors are outside static analysis.
- **System catalogs**: built-in system schemas (`information_schema`, `pg_catalog`, `sqlite_master`) are not preloaded unless explicitly declared in the `AnalysisContext`.
- **Conservative expression typing**: arithmetic and function return types fall back to `TypeCategory::Unknown` and `Nullability::Unknown` when dialect coercions depend on runtime values or unmodeled functions.
- **Views**: `CREATE VIEW` derives its output `RowShape` from its defining query at analysis time; if a view selects `*` from an undeclared table, its shape remains open (`complete: false`).

### MySQL

- Table names are compared case-sensitively (`lower_case_table_names=0`); column and output names are compared ASCII case-insensitively.
- Without a `SearchPath`, the current database defaults to `(current)`.
- See the [MySQL package](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-mysql/README.md#limitations).

### PostgreSQL

- Unquoted identifiers fold to lowercase; quoted identifiers preserve case; comparisons are case-sensitive after folding.
- Standard conforming strings (`standard_conforming_strings = on`) and UTF-8 encoding are assumed.
- See the [PostgreSQL package](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-postgres/README.md#limitations).

### SQLite

- A `SearchPath` must start with `main`.
- `INSERT`, `UPDATE`, and `DELETE` against a view are not rejected because writability depends on `INSTEAD OF` triggers outside the static schema.
- See the [SQLite package](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-semantics-sqlite/README.md#limitations).
