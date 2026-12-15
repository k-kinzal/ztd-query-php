# MySQL SQL Specification for ZTD

This document defines how ZTD (Zero Table Dependency) handles MySQL SQL statements. ZTD simulates query results without modifying the physical database by using CTEs to shadow tables and virtualize writes.

## Overview

ZTD categorizes SQL statements into three handling modes:

| Mode | Description |
|------|-------------|
| **Rewrite** | Transform the query using CTE shadowing to simulate the operation |
| **Ignored** | Statement has no effect (by design, e.g., transaction control) |
| **Unsupported** | Follows Unsupported SQL behavior (ignore/notice/exception/passthrough) |

---

## DML (Data Manipulation Language)

### SELECT

| Mode | Behavior |
|------|----------|
| Rewrite | Apply CTE shadowing to inject virtual mutations from ShadowStore |

**Supported Syntax:**
- `SELECT ... FROM ...` - Basic select
- `SELECT ... WHERE ...` - Conditional select
- `SELECT ... JOIN ...` - Join operations (INNER, LEFT, RIGHT, CROSS, NATURAL)
- `SELECT ... GROUP BY ...` - Aggregation
- `SELECT ... HAVING ...` - Aggregate filtering
- `SELECT ... ORDER BY ...` - Sorting
- `SELECT ... LIMIT ... OFFSET ...` - Pagination
- `SELECT ... UNION [ALL] ...` - Set union
- `SELECT ... EXCEPT ...` - Set difference
- `SELECT ... INTERSECT ...` - Set intersection
- `SELECT ... (subquery)` - Subqueries
- `WITH ... SELECT ...` - Common Table Expressions
- `WITH RECURSIVE ... SELECT ...` - Recursive CTEs
- `SELECT ... WINDOW ...` - Window function definitions
- `SELECT ... PARTITION (...)` - Reads the rows of the named partitions
- `SELECT ... FOR UPDATE` - Row locking (lock ignored, CTE applied)
- `SELECT ... FOR SHARE` - Shared locking (lock ignored, CTE applied)
- `SELECT ... LOCK IN SHARE MODE` - Shared locking (lock ignored, CTE applied)

**Unsupported Syntax:**
- `SELECT ... INTO OUTFILE ...` - File output not supported
- `SELECT ... INTO DUMPFILE ...` - File output not supported
- `SELECT ... INTO @var` - Variable assignment not supported

### INSERT

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Transformation:**
```sql
-- Original
INSERT INTO users (id, name) VALUES (1, 'Alice')

-- Transformed (Result Select)
SELECT 1 AS id, 'Alice' AS name
```

**Supported Syntax:**
- `INSERT INTO ... VALUES (...)` - Single row insert
- `INSERT INTO ... VALUES (...), (...)` - Multi-row insert
- `INSERT INTO ... SET col=val` - SET syntax insert
- `INSERT ... SELECT ...` - Insert from subquery
- `INSERT ... ON DUPLICATE KEY UPDATE` - Upsert
- `INSERT IGNORE ...` - Skip duplicates
- `INSERT ... WITH ... SELECT ...` - CTE in the inserted query (MySQL does not accept `WITH` before `INSERT`)
- `INSERT LOW_PRIORITY ...` - Priority hint (ignored)
- `INSERT DELAYED ...` - Delayed hint (ignored)
- `INSERT HIGH_PRIORITY ...` - Priority hint (ignored)

**Unsupported Syntax:**
- `INSERT ... PARTITION (...)` - Writing into named partitions is not simulated

**AUTO_INCREMENT keys:**

An `INSERT` or `REPLACE` gives an `AUTO_INCREMENT` column the key MySQL would give it, in every form: a row that leaves the column out, gives it `DEFAULT`, `NULL`, or `0` (unless `sql_mode` has `NO_AUTO_VALUE_ON_ZERO`) gets the next key. This holds when the value is only known as the statement runs, such as a parameter bound to `NULL` or `0`, an expression, or a row of `INSERT ... SELECT`.

The keys the statement generated are read off the rows it produced, so after it:
- `PDO::lastInsertId()` and `ZtdMysqli::lastInsertId()` report the key MySQL reports: the first key generated for the statement, otherwise the key of the last row it wrote, otherwise `0`. `SELECT LAST_INSERT_ID()` through `ZtdMysqli` answers the first generated key once a row was inserted with it.
- The table's counter moves as MySQL's does: past every key a row holds, generated or given (also through a parameter or an expression), and past the keys MySQL reserved for the statement but did not use. MySQL first reserves as many keys as `VALUES` lists rows, or one key for the rows of a query. When a row needs a key past what was reserved, because the keys were used up or a given key moved the counter past them, MySQL reserves as many keys as rows of the listed count are still to come, or else twice as many as the time before. So `INSERT INTO t (id, name) VALUES (7, 'a'), (NULL, 'b')` leaves the next key at 10, `VALUES (NULL, 'a'), (5, 'b'), (NULL, 'c')` leaves it at 7, and an `INSERT ... SELECT` of two generated rows skips one key. A key is not reused after its row is deleted.

### REPLACE

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Supported Syntax:**
- `REPLACE INTO ... VALUES (...)` - Replace insert
- `REPLACE INTO ... SET col=val` - SET syntax replace
- `REPLACE ... SELECT ...` - Replace from subquery
- `REPLACE LOW_PRIORITY ...` - Priority hint (ignored)
- `REPLACE DELAYED ...` - Delayed hint (ignored)

Rows are replaced one after another, as MySQL replaces them: a row deletes every row it collides with on the primary key or a UNIQUE key, including a row an earlier row of the same statement wrote, so `REPLACE INTO t VALUES (1, 'a'), (1, 'b')` leaves the single row `(1, 'b')`.

### Affected rows of INSERT, REPLACE and ON DUPLICATE KEY UPDATE

The number of affected rows is counted row by row, as MySQL counts it:

