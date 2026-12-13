# Analysis

sql-catalog reads PHP source without running it. It finds every call that sends SQL to a database, then follows the SQL and the values bound to it back through assignments, branches, loops, properties, constants and function calls until it reaches values the source fixes, runtime input, or something it cannot follow. Each SQL text the call can send becomes one catalog entry, and the values the call binds to its placeholders are listed with it, apart from the text.

The analysis is done by [Deriver](../../deriver/README.md), which derives the values of PHP expressions. sql-catalog describes each database call to it as a model that keeps the SQL and the bound values in separate fields.

## Example

```php
<?php

namespace App;

use PDO;

enum Status: string
{
    case Active = 'active';
    case Banned = 'banned';
}

final class UserRepository
{
    private const TABLE = 'users';

    private string $order = 'name';

    public function __construct(private PDO $pdo)
    {
    }

    public function findByStatus(Status $status): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM ' . self::TABLE . ' WHERE status = :status ORDER BY ' . $this->order);
        $statement->execute([':status' => $status->value]);

        return $statement->fetchAll();
    }
}
```

```
src/UserRepository.php:25  SELECT  93af735295ad
  in App\UserRepository::findByStatus via pdo.prepare
  SELECT id FROM users WHERE status = :status ORDER BY name
  resolved
  :status = 'active'|'banned'
  values: ('active')
  values: ('banned')
```

