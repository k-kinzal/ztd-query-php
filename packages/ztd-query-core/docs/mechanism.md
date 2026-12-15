# Zero Table Dependency

Zero Table Dependency (ZTD) is a model for unit testing SQL. It evaluates SQL on a real database engine without reading from or writing to any physical table, so that SQL can be tested like a pure function: the input is the data the test provides, and the output is the result of the query.

## References

- [Zero Table Dependency (ZTD) - Theoretical Overview](https://github.com/mk3008/rawsql-ts/blob/main/docs/guide/ztd-theory.md)
- [Ultra-fast SQL Unit Testing with rawsql-ts/pg-testkit](https://zenn.dev/mkmonaka/articles/c2413d99ae67bb) (Japanese)
- [rawsql-ts](https://github.com/mk3008/rawsql-ts), the reference implementation for PostgreSQL

## The problem

A conventional SQL test depends on physical tables as external state. The tables have to be created by migrations, filled by seeding, and cleaned up afterwards, and tests that share them conflict when they run in parallel. These costs come from the tables, not from the SQL: what SQL operates on is data, and a physical table is only one place to keep it. If SQL is evaluated without physical tables, the costs disappear.

## What ZTD is

ZTD evaluates SQL with two properties:

- **It uses a real database engine.** Parsing, type resolution, functions, and parameter handling behave exactly as in production, unlike a mock.
- **It never reads from or writes to a physical table.** Evaluation has no side effects and does not depend on external state.

As a result, tests need no migrations, seeding, or cleanup, do not conflict with each other, run in parallel, and give deterministic results.

What a statement comes to through ZTD is bound to what it comes to on the database:

- A statement the database runs successfully runs successfully through ZTD, with the same result: the same rows read back, the same number of affected rows, and the same rows in the tables afterwards.
- A statement the database refuses is refused through ZTD.

Which error a refused statement reports is not part of this: ZTD reports the error the database would report where it can, but a statement two rules of the database would both refuse may be refused for the other rule.

## How ZTD works

ZTD combines five mechanisms.

### CTE Shadowing

Every table a query references is overridden by a common table expression (CTE) of the same name that holds the test data. A CTE takes precedence over a physical table of the same name, so the query sees only the CTE, and the physical table is hidden even if it exists.

```sql
-- Original
SELECT * FROM users WHERE id = 1;

-- ZTD
WITH users AS (
    SELECT 1 AS id, 'alice' AS name
    UNION ALL
    SELECT 2 AS id, 'bob' AS name
)
SELECT * FROM users WHERE id = 1;
```

Reads from physical tables are thereby replaced by reads from virtual tables.

### Result-SELECT Query

A statement with side effects, such as INSERT, UPDATE, DELETE, or MERGE, is not executed. Instead, the result it would produce is reproduced by a SELECT over the shadowed tables. For unit testing the result is what matters, so this is sufficient.

A statement with a RETURNING clause becomes a SELECT that returns the same rows:

```sql
-- Original
UPDATE users SET name = 'Alice' WHERE id = $1 RETURNING id, name;

-- ZTD
WITH users AS (
    SELECT 1 AS id, 'alice' AS name
    UNION ALL
    SELECT 2 AS id, 'bob' AS name
)
SELECT id, 'Alice' AS name FROM users WHERE id = $1;
```

A statement without RETURNING becomes a SELECT that counts the rows it would affect:

```sql
-- ZTD
WITH users AS (...)
SELECT count(*) FROM users WHERE id = $1;
```

The same applies to each kind of statement:

| Statement | Result-SELECT Query |
|-----------|---------------------|
| INSERT | Selects the rows of its VALUES or SELECT source, with the RETURNING columns, or counts them |
| UPDATE | Selects the rows its WHERE condition matches, with the SET values in place of the old ones, or counts them |
| DELETE | Selects the rows its WHERE condition matches, or counts them |
| MERGE | Counts the rows each WHEN clause would act on |

### Write Rules

The result-SELECT query has the database evaluate every value a write proposes: its expressions, its defaults, its type conversions. What the database then does with the proposed rows is decided by rules ZTD states for each database, not by the rewritten SQL:

- **Value rules** decide a value the database stores in place of the one proposed, such as the implicit default MySQL writes in place of a NULL in a NOT NULL column. The statement reads that value again, to find the rows it collides with and to evaluate an upsert, so a value rule is rendered into the result-SELECT query.
- **Row requirements** decide whether a proposed row is refused, such as a NULL left in a NOT NULL column. A row can tell where each of its values comes from, a value the statement gives or the column's own default, because a database refuses the two differently.
- **Counting rules** decide how many rows a write affects, row by row, against the rows the table holds when each row is written, such as MySQL counting a REPLACE that deletes a row as two.

Each rule is an object over rows held in memory, tested alone and in composition without a database, and each is checked against the database by enumerating the combinations it depends on, statement form, `sql_mode`, the rows written and the rows already held, and comparing the database with ZTD for each.

### Query Conversion

CTE Shadowing and Result-SELECT Query require transforming SQL. The SQL is parsed into a syntax tree, and the conversion finds the kind of statement and the tables and columns it uses, adds the shadowing CTEs, and rewrites write statements into SELECT statements. The conversion preserves the meaning of the query, its placeholders, and its syntactic structure.

### SQL Interceptor

The conversion is applied at run time, by intercepting the SQL a database driver sends. Existing SQL, handwritten or generated by an ORM, runs unchanged, and the application needs no special API or DSL.

## Scope

ZTD is specialized for unit testing the logic of SQL. The following are outside its scope:

| Area | Reason |
|------|--------|
| Transaction consistency across several operations | Each statement is evaluated as a function of the data it is given |
| Stateful processing such as ETL flows | The model has no physical state to carry between steps |
| Physical optimization: locks, indexes, and execution plans | No physical table is accessed, so I/O and index effects cannot be observed |
| Database-dependent features: stored procedures, triggers, and views | They run inside the database and are not reached by rewriting the SQL the application sends |
