# Laravel

The `laravel` extension catalogs raw SQL sent through `DB` and `Connection`, and reconstructs the SQL of Query Builder and Eloquent calls without booting Laravel.

```console
vendor/bin/sql-catalog --extension pdo,laravel --dialect mysql app/ routes/
```

From PHP, pass `new AnalysisOptions(['pdo', 'laravel'], dialect: 'mysql')`.

## Calls

| Sink ID | Call | Reads |
|---------|------|-------|
| `laravel.db.<method>` | `DB::select`, `selectOne`, `scalar`, `insert`, `update`, `delete`, `statement`, `unprepared` | The SQL and its bound values. |
| `laravel.connection.<method>` | The same methods on `Illuminate\Database\Connection`, its framework subclasses such as `MySqlConnection`, and classes in the analyzed source that extend one | The SQL and its bound values. |
| `laravel.query.<method>` | Terminal methods of `Illuminate\Database\Query\Builder`, such as `get` or `update` | The SQL the builder compiles, and its bound values. |
| `laravel.eloquent.<method>` | Terminal methods of `Illuminate\Database\Eloquent\Builder` | The SQL the builder compiles, and its bound values. |
| `laravel.model.static.<method>` | Terminal methods called statically on a model, such as `User::all()` | The SQL the builder compiles, and its bound values. |
| `laravel.model.<method>` | `save`, `update`, `delete`, `increment`, `decrement`, `forceDelete` and `restore` called on a model | An incomplete statement: instance writes are not reconstructed. |