| Row | Counts |
|-----|--------|
| Inserted, colliding with no row | 1 |
| Left out by `INSERT IGNORE` | 0 |
| `ON DUPLICATE KEY UPDATE` that changes the row it collides with | 2 |
| `ON DUPLICATE KEY UPDATE` that leaves the row as it was | 0 |
| `REPLACE` | 1 for the row written, plus 1 for each row it deletes |

MySQL looks for the rows a `REPLACE` collides with in the order it keeps the table's keys: the primary key, then the UNIQUE keys whose columns are all NOT NULL, then the other UNIQUE keys, each in declaration order. It deletes the row of each collision, except a collision on the last of these keys in a table no foreign key references: that row is updated in place, which counts nothing more when the new row is the same as it and 1 more when it is not. So in a table whose only key is its primary key, replacing a row by the same row counts 1 and by a changed row 2; in a table with a primary key and a UNIQUE key, or one a foreign key references, both count 2.

### UPDATE

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Transformation:**
```sql
-- Original
UPDATE users SET name = 'Bob' WHERE id = 1

-- Transformed (Result Select with CTE shadowing)
WITH __ztd_users AS (
  SELECT * FROM users
  UNION ALL SELECT ... -- previous mutations
)
SELECT id, 'Bob' AS name FROM __ztd_users WHERE id = 1
```

**Supported Syntax:**
- `UPDATE ... SET ... WHERE ...` - Single table update
- `UPDATE ... SET ... ORDER BY ... LIMIT ...` - Limited update
- `UPDATE t1, t2 SET ... WHERE ...` - Multi-table update
- `UPDATE ... JOIN ... SET ...` - Join update
- `WITH ... UPDATE ...` - CTE with UPDATE
- `UPDATE LOW_PRIORITY ...` - Priority hint (ignored)
- `UPDATE IGNORE ...` - Error ignore hint (applied)

**Unsupported Syntax:**
- `UPDATE ... PARTITION (...)` of a table partitioned by HASH or KEY, whose partitions ZTD cannot tell apart

