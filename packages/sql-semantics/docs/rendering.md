# Lossless CST & Span-Anchored Rewriting

SQL Semantics does **not** lower SQL into a lossy abstract syntax tree and render it back to SQL text. Instead, it keeps the lossless concrete syntax tree (CST) from [SQL Parser](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-parser/README.md) intact and attaches semantic bindings to exact byte `Span`s in the original SQL.

## Exact Source Preservation

For every analyzed statement:

```php
$stmt = $semantics->analyze($sql, $context);
$stmt->toString() === $sql; // => true
```

`$stmt->toString()` delegates directly to `$stmt->tree()->toString()`, reproducing the exact input SQL byte-for-byte — including whitespace, comments, keyword casing, identifier quoting, optimizer hints, version comments, and dialect-specific clauses.

Because there is no destructive AST-to-SQL printer:

- Unaliased result column names that depend on source spelling (as in MySQL and SQLite) never drift from the SQL text.
- Complex or version-specific syntax (window frames, partitioning clauses, JSON/XML functions, vendor extensions) cannot be dropped or rewritten incorrectly.
- Adding support for a new database release does not require writing and maintaining a separate printer for thousands of grammar productions.

## Inspecting the CST

Call `$stmt->tree()` to inspect the lossless `SqlParser\Parser\Node` tree whenever you need syntactic detail beyond what `Statement` exposes. Every node in the CST reproduces its exact SQL substring via `$node->toString()`.

## Span-Anchored Rewriting

Downstream tools that transform or catalog SQL — such as CTE shadowing in `ztd-query-php`, query analysis in `sql-catalog`, or fixture generation in `sql-fixture` — use the `Span`s on `Statement` to perform targeted edits directly on `$stmt->toString()` (applying span replacements from highest byte offset to lowest so earlier offsets remain valid):

```php
use SqlSemantics\Platform\MySql\Semantics;

$semantics = new Semantics('8.4.7');
$users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64))');

$sql = 'SELECT u.id, u.name FROM users u WHERE u.id = ?';
$stmt = $semantics->analyze($sql, [$users]);

foreach ($stmt->externalTableReferences() as $ref) {
    $ref->span->slice($sql); // => 'users'
    $ref->effectiveName();   // => 'u'
}
```

## Formatting

If you want pretty-printed or layout-normalized SQL, format the SQL text with [SQL Formatter](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/sql-formatter/README.md), which operates directly on the lossless CST.