Every terminal method is recognised, but only the [supported operations](#supported-operations) produce SQL. The others are reported as incomplete statements.

## Dialect

Builder SQL depends on the database grammar. Select it with `--dialect`: `mysql`, `pgsql` or `sqlite`. A connection typed as `MySqlConnection`, `PostgresConnection` or `SQLiteConnection`, or as a class in the analyzed source that extends one, selects its own grammar; facades and generic connections need the option. Raw SQL does not need it.

The analysis assumes Laravel's standard grammar and no table prefix. Custom grammars, prefixes and service provider changes are not read. Analyze connections with different grammars in separate runs.

Include the application's models and scopes in the analyzed paths. Laravel's own source is not needed.

## Example

```php
use Illuminate\Support\Facades\DB;

$query = DB::table('users');
$alias = $query;
$alias->where('active', 1);
$query->orderBy('id')->get(['id', 'name']);
```

With `--dialect mysql`, the `get()` call is catalogued as:

```
select `id`, `name` from `users` where `active` = ? order by `id` asc
  values: (1)
```

Aliases and references share the builder's state, clones get their own, and a builder passed to or returned by a function in the analyzed source is followed, including the calls the function makes on it.

## Values

The SQL of a builder statement always has a `?` for each value, and the values are reported apart from it, as they are for raw SQL: per placeholder and as [value sets](../analysis.md#values). A value is never written into the SQL text, and a value that the source does not fix does not make the statement incomplete.

Each way of reaching a terminal call gives its own statement and value set, and the values of a set come from the same branches as its SQL:

```php
function users(bool $admin, int $id)
{
    $query = DB::table('users');
    if ($admin) {
        $query->where('role', 'admin');
    } else {
        $query->where('id', $id)->where('active', true);
    }

    return $query->get();
}

users(true, 1);
users(false, 7);
```

```
select * from `users` where `id` = ? and `active` = ?
  values: (1, true)
  values: (7, true)

select * from `users` where `role` = ?
  values: ('admin')
```

As for raw SQL, values reached from different callers are not narrowed by the conditions inside the function: both callers contribute their `$id` to the second statement.

`when()` and `unless()` follow the same rule. A condition the source fixes runs only its branch; any other condition gives one statement with the callback and one without, or with the default callback when one is given.

A comparison value that is not a literal null becomes a bound placeholder, whatever its type. A part of the SQL that depends on a value, such as the size of an `in` list or a limit, is a gap when the value is not known:

```php
function find(Request $request, array $ids)
{
    return DB::table('users')
        ->where('group_id', $request->input('group_id'))
        ->whereIn('id', $ids)
        ->limit($request->integer('limit'))
        ->get();
}
```

```
select * from `users` where `group_id` = ? and `id` in ({$}) limit {$}
  values: (mixed Illuminate\Http\Request::input())
```

The statement is `incomplete-model` with `searchClosed` false. A gap keeps its origin, so a list that comes from request input is reported as external input.

- `where('column', null)` becomes `is null` and `whereIn('column', [])` becomes Laravel's empty-set condition only for literal values. Guards before the call are not evaluated, so a nullable value is a placeholder with a nullable type.
- The number of statements one terminal call can produce is bounded by the `maxAlternatives` [limit](../analysis.md#limits).

## Supported operations

The standard overloads of these methods are supported when identifiers resolve and arrays are complete. Named and unpacked arguments are not supported yet.

| Area | Supported |
|------|-----------|
| Query creation | `DB::table` with an optional alias, `DB::connection(...)->table`, `table` on a `Connection`, `ConnectionInterface`, `DatabaseManager` or `ConnectionResolverInterface`, `from`, `Model::query` and static builder calls on models, `newQuery`, `newModelQuery`, `toBase`, `getQuery` |
| Projection | `select`, `addSelect`, `selectRaw`, columns passed to the terminal call, `DB::raw` |
| Predicates | Scalar `where` and `orWhere`, including the boolean argument and the array form, null tests, `whereIn`, `whereNotIn`, between tests, `whereColumn`, `whereRaw`, nested closures and arrow functions given to `where` and `orWhere`, `when` and `unless` with closures |
| Clauses | Simple inner, left and right column joins, `groupBy`, `having`, `orHaving`, `havingRaw`, `orHavingRaw`, ordering including raw SQL, `latest`, `oldest`, `limit`, `take`, `offset`, `skip`, `distinct` without arguments |
| Reads | `get`, `all`, `first`, `firstOrFail`, `sole`, `value`, `find` and `findOrFail` with a key or a list, `pluck`, `count`, `sum`, `avg`, `min`, `max`, `exists`, `doesntExist`, `cursor`, `lazy`, `chunk`, `each`, `paginate`, `simplePaginate` |
| Writes | Single-row and bulk `insert`, `insertOrIgnore`, `insertGetId`, simple `update`, `increment`, `decrement`, `delete` with or without a key |
| Eloquent models | `$table`, `$primaryKey`, `$perPage` and `$keyType` declared in the source or inherited, conventional table names for regular English plurals, standard authentication model ancestry |
| Eloquent scopes | `scopeX` methods declared in the source that use supported operations, called on a model or on its builder, with their arguments; `SoftDeletes` reads, `withTrashed()`, `onlyTrashed()` and `withoutTrashed()` |

```php
$id = 7;
DB::table('users')
    ->where('active', 1)
    ->where(function ($query) use ($id) {
        $query->where('id', $id)->orWhereNull('email');
    })
    ->get();
```

```
select * from `users` where `active` = ? and (`id` = ? or `email` is null)
  values: (1, 7)
```

- A nested closure keeps only the predicates it adds, as Laravel does. A closure that calls a method the extension does not model leaves the statement open.
- A local scope is run as written, including an early `return`. When the scope adds an `or`, its predicates and those before it are each put in parentheses, as Eloquent does.
- A raw fragment with an unknown binding array binds one open value per `?` in the fragment.
- `paginate` reports the count statement and the page statement, counting through a subquery when the query is grouped. The page offset is external input, since Laravel reads the page from the request.
- The window of `chunk`, `each` and `lazy` is a gap built by the loop.
- `first`, `firstOrFail` and `value` leave `limit 1` on the builder, `sole` leaves `limit 2`, and `find` leaves its key and `limit 1`, so a later call on the same builder includes them, as in Laravel.
- An Eloquent `with` keeps the main statement and adds one open statement for the eager load.
- An Eloquent `find` with a list of integer keys writes the keys into the statement, as `whereIntegerInRaw` does.
- Declare `$table` explicitly when the plural of a model name is irregular. Eloquent `update` requires `$timestamps = false`.

These forms are checked against Illuminate Database 13.33 with the MySQL, PostgreSQL and SQLite grammars. Known differences: an Eloquent `find([])` issues no query but is reported as `0 = 1`, and a negative literal such as `limit(-1)` stays open.

## Unknown code

A builder that reaches code the analysis cannot follow may have been changed by it, so the statement it runs is left open instead of guessed:

- A builder method the extension does not model, such as a macro or `lockForUpdate()`, makes the builder it is called on unknown. In a chain, the terminal call after it is reported with the sink `unmatched`; on a builder held in a variable, the terminal call reports an incomplete statement.
- A builder passed to a function without a body, such as one in `vendor/`, is unknown afterwards, also when it is passed inside an array or captured by a closure.
- A model method declared in the analyzed source, or in a class it extends there, is followed as written instead of being modelled, even when it has the name of a builder method.

## Not supported

These calls stay in the catalog as incomplete statements, never as exact ones:

- Unknown builder methods and macros, subqueries, unions, JSON selectors, cursor pagination, relation queries, and the statements an eager load issues.
- Custom builders, global scopes other than `SoftDeletes`, `withoutGlobalScope` for a chosen scope, model boot hooks, implicit `$with` and `$withCount`, and model metadata that cannot be resolved.
- Scopes declared with the `#[Scope]` attribute.
- Timestamped updates, soft-delete writes, locks, and persistence calls such as `create`, `save`, `firstOrCreate` and `updateOrCreate`.

## Limits

- A call on a model returned by a query, such as `$user->delete()` after `$user = User::find(1)`, is not reported.
- Writing a builder's public properties directly, such as `$query->wheres[] = ...`, is not seen: the statement is reported as if the write had not happened. Check such code by hand.

A relation whose receiver cannot be resolved may be reported with the sink `unmatched`. Check `searchClosed` as well as `exact` before relying on a Laravel statement.