**Row order:** A single-table UPDATE without `ORDER BY` meets the rows in the order of the table's clustered index,
as InnoDB scans the table: see [Row Order](#row-order). It decides which rows `LIMIT` keeps, which row an UPDATE
refuses first, and whether a row takes a key another row still holds.

### DELETE

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Transformation:**
```sql
-- Original
DELETE FROM users WHERE id = 1

-- Transformed (Result Select with CTE shadowing)
WITH __ztd_users AS (
  SELECT * FROM users
  UNION ALL SELECT ... -- previous mutations
)
SELECT * FROM __ztd_users WHERE id = 1
```

**Supported Syntax:**
- `DELETE FROM ... WHERE ...` - Single table delete
- `DELETE FROM ... ORDER BY ... LIMIT ...` - Limited delete
- `DELETE ... USING ...` - USING syntax delete
- `DELETE t1 FROM t1 JOIN t2 ...` - Join delete
- `DELETE t1, t2 FROM ...` - Multi-table delete
- `WITH ... DELETE ...` - CTE with DELETE
- `DELETE LOW_PRIORITY ...` - Priority hint (ignored)
- `DELETE QUICK ...` - Quick hint (ignored)
- `DELETE IGNORE ...` - Error ignore hint (applied)

**Unsupported Syntax:**
- `DELETE FROM t PARTITION (...)` - Writing into named partitions is not simulated

**Row order:** A single-table DELETE without `ORDER BY` meets the rows in the order of the table's clustered index,
so `LIMIT` removes the first rows in that order: see [Row Order](#row-order).

### TRUNCATE

| Mode | Behavior |
|------|----------|
| Rewrite | Clear all virtual data for the table in ShadowStore |

**Supported Syntax:**
- `TRUNCATE TABLE ...`

### LOAD DATA

| Statement | Mode | Behavior |
|-----------|------|----------|
| `LOAD DATA LOCAL INFILE` | Rewrite | Read the file on the client, as MySQL reads `LOCAL` input, and simulate the INSERT of its rows |
| `LOAD DATA INFILE` (without `LOCAL`) | Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |
| `LOAD XML` | Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |

With `LOCAL`, the client sends its own file, so the file ZTD reads is the file MySQL would load. Each line becomes a
row, written as an `INSERT IGNORE`, or as a `REPLACE` when the statement says `REPLACE`: MySQL reads `LOCAL` input
as if `IGNORE` were given, because it cannot stop the client sending the rest of the file.

Without `LOCAL`, MySQL reads the file on the server host, only where `secure_file_priv` allows the path and the
account has the `FILE` privilege, and refuses the statement otherwise. ZTD never reads the server's file, so it cannot
reproduce the load: the statement is refused as unsupported, with the category `LOAD DATA without LOCAL cannot be
simulated`, for which `isNotSimulated()` answers true, before its table is looked up, so a table the session does
not know is not reported as unknown.

**Supported Syntax (with `LOCAL`):**
- `LOAD DATA LOCAL INFILE '...' INTO TABLE ...` - Tab-separated fields and newline-terminated lines by default
- `REPLACE` / `IGNORE` - Replace or skip a row that collides on a key
- `FIELDS` (or `COLUMNS`) `TERMINATED BY`, `[OPTIONALLY] ENCLOSED BY`, `ESCAPED BY`
- `LINES STARTING BY`, `LINES TERMINATED BY`
- `IGNORE n LINES` / `IGNORE n ROWS` - Skip the first lines of the file
- `(col_or_@var, ...)` - The columns and user variables each field is read into
- `SET col = expr` - Assignments that may read the user variables of the line
- `LOW_PRIORITY`, `CONCURRENT` - Hints (ignored)

**Unsupported Syntax:**
- `LOAD DATA INFILE` without `LOCAL` - The server's file cannot be read
- `LOAD XML` - XML input is not simulated
- `PARTITION (...)` - Loading into named partitions is not simulated
- `CHARACTER SET` - Converting the file from another character set is not simulated
- Fixed-row input (`FIELDS TERMINATED BY ''` or `LINES TERMINATED BY ''`), and an enclosure or escape longer than one byte
- Assigning a generated column, or naming a column the table does not have
- A file the client cannot read

### CALL / DO / HANDLER

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |

**Reason:** These operations are opaque or too complex to simulate:
- `CALL` - Stored procedure results cannot be predicted
- `DO` - Expression execution has no visible output
- `HANDLER` - Low-level table access

---

## DDL (Data Definition Language)

ZTD manages DDL virtually within SchemaRegistry. Physical database schema is never modified.

### CREATE TABLE

| Mode | Behavior |
|------|----------|
| Rewrite | Register virtual table in SchemaRegistry |

**Supported Syntax:**
- `CREATE TABLE ...` - Create virtual table
- `CREATE TABLE IF NOT EXISTS ...` - Conditional create
- `CREATE TABLE ... LIKE ...` - Copy structure from existing table
- `CREATE TABLE ... AS SELECT ...` - Create from query result
- `CREATE TEMPORARY TABLE ...` - Temporary table (treated as a normal table, except as described below)

A temporary table may take the name of a table that is not temporary, and hides it until it is dropped, as in MySQL:
every statement that names the table reads and writes the temporary table, and the other table keeps its definition
and rows. `CREATE TABLE` of that name is refused (error 1050) only while the hidden table exists; otherwise it creates
a table that stays hidden under the temporary one. `DROP TABLE` and `DROP TEMPORARY TABLE` drop the temporary table
first, after which the hidden table, its definition and its rows are visible again. `ALTER TABLE ... RENAME TO` of a
temporary table puts back the table it hid under its old name and hides the table of its new name; a table that is
not temporary renamed to the name of a temporary table stays hidden under it. Only a table of the same kind makes a
name taken for `CREATE TABLE` and `RENAME TO`.

**Checks:**

ZTD never sends a `CREATE TABLE` to MySQL. It refuses a statement MySQL would refuse, and reports the error MySQL
reports first. The refusal is an `InvalidStatementException` that carries MySQL's SQLSTATE, error code and message.
Two errors use the reasons ZTD gives them for any other statement instead: a column the table lacks
(`unknown_column`) and a column declared twice (`duplicate_column`). MySQL 8.0.44, 8.4.7 and 9.1.0 check a statement
that declares its columns in this order:

1. `CHECK` constraints. First, one declared with a column that names another column: `Column check constraint
   '<name>' references other column.` (error 3813). Then, one naming a column the table lacks: `Check constraint
   '<name>' refers to non-existing column '<column>'.` (error 3820). Unnamed constraints are named
   `<table>_chk_<n>`, in declaration order.
2. A table that already exists. MySQL looks no further: it refuses the statement (`TableAlreadyExistsException`,
   error 1050), or with `IF NOT EXISTS` does nothing, whatever else is wrong with the statement.
3. A column declared twice (`duplicate_column`, error 1060).
4. The keys, one at a time in declaration order, including the `PRIMARY KEY` and `UNIQUE` attributes of columns.
   For each key, MySQL refuses:
   1. a second primary key: `Multiple primary key defined` (error 1068);
   2. a key named `PRIMARY` that is not the primary key: `Incorrect index name '<name>'` (error 1280);
   3. a name an earlier key has: `Duplicate key name '<name>'` (error 1061);
   4. a column the table lacks (`unknown_column`, error 1072), or a column named twice in the key: `Duplicate column
      name '<column>'` (error 1060), checked in the order the key names its columns.

   A key without a name takes the name of its first column, with the first suffix `_2`, `_3`, ... that no earlier
   key has. A later key that gives itself that name is refused. A functional key without a name takes no name a
   later key could repeat. A foreign key brings an index, named by its `CONSTRAINT` name, else by its index name,
   else after its first column. MySQL drops that index when a key declared before it, or a later key that is not
   such an index, begins with its columns; of two such indexes, it keeps the longer one, or else the later one.
5. The foreign keys, one at a time in declaration order. For each, MySQL refuses:
   1. a foreign key of a temporary table: `Cannot add foreign key constraint` (error 1215);
   2. a foreign key that does not reference as many columns as it has: `Incorrect foreign key definition for
      '<name>': Key reference and table reference don't match` (error 1239). The name is `foreign key without
      name` when the constraint has no name;
   3. a constraint name an earlier foreign key has: `Duplicate foreign key constraint name '<name>'` (error 1826);
   4. a referenced table that does not exist: `Failed to open the referenced table '<table>'` (error 1824);
   5. a referenced column the referenced table lacks: `Failed to add the foreign key constraint. Missing column
      '<column>' for constraint '<name>' in the referenced table '<table>'` (error 3734).

   An unnamed foreign key is named `<table>_ibfk_<n>`, counting unnamed foreign keys only. A table with an engine
   other than InnoDB (`ENGINE = MyISAM`) keeps no foreign keys, so MySQL refuses only the first two. MySQL 8.0 to
   8.4 ignore a column's `REFERENCES` attribute and refuse a foreign key that names no referenced columns. MySQL 9.0
   and later make a foreign key of the attribute. When a foreign key names no referenced columns, they reference
   the primary key of the referenced table, and refuse the foreign key with error 1239 when that table has no
   primary key, does not exist, or has a primary key with a different number of columns.
6. A table without a visible column: `A table must have at least one visible column.` (error 4028). MySQL 8.0 and
   8.4 check this here. MySQL 8.1 to 8.3, and 9.0 and later, check it right after the `CHECK` constraints, before
   looking for the table.
7. A `CHECK` constraint name declared twice, ignoring letter case: `Duplicate check constraint name '<name>'.`
   (error 3822).
8. A column that a generated column's expression names but the table lacks (`unknown_column`).

With 8.0 and 8.4, MySQL refuses `CREATE TABLE ... (columns) AS SELECT ...` with error 4028 when all its columns are
`INVISIBLE` and its query returns no column under another name. ZTD refuses it too. ZTD does not simulate any other
`CREATE TABLE` that declares columns as well as a query.

ZTD checks foreign keys as MySQL does with `foreign_key_checks = 1`. ZTD does not check what depends on column types
or on the indexes of the referenced table. Such statements are accepted where MySQL refuses them with these errors:
- the referenced columns have no index (error 1822, or 6125 in 8.4 and later);
- referencing and referenced columns have incompatible types (error 3780);
- a `NOT NULL` column has `ON DELETE SET NULL` (error 1830);
- a prefix length is given for a column that is not a string (error 1089);
- a `FULLTEXT` key is on a column that is not a string (error 1283).

### ALTER TABLE

| Mode | Behavior |
|------|----------|
| Rewrite | Modify virtual table structure in SchemaRegistry |

**Supported Operations:**
- `ADD COLUMN` - Add virtual column
- `ADD [COLUMN] (col1, col2, ...)` - Add multiple columns
- `DROP COLUMN` - Remove virtual column
- `MODIFY COLUMN` - Modify column definition
- `CHANGE COLUMN` - Rename and modify column
- `ALTER COLUMN ... SET DEFAULT` - Set default value
- `ALTER COLUMN ... DROP DEFAULT` - Remove default value
- `ADD PRIMARY KEY` - Add primary key
- `DROP PRIMARY KEY` - Remove primary key
- `ADD UNIQUE`, `ADD CONSTRAINT ... UNIQUE` - Add unique key
- `DROP INDEX`, `DROP KEY` - Remove a unique key
- `ADD FOREIGN KEY` - Add foreign key definition
- `DROP FOREIGN KEY` - Remove foreign key definition
- `ADD CONSTRAINT ... CHECK`, `ADD CHECK` - Add check constraint definition
- `DROP CONSTRAINT`, `DROP CHECK` - Remove constraint definition
- `RENAME TO` - Rename virtual table
- `RENAME COLUMN` - Rename column
- `ALGORITHM = ...`, `LOCK = ...`, `WITH VALIDATION` - Accepted; they change how the server performs the change, not its result

Several actions in one statement apply in order, as MySQL applies them. A column that is renamed, redefined or added
takes its value from the column it replaces, cast to its new type, or its default.

The rows the table already holds are checked against what it declares afterwards, as MySQL checks them when it copies
the table, and a statement they break is refused and leaves the table and its definition as they were:

- A NULL in a column that has become NOT NULL (`MODIFY`, `CHANGE`, or `ADD PRIMARY KEY` over a nullable column) is
  refused with `NotNullViolationException`, where MySQL refuses with error 1138 (`Invalid use of NULL value`). An
  added NOT NULL column without a default holds MySQL's implicit default (0, the empty string, the first ENUM member,
  the JSON null, midnight for a TIME, the zero timestamp for a TIMESTAMP); a DATE, DATETIME or spatial column has no
  implicit default a strict server accepts, so adding one to a table that holds a row is refused too.
- A row repeating another on a primary or unique key the table now has is refused with `DuplicateKeyException`,
  where MySQL refuses with error 1062. Rows are checked in the order MySQL copies them, the order of the table's
  clustered index before the statement ([Row Order](#row-order)), each for a NULL first, so a statement breaking
  both is refused for whichever the first offending row breaks. A key with a NULL in it repeats nothing.
- A foreign key the statement adds is checked against the rows of the table it references, and a row referencing no
  row is refused with `ForeignKeyViolationException`, where MySQL refuses with error 1452.

An added AUTO_INCREMENT column numbers the rows from 1 in the same order, and CHECK constraints are checked in it, so
of two rows breaking different constraints the first one copied decides the constraint reported.

ZTD checks as a strict `sql_mode` and `foreign_key_checks = 1` do; it does not model a non-strict mode, which fills
the implicit default instead of refusing a NULL, nor `SET foreign_key_checks = 0`. Values are compared as PHP compares
them, so two strings a case-insensitive collation treats as equal are not a repetition to ZTD.

**Unsupported Operations:**
- Plain, FULLTEXT and SPATIAL index operations (`ADD INDEX`, `ADD KEY`, `DROP INDEX` of an index that is not a unique key, `RENAME INDEX`)
- `ORDER BY`, `CONVERT TO CHARACTER SET`, `ENGINE = ...` and other table options
- Partition operations

### DROP TABLE

| Mode | Behavior |
|------|----------|
| Rewrite | Remove virtual table from SchemaRegistry |

**Supported Syntax:**
- `DROP TABLE ...`
- `DROP TABLE IF EXISTS ...`
- `DROP TEMPORARY TABLE ...` - Drops only a table created with `CREATE TEMPORARY TABLE`; any other table is unknown, as MySQL reports it (error 1051), or left as it is with `IF EXISTS`

A temporary table is dropped before the table of the same name it hides, which is then visible again.

### Other DDL

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |

**Unsupported Objects:**
- INDEX, DATABASE, SCHEMA, VIEW, PROCEDURE, FUNCTION
- TRIGGER, EVENT, USER, ROLE, SERVER, TABLESPACE
- LOGFILE GROUP, RESOURCE GROUP, SPATIAL REFERENCE SYSTEM

---

## TCL (Transaction Control Language)

| Mode | Behavior |
|------|----------|
| Ignored | Transaction statements have no effect (by design) |

**Design Decision:** ZTD manages virtual state through fixtures, making explicit transaction control unnecessary. Transaction statements are silently ignored rather than treated as unsupported.

**Ignored Statements:**
- `START TRANSACTION` / `BEGIN` / `BEGIN WORK`
- `COMMIT` / `COMMIT WORK` / `COMMIT AND [NO] CHAIN`
- `ROLLBACK` / `ROLLBACK WORK` / `ROLLBACK AND [NO] CHAIN`
- `SAVEPOINT` / `RELEASE SAVEPOINT` / `ROLLBACK TO SAVEPOINT`
- `SET TRANSACTION ...` / `SET autocommit = ...`
- `XA START/BEGIN/END/PREPARE/COMMIT/ROLLBACK/RECOVER`

---

## DCL (Data Control Language)

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |

**Unsupported Categories:**
- `GRANT ... TO ...` / `REVOKE ... FROM ...`
- `CREATE/ALTER/DROP USER`
- `CREATE/DROP ROLE`
- `SET ROLE ...` / `SET DEFAULT ROLE ...` / `SET PASSWORD ...`

---

## Utility Statements

### Information Retrieval

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception/passthrough) |

**Unsupported Statements:**
- `SHOW DATABASES/TABLES/COLUMNS/INDEX/STATUS/VARIABLES/...`
- `SHOW CREATE TABLE/DATABASE/VIEW/...`
- `DESCRIBE/DESC/EXPLAIN ...`

> **Note:** ZTD works with fixtures, not real database metadata. These statements are unsupported by default.

### Session Management

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception/passthrough) |

**Unsupported Statements:**
- `SET NAMES/CHARACTER SET ...` - Charset setting
- `SET [GLOBAL/SESSION] ...` - Variable setting

`USE ...` runs on the server as written. The session keeps the tables of each database apart and, from the next statement, reads and writes those of the database the server switched to.

### Maintenance / Locking / Cache / Server Admin

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception) |