The table comes from the class constant, the sort column from the property default, and the bound value from the enum the parameter is typed as. The value is bound, not part of the SQL, so it is listed under the placeholder and in the [value sets](#values) instead.

## Statements

A call site produces one entry per SQL text it can send. Each arm of an `if`, `switch`, `match`, ternary or `try`, and each number of loop passes up to the limit, is a separate alternative:

```php
$order = $asc ? 'ASC' : 'DESC';
$pdo->query("SELECT id FROM posts ORDER BY created_at $order");
```

```
SELECT id FROM posts ORDER BY created_at ASC
SELECT id FROM posts ORDER BY created_at DESC
```

Values decided together stay together. A branch that sets both a table and a column produces two statements, not the four combinations of the values. Parts that vary independently, such as two parameters each chosen by its own condition, give every combination, one statement each. When there are more combinations than the `maxAlternatives` [limit](#limits), the parts are merged instead: the entry has `correlated: false`, and some of its combinations may never occur.

A condition the source fixes, such as `true`, `false`, a constant, or `isset()` of a variable that is always set, decides its branch, and the other branch is left out. Any other condition is not evaluated: both branches are kept, so an entry means the SQL can be built, not that it runs.

A value the analyzer cannot determine is written as `{$}` in the SQL, and the rest of the statement stays resolved:

```
SELECT id FROM users WHERE name = '{$}'
```

## Resolution

Every entry states how far the analysis got:

| `resolution` | Meaning | `searchClosed` |
|--------------|---------|----------------|
| `resolved` | The text is fully determined. | yes, unless a limit cut the search short |
| `external-input` | A value comes from runtime input, so the text is not fixed. | yes, unless a limit cut the search short |
| `incomplete-model` | A dependency the analyzer does not model was reached, such as a function without a body. | no |
| `incomplete` | A cycle or an analysis limit stopped the search. | no |
| `not-analyzed` | The call was found, but nothing was read from it. | no |

Three fields answer different questions:

| Field | True means |
|-------|------------|
| `exact` | The SQL text of this entry has no `{$}`. |
| `searchClosed` | Every dependency at this call site was followed. When false, the call site may send statements that are not listed. |
| `correlated` | The alternatives kept their pairing. |

An exact entry is still not closed when another entry at the same call site has an unresolved dependency, or when a limit on loop passes or callers stopped the search. The `analysis-incomplete` or `call-not-analyzed` finding says which.

## Where unknown values come from

Each `{$}` and each unresolved bound value records its origin:

| Origin | Introduced by |
|--------|---------------|
| `external` | A superglobal, `getenv()`, `filter_input()` and similar input functions. |
| `parameter` | A parameter that nothing in the analyzed source calls with a value. |
| `property` | A property the class never settles, such as one assigned from outside. |
| `call` | A call without a body to follow, or a function modelled only by its type. |
| `budget` | A cycle, the depth limit, or the step limit. |
| `loop` | A value a loop builds that is not listed pass by pass. |
| `branch` | Alternatives merged to stay within the limits. |
| `unreached` | A call nothing was read from. |
| `unresolved` | Anything else. |

A cast to `int`, `float` or `bool` ends the trail: `(int) $_GET['id']` is `call`, not `external`, because the value can no longer inject SQL. A cast to `string` does not.

## Findings

| Rule | Severity | Reported when |
|------|----------|---------------|
| `external-input` | high | A value spliced into the statement text comes from external input. |
| `dynamic-sql` | medium | A value is spliced into the statement text instead of being bound. |
| `placeholder-count-mismatch` | medium | The statement binds a different number of values than it has placeholders. |
| `unresolved-sql` | low | The statement text could not be reconstructed at all. |
| `analysis-incomplete` | low | A cycle or an analysis limit stopped the search. |
| `call-not-analyzed` | low | A call that carries a statement was found but not examined. |

The severity of an entry is the highest severity of its findings, or `info` when it has none. `--severity` and `--fail-on` compare against it.

## Values

The values a statement is sent with are kept apart from its SQL. They are the values passed to the call that runs or binds a prepared statement, such as `PDOStatement::execute()`, `PDOStatement::bindValue()` or `mysqli_stmt::bind_param()`, the values array of a call such as `Connection::fetchAssociative()`, and the values formatted by `wpdb::prepare()`. A value that is bound never makes the SQL a gap and never causes a `dynamic-sql` finding. Placeholders are `?`, `:name`, `$1` and, for `wpdb::prepare()`, `%d`, `%s`, `%f` and `%i`; a placeholder character inside a string literal or a comment is not a placeholder.

```php
function find(PDO $pdo, int $id, ?string $name)
{
    $where = ['id = ?'];
    $values = [$id];
    if ($name !== null) {
        $where[] = 'name = ?';
        $values[] = $name;
    }
    $statement = $pdo->prepare('SELECT * FROM users WHERE ' . implode(' AND ', $where));
    $statement->execute($values);
}
```

```
SELECT * FROM users WHERE id = ? AND name = ?
  ? = int $id
  ? = null|string $name
  values: (int $id, null|string $name)

SELECT * FROM users WHERE id = ?
  ? = int $id
  values: (int $id)
```

Each entry lists its values two ways:

- Per placeholder, every value the placeholder can take, merged across every way the statement is reached.
- As value sets: the values sent together by one way of reaching the statement, one per placeholder in order. The values of a set come from the same branches as the SQL of the entry, so the two-value SQL above is never paired with the one-value list.

A value the source does not fix is written as its type and the expression it is read from, such as `int $id`. `∅` means nothing is bound to the placeholder. A set ending in `…` comes from an array whose contents are not known: its elements are written as `$ids[…]`, and more values than those listed may be sent. A set with more values than placeholders says so, and the entry has a `placeholder-count-mismatch` finding.

Values reached from different callers are not narrowed by the conditions of the function: a caller that passes `null` for `$name` above contributes its values to both statements.

## What resolves

- String and number literals, interpolated strings, heredocs and nowdocs.
- Global constants, class constants, `::class` and enum cases, including `->value` and `->name`. A parameter typed as a backed enum resolves to the values of its cases.
- An element of an array written out in full, even when the key is not known. `self::TABLES[$kind]` with `$kind` from a request gives one statement per value in `TABLES`. An element the array does not hold, or an alternative that is not an array, stays a gap.
- Properties of `$this`: the declared default, a promoted constructor parameter, and what the class's own methods assign. A static property that nothing in the class assigns reads as its declared default.
- Parameters, through every caller in the analyzed source, following PHP's method dispatch.
- Calls into the analyzed source. A call on a parameter typed as an interface or an abstract class goes to each implementation the analyzed source declares, up to eight; the analyzed source is assumed to declare all of them.
- Arguments passed by reference, references and closures that capture by reference, and variable variables with a known name.
- The functions that have a [function model](configuration.md#function-models).
- `$params[] = $value` and `$params[':id'] = $value`.
- A loop that builds a statement, listed for zero, one and two passes.
- A database handle held in a global, when a `@global` tag on the function or a `@var` tag on the `global` statement documents it, or an [extension](extensions.md) names the global.

## What does not

These produce a gap with an origin, never a wrong value:

- SQL read from a file, a database or configuration at runtime.
- Values decided by hooks and callbacks, such as WordPress's `apply_filters()`.
- Globals assigned by another function in the analyzed source.
- Calls on a value whose class cannot be determined. These are reported with the sink `unmatched`.
- Code reached through `include`, `eval` or `extract()`.
- Recursion beyond the limits: a recursive function is listed for as many levels as the `maxCandidates` limit allows, and the search is marked as cut short.
- Framework query builders beyond what an extension models. See [Laravel](extensions/laravel.md).

A function outside the analyzed source, such as `do_action()`, is assumed to leave globals and static properties as they were, unless they are passed to it. A global it changes is not seen.

## Limits

Each database call is analyzed within these limits. They can be changed with `EvaluationBudget` in the [PHP API](api.md#options).

| Limit | Default | When reached |
|-------|---------|--------------|
| `maxSteps` | 100000 | No further dependencies are followed. |
| `maxDepth` | 64 | A value is not followed further back than this many steps. |
| `maxLoopPasses` | 2 | A loop that builds a statement is listed for zero to this many passes, and the search is marked as cut short. |
| `maxCandidates` | 32 | No more than this many values are derived for one call; the rest is a `budget` gap. |
| `maxAlternatives` | 64 | Combinations of branches beyond this are merged, and the entry has `correlated: false`. |

Reaching a limit leaves a `budget` gap, `correlated: false` or `searchClosed: false`. It never removes a statement silently.

## What the catalog does not prove

- That an entry runs. Only conditions the source fixes are evaluated, and reachability is not assessed.
- That the values of a set are sent together at runtime, when they come from different callers.
- That the list is complete when `searchClosed` is false.
- That the SQL is valid for the database. The text is what the source builds.
- What code outside the analyzed paths does. Analyze every path that calls into the code you catalog.