**Unsupported Categories:**
- `ANALYZE/CHECK/CHECKSUM/OPTIMIZE/REPAIR TABLE`
- `LOCK/UNLOCK TABLES`
- `FLUSH/RESET/CACHE INDEX`
- `KILL/SHUTDOWN/RESTART`
- `INSTALL/UNINSTALL PLUGIN/COMPONENT`
- `PREPARE/EXECUTE/DEALLOCATE PREPARE`
- `START/STOP SLAVE/REPLICA`
- `CHANGE MASTER/REPLICATION SOURCE TO`

---

## Multiple Statements

| Mode | Behavior |
|------|----------|
| Rewrite | Process each statement sequentially via `rewriteMultiple()` |

**Supported:**
```sql
SELECT 1; SELECT 2
INSERT INTO t VALUES (1); UPDATE t SET x = 2
```

**Result:** `MultiRewritePlan` containing individual `RewritePlan` for each statement.

**Result Retrieval:** Use `nextRowset()` to iterate through result sets.

---

## Unsupported SQL Handling

When an unsupported SQL statement is executed, behavior depends on configuration. Each statement pattern can be configured with a specific behavior.

### Behavior Modes

| Mode | Description |
|------|-------------|
| `ignore` | Silently ignore, return empty result |
| `notice` | Log warning, continue with empty result |
| `exception` | Throw `UnsupportedSqlException` |
| `passthrough` | Execute against real database as-is |

### Per-Statement Configuration

Different behaviors can be configured per SQL pattern:

| Pattern | Behavior | Reason |
|---------|----------|--------|
| `SET NAMES` | `passthrough` | Affects connection encoding |
| `SET sql_mode` | `passthrough` | Affects SQL parsing behavior |
| `SHOW TABLES` | `passthrough` or `ignore` | Metadata query |
| `CREATE DATABASE` | `exception` | Should not be used in tests |
| `CALL ...` | `exception` | Stored procedures not supported |
| Default | `ignore` | Fallback for unspecified patterns |

### Recommended Configurations

| Environment | Default Behavior | Notes |
|-------------|-----------------|-------|
| Development | `notice` | Identify unsupported SQL while continuing work |
| CI/Testing | `exception` | Detect unexpected unsupported SQL |
| Production-like | `ignore` | Test actual application behavior |

---

## Error Handling

ZTD manages both virtual schema (SchemaRegistry) and virtual data (ShadowStore). Error handling must consider the interaction between virtual and real database state.

### Error Detection Layers

```
┌─────────────────────────────────────────────────────────────┐
│  1. SQL Parser                                              │
│     └─ Syntax errors detected before execution              │
├─────────────────────────────────────────────────────────────┤
│  2. ZTD Virtual Layer                                       │
│     └─ Schema/constraint checks against virtual state       │
├─────────────────────────────────────────────────────────────┤
│  3. Database Engine                                         │
│     └─ Errors from actual query execution                   │
└─────────────────────────────────────────────────────────────┘
```

### Schema Errors

#### Non-existent Table

| Operation | Detection | Behavior |
|-----------|-----------|----------|
| SELECT FROM unknown_table | ZTD | `SchemaNotFoundException` |
| INSERT INTO unknown_table | ZTD | `SchemaNotFoundException` |
| UPDATE unknown_table | ZTD | `SchemaNotFoundException` |
| DELETE FROM unknown_table | ZTD | `SchemaNotFoundException` |
| DROP TABLE unknown_table | ZTD | `SchemaNotFoundException` |
| ALTER TABLE unknown_table | ZTD | `SchemaNotFoundException` |

An `INSERT` or `REPLACE` into a table the session does not know, in any form, is reported as `UnknownSchemaException` and handled as configured by `unknownSchemaBehavior`: passed through, MySQL refuses it itself (`42S02`, error 1146). ZTD never simulates rows into a table nothing declared.

#### Dropped Table

A table dropped in the session is gone for the session, whatever the physical database still holds under its name. A statement that reads or writes it (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, `TRUNCATE`, also through a join or a subquery) is refused whatever `unknownSchemaBehavior` says, as MySQL refuses a table that does not exist: `Table '<database>.<table>' doesn't exist` (SQLSTATE `42S02`, error 1146), or `No database selected` (`3D000`, error 1046) without a current database. The refusal is a `RemovedTableException`, which carries the SQLSTATE and the error code. A later `CREATE TABLE` of the name creates an empty table.

**Design Decision:** ZTD requires all referenced tables to be registered in SchemaRegistry. If a table schema is not found, ZTD throws `SchemaNotFoundException` before query execution.

**Example:**
```php
// unknown_table is not registered in SchemaRegistry
$pdo->query('SELECT * FROM unknown_table WHERE id = 1');
// Throws SchemaNotFoundException (before any DB execution)
```

#### Non-existent Column

| Operation | Detection | Behavior |
|-----------|-----------|----------|
| SELECT unknown_col FROM t | Database | Error from the database |
| INSERT INTO t (unknown_col) | ZTD | `InvalidStatementException` (`unknown_column`) |
| UPDATE t SET unknown_col = 1 | ZTD | `InvalidStatementException` (`unknown_column`) |
| DELETE FROM t WHERE unknown_col = 1 | ZTD | `InvalidStatementException` (`unknown_column`) |
| ALTER TABLE t DROP unknown_col | ZTD | `InvalidStatementException` (`unknown_column`) |
| ALTER TABLE t MODIFY unknown_col | ZTD | `InvalidStatementException` (`unknown_column`) |

**Design Decision:** A read is sent to the database, so the database reports a column the CTE does not define. A simulated write or schema change never reaches the database, so ZTD binds it against the session's tables and refuses a column the table does not have, as MySQL would with error 1054. The refusal's reason is `unknown_column`.

**Example:**
```sql
-- Schema: users (id INT, email VARCHAR)
-- Original
SELECT unknown_col FROM users WHERE id = 1

-- Rewritten (CTE defines only id and email)
WITH users AS (
  SELECT 1 AS id, 'alice@example.com' AS email
)
SELECT unknown_col FROM users WHERE id = 1
-- Error from the database: Unknown column 'unknown_col'
```

```php
// Schema: users (id INT, email VARCHAR)
$pdo->exec('UPDATE users SET unknown_col = 1');
// Throws InvalidStatementException before any DB execution
```

#### Unknown DELETE Target

A multi-table DELETE lists the tables it deletes from (`DELETE t1, t2 FROM ...`, `DELETE FROM t1, t2 USING ...`), and each must name a table of its FROM or USING clause, matched as MySQL matches it:

- A table with an alias, a CTE, a derived table or a `JSON_TABLE` is named by its alias, and only by a target without a database: `DELETE o FROM users AS o`.
- A table without an alias is named by its name, in its database: `DELETE users FROM users` and `DELETE shop.users FROM users`, with `shop` the current database.
- Names are compared case-sensitively.

ZTD refuses a target that names no table of the clause, such as `DELETE users FROM users AS u`, `DELETE x FROM users`, or a CTE the clause does not read, as MySQL does: `Unknown table 'x' in MULTI DELETE` (SQLSTATE `42S02`, error 1109). MySQL checks the targets before it opens any table, so the refusal comes before an unknown table or column of the statement, and whether the session knows the tables or not. The refusal is an `InvalidStatementException` with the reason `unknown_delete_target`, which carries the SQLSTATE and the error code, so that the PDO and mysqli adapters raise it as `PDOException` and `mysqli_sql_exception`. A target listed twice, or that names two tables, is refused with the reason `duplicate_alias`, as MySQL refuses it with error 1066.

```php
// Schema: users (id INT)
$pdo->exec('DELETE users FROM users AS u');
// Throws PDOException: SQLSTATE[42S02]: Base table or view not found: 1109 Unknown table 'users' in MULTI DELETE
```

#### Table/Column Already Exists

| Operation | Detection | Behavior |
|-----------|-----------|----------|
| CREATE TABLE existing_table | ZTD | `TableAlreadyExistsException` |
| CREATE TABLE IF NOT EXISTS | ZTD | No action (table already exists) |
| ALTER TABLE t ADD existing_col | ZTD | `ColumnAlreadyExistsException` |

### Empty Fixture Handling

When a table schema exists in SchemaRegistry but has no fixture data, ZTD generates an empty CTE.

| State | Behavior |
|-------|----------|
| Schema registered, no fixture rows | Empty result set (not an error) |
| Schema registered, fixture rows exist | Fixture data returned |

**Example:**
```sql
-- Schema: users (id INT, email VARCHAR) is registered
-- No fixture rows provided

-- Original
SELECT * FROM users WHERE id = 1

-- Rewritten (empty CTE)
WITH users AS (
  SELECT
    CAST(NULL AS SIGNED) AS id,
    CAST(NULL AS CHAR(255)) AS email
  WHERE FALSE  -- Returns 0 rows
)
SELECT * FROM users WHERE id = 1
-- → Empty result set (no error)
```

**Design Decision:** An empty fixture is a valid test state representing "table exists but has no data." This allows testing behavior with empty tables without requiring dummy fixture rows.

### Constraint Violations

ZTD converts INSERT/UPDATE/DELETE to SELECT queries (Result Select Query). Since the database only executes SELECT, it cannot detect constraint violations. Therefore, ZTD must validate constraints before transformation.

#### Primary Key / Unique Constraint

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| Duplicate key in fixture data | ZTD | `DuplicateKeyException` |
| INSERT conflicts with existing fixture | ZTD | `DuplicateKeyException` |
| UPDATE moves a row onto a key another row holds | ZTD | `DuplicateKeyException` |
| `ON DUPLICATE KEY UPDATE` moves the row onto a key another row holds | ZTD | `DuplicateKeyException` |
| `UPDATE IGNORE` row that would repeat a key | ZTD | Row left unchanged, not counted |
| `INSERT IGNORE ... ON DUPLICATE KEY UPDATE` update that would repeat a key | ZTD | Row left unchanged |

**Design Decision:** ZTD checks for duplicates against existing fixture data before Result Select transformation. If a duplicate is found, transformation is aborted and an exception is thrown.

An UPDATE is checked row by row, in the order the rows are read back, as InnoDB checks it: each row is compared with the table as the rows before it left it, so `UPDATE t SET id = id + 1` is refused when a row takes a key that a later row still holds, while `UPDATE t SET id = id + 1 ORDER BY id DESC` is accepted. Without `ORDER BY`, the rows are read back in the order of the clustered index ([Row Order](#row-order)), so `UPDATE t SET id = id - 1` is accepted however the rows were inserted. The row being updated is found by the key it had, so it never collides with itself. A refused statement leaves every row as it was.

**Example:**
```sql
-- Existing Fixture: users (id=1, name='Alice')
-- Original
INSERT INTO users (id, name) VALUES (1, 'Bob')

-- ZTD checks: id=1 already exists in fixture
-- Throws DuplicateKeyException (transformation aborted)
```

#### Foreign Key Constraint

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| Referenced row not in fixture | ZTD | `ForeignKeyViolationException` |

**Design Decision:** ZTD always validates FK references against fixture data.

**Example:**
```sql
-- Fixture: departments (id=1)
-- Original
INSERT INTO users (id, department_id) VALUES (1, 999)

-- ZTD checks: department_id=999 not found in departments fixture
-- Throws ForeignKeyViolationException
```

#### NOT NULL Constraint

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| INSERT or REPLACE with NULL in NOT NULL column | ZTD | `NotNullViolationException`; reported as `Column '<name>' cannot be null` (SQLSTATE `23000`, error 1048) |
| INSERT or REPLACE leaving out, or writing DEFAULT to, a NOT NULL column without a default, in strict mode | ZTD | `NotNullViolationException`; reported as `Field '<name>' doesn't have a default value` (SQLSTATE `HY000`, error 1364) |
| UPDATE setting NULL to NOT NULL column | ZTD | `NotNullViolationException` |
| `ON DUPLICATE KEY UPDATE` setting NULL to NOT NULL column | ZTD | `NotNullViolationException` |

Where MySQL does not refuse it, a NULL in a NOT NULL column of an INSERT, REPLACE or `INSERT ... ON DUPLICATE KEY UPDATE` is replaced by the column's implicit default (0, the empty string, the first ENUM member, or a zero date or time), and the statement reads that value, so an `ON DUPLICATE KEY UPDATE` that reads `VALUES(col)` or the row alias reads the implicit default too:

| The NULL comes from | Strict mode | Outside strict mode | `INSERT IGNORE` |
|---------------------|-------------|---------------------|-----------------|
| A column the row leaves out, or writes `DEFAULT` to, that has no default | Refused (error 1364) | Implicit default | Implicit default |
| A NULL a single row of `VALUES`, `SET` or `DEFAULT VALUES` writes | Refused (error 1048) | Refused (error 1048) | Implicit default |
| A NULL a row of a multi-row `VALUES` or of a query writes | Refused (error 1048) | Implicit default | Implicit default |

Strict mode is `sql_mode` with `STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`. Whether a column is left out is decided row by row, as MySQL decides it: in `VALUES (1, NULL), (2, DEFAULT)` the first row writes NULL and the second leaves the column to its default, and the statement is refused for the first row it refuses. A REPLACE refused leaves the rows it would have replaced in place.

**Design Decision:** ZTD validates NOT NULL constraints using SchemaRegistry metadata.

#### CHECK Constraint (MySQL 8.0.16+)

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| INSERT, REPLACE, UPDATE or ON DUPLICATE KEY UPDATE writing a row that breaks a constraint | Database | Refused: `Check constraint '<name>' is violated.` (SQLSTATE `HY000`, error 3819) |
| ALTER TABLE adding a constraint, or a column with one, that a row of the table breaks | Database | Refused with the same error |
| A constraint whose condition is NULL for the row | Database | The row is kept, as MySQL keeps it |
| A constraint declared `NOT ENFORCED` | - | Not evaluated, as MySQL does not evaluate it |
| INSERT IGNORE or UPDATE IGNORE writing a row that breaks a constraint | Database | The row is left out, or left as it was, as MySQL leaves it with a warning; with ON DUPLICATE KEY UPDATE, a proposed row that breaks one is left out and a row whose update breaks one is left as it was |

**Design Decision:** ZTD does not interpret the condition itself. ZTD asks the database about each row a statement writes, as MySQL checks it: after the row's NOT NULL columns and before its keys, and for the row an upsert proposes even when it conflicts. The statement is refused for the first row, in the order ZTD writes the rows, that breaks an enforced constraint. The rows of a statement are asked about together, with one query over the shadowed table when none of them breaks one. MySQL evaluates the constraints in the order of their names, ignoring case, and reports the first one a row breaks; ZTD asks in that order and reports the same name. A refused statement leaves the session as it was.

The constraints are read from `CREATE TABLE`, `ALTER TABLE` and, for a table the session did not create, from the physical table. An unnamed constraint gets the name MySQL gives it: `<table>_chk_<n>`, numbered from 1 in declaration order by `CREATE TABLE`, and after the highest number the table holds by `ALTER TABLE`. As in MySQL:

- `CREATE TABLE ... LIKE` copies the constraints and renames each `<new table>_chk_<n>`, in the order of their names.
- A statement giving two constraints of a table the same name is refused: `Duplicate check constraint name '<name>'.` (error 3822).
- Dropping a column drops a constraint that names only that column. Dropping or renaming a column any other constraint names is refused: `Check constraint '<name>' uses column '<column>', hence column cannot be dropped or renamed.` (error 3959).
- `ALTER TABLE ... RENAME TO` renames each constraint whose name begins with `<old table>_chk_`, in the same case, to begin with `<new table>_chk_`.

### Row Order

InnoDB keeps a table's rows in its clustered index: the primary key; without one, the first UNIQUE key whose columns
are all NOT NULL (MySQL lists such keys after the primary key, in declaration order); without that, a hidden row ID,
so rows stay in the order they were inserted. A row whose key an UPDATE changes moves to its new place. A statement
that scans the table meets the rows in that order, whatever order they were inserted in:

| Statement | What the order decides |
|-----------|------------------------|
| Single-table `UPDATE` without `ORDER BY` | The row refused first (NOT NULL, CHECK, duplicate key), whether a row takes a key a later row still holds, the rows `LIMIT` keeps |
| Single-table `DELETE` without `ORDER BY` | The rows `LIMIT` removes |
| `ALTER TABLE` | The row refused first, the numbers an added AUTO_INCREMENT column gives |

ZTD reads the rows back in the same order: it orders the SELECT it runs in place of the statement by the columns of
the clustered index, so the server compares the values as it compares the key, by the type and collation the shadowed
table gives them. With `ORDER BY`, the statement's own order is used.

Limits:

- MySQL may read the rows through another index instead, when the condition can be served by one (for example
  `WHERE b > 5` with an index on `b`), and then meets them in that index's order. Which access path the optimizer
  picks depends on the table's statistics, which the shadowed table does not have, so ZTD always uses the
  clustered index order.
- Rows that `ORDER BY` does not tell apart, and the rows of a join (multi-table UPDATE or DELETE, or a single
  target joined to other tables), are met in an order MySQL does not define; ZTD does not order them.
- A `SELECT` without `ORDER BY` has no defined order, and ZTD does not order it.
- An `ALTER TABLE` that MySQL performs in place, such as adding a UNIQUE key alone, sorts the new key's values
  instead of copying the rows, and reports the first repetition in the order of those values; ZTD reports the first
  repetition in copy order, as `ALGORITHM = COPY` does.

### Data Type Errors

ZTD has the server store each value an INSERT, REPLACE, UPDATE, ON DUPLICATE KEY UPDATE or LOAD DATA LOCAL writes in a
field declared with the column's type, so the value is converted, and refused, as MySQL converts and refuses a value
it writes to that column under the session's `sql_mode`. A default is not converted again, as MySQL does not convert
it either.

| Scenario | Strict `sql_mode` | Otherwise, or with `IGNORE` |
|----------|-------------------|-----------------------------|
| Number out of range (`300` in a TINYINT, `100` in a YEAR) | Refused: error 1264, SQLSTATE `22003` | The nearest value in range, or 0000 for a YEAR |
| String too long (`'abcdef'` in a VARCHAR(3)) | Refused: error 1406, SQLSTATE `22001` | The string cut to the column's length |
| Invalid date or time (`'2019-02-30'` in a DATE) | Refused: error 1292, SQLSTATE `22007` | The zero value |
| Text that is not a number (`'abc'` in an INT) | Refused: error 1366, SQLSTATE `HY000` | 0, or the leading number |
| Convertible value (`'1.6'` in an INT) | Stored as MySQL stores it: 2 | Stored as MySQL stores it: 2 |

The refusal is the server's own error, with its SQLSTATE, error code and message, and the statement changes nothing.
A zero date such a write stores reads back as NULL while `sql_mode` holds `NO_ZERO_DATE` or `NO_ZERO_IN_DATE`, as
the shadow's rows are read through `CAST`. ALTER TABLE casts the values of a column it redefines, and does not store
them in this way.
The message differs from MySQL's in two ways: it always names row 1, and for a JSON column it names the column's
table `__ztd_store`. The declared type of a TEXT, BLOB, ENUM, SET, spatial or VECTOR column is not used; its value is
cast as before.

**Example:**
```sql
-- Schema: users (id INT, age TINYINT)
-- Original
INSERT INTO users (id, age) VALUES (1, 300)

-- Result Select: the value of age is stored in a TINYINT field
SELECT
  CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `id`) AS (... `__ztd_value` INT ...) ...) AS SIGNED) AS `id`,
  CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `age`) AS (... `__ztd_value` TINYINT ...) ...) AS SIGNED) AS `age`

-- Strict: SQLSTATE[22003]: 1264 Out of range value for column 'age' at row 1
-- Otherwise: age is 127
```

An UPDATE, and the assignments of ON DUPLICATE KEY UPDATE, store what they assign in the same way, so `UPDATE t SET i = 1.6`
on an INT column stores 2, and an assignment that reads a column assigned before it reads the converted value. An
UPDATE that leaves a row as it was once converted, such as `UPDATE t SET y = 26` on a row whose YEAR column holds 2026,
changes no row.

A YEAR column is cast to YEAR: a two-digit year is the year MySQL stores for it (`26` is 2026, `75` is 1975, the
integer `0` is 0000 and the string `'0'` is 2000). The shadow rows of a table with a YEAR column read as a YEAR column:
it compares with a two-digit year as MySQL does (`WHERE y = 26` matches 2026), and the driver returns it as MySQL
returns a YEAR column (`'2026'`, `'0000'`).

### Syntax Errors

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| SQL the server's grammar does not accept | ZTD | Follows Unsupported behavior |

**Design Decision:** ZTD reads every statement with the MySQL grammar of the connected server's version and its
session `sql_mode` (for example, `ANSI_QUOTES` makes double-quoted text an identifier). A statement that grammar does
not accept cannot be rewritten, so it follows the Unsupported SQL behavior configuration.

**Example:**
```php
$pdo->query('SELEC * FROM users');
// ignore: no-op
// notice: log warning, continue
// exception: throws UnsupportedSqlException
```

---

## Design Principles

1. **Zero Physical Impact** - All operations are virtual; physical tables are never modified
2. **SQL as Pure Functions** - Input (fixtures) and output (query results) only, no side effects
3. **Real Database Engine** - Uses actual database for SQL parsing, type inference, and query execution
4. **CTE-Based Isolation** - Tables are shadowed with CTEs, not mocked
5. **Simplicity** - Complex features (stored procedures, triggers, views) are out of scope
6. **Type Conversion via CAST** - Schema metadata used to apply appropriate type casts
