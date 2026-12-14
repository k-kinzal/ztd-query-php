# Extensions

An extension tells the analyzer which calls send SQL to a database. `pdo` and `mysqli` are enabled by default; enable others with `--extension` or `extensions` in the [configuration](configuration.md). Enabling an extension replaces the default list, so name every extension you need:

```console
vendor/bin/sql-catalog --extension pdo,doctrine src/
```

## Built-in extensions

| Extension | Covers |
|-----------|--------|
| [`pdo`](extensions/pdo.md) | `PDO` and `PDOStatement`. Enabled by default. |
| [`mysqli`](extensions/mysqli.md) | `mysqli` and `mysqli_stmt`, as methods and as `mysqli_*` functions. Enabled by default. |
| [`doctrine`](extensions/doctrine.md) | Doctrine DBAL `Connection` and `Statement`. |
| [`laravel`](extensions/laravel.md) | Raw SQL through `DB` and `Connection`, the Query Builder and Eloquent. |
| [`wordpress`](extensions/wordpress.md) | `wpdb`, including SQL built with `wpdb::prepare()`. |

Each page lists the calls the extension recognises, with the sink ID that `site.sink` reports and `--sink` selects, and what the extension does not cover.

## Receivers

A method call is recognised by its name and the class of its receiver. The class is taken from parameter, property and return types, from `new`, and from what an assignment in the analyzed source leaves in the variable. Subclasses are recognised when their declaration is in the analyzed paths; a subclass declared only in `vendor/` is not known to extend the driver class.

| Receiver | Reported |
|----------|----------|
| A class the enabled extensions name, or a subclass of one | As a statement with the extension's sink ID. |
| A known class that no enabled extension names | Not reported. |
| A class that cannot be determined | With the sink `unmatched`, the resolution `not-analyzed` and the finding `call-not-analyzed`. |

`global $db;` says nothing about the class of `$db`. Document it with an `@global` tag on the function, an `@global` or `@var` tag on the `global` statement, or rely on an extension that names the global, as `wordpress` does for `$wpdb`:

```php
/** @global PDO $db */
global $db;
```

A function in the analyzed source that reassigns the global between the declaration and the database call is followed, and the call is reported with the class it assigns. A function outside the analyzed source is assumed not to reassign it.

## Writing an extension

Implement `SqlCatalog\Core\Extension\ExtensionInterface` and register it on an `ExtensionRegistry`. Custom extensions are used through the [PHP API](api.md); the command line uses the built-in ones.

```php
use SqlCatalog\Facade\AnalysisOptions;
use SqlCatalog\Facade\Analyzer;
use SqlCatalog\Core\Extension\ExtensionInterface;
use SqlCatalog\Facade\Builtins;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;

final class AppDatabaseExtension implements ExtensionInterface
{
    public function name(): string { return 'app'; }
    public function description(): string { return 'App\Database'; }

    public function sinks(): array
    {
        return [
            new SinkSpec('app.select', SinkCallKind::Method, 'App\Database', 'select', SinkRole::Query, sqlParameter: 0, valuesParameter: 1),
        ];
    }

    public function globals(): array
    {
        return ['db' => 'App\Database'];
    }
}

$registry = Builtins::extensions();
$registry->register(new AppDatabaseExtension());
$catalog = (new Analyzer($registry))->analyzePaths(['src'], new AnalysisOptions(['pdo', 'app']));
```

| Method | Returns |
|--------|---------|
| `name()` | The name that selects the extension. |
| `description()` | The text shown by `--list-extensions`. |
| `sinks()` | A `list<SinkSpec>`, one for each call the extension recognises. |
| `globals()` | Global variable names, without `$`, mapped to their class. |

`SinkSpec` describes one call:

| Argument | Description |
|----------|-------------|
| `id` | The sink ID reported in `site.sink`. |
| `callKind` | `SinkCallKind::Method`, `StaticCall` or `FunctionCall`. |
| `receiverType` | The class the call is made on, or `null` for a function. Subclasses match too. |
| `name` | The method or function name, matched without case. |
| `role` | What the call does; see below. |
| `sqlParameter` | Zero-based position of the SQL argument. |
| `valuesParameter` | Position of an array of bound values. |
| `valuesFrom` | Position where variadic bound values start. |
| `nameParameter`, `valueParameter` | Positions of the name and value of a single bound parameter. |
| `kind` | The `StatementKind` the call implies, when the SQL does not say. |
| `handleType` | The class a preparing call returns, so that later binds find the statement. |
| `model` | The compiler key of a `Modelled` call. See [query models](#query-models). |

| Role | The call |
|------|----------|
| `Query` | Runs the SQL argument. |
| `Prepare` | Prepares the SQL argument and returns a handle. |
| `Execute` | Runs a prepared handle, optionally with bound values. |
| `Bind` | Binds values to a prepared handle. |
| `Compose` | Returns SQL built from its arguments, like `wpdb::prepare()`. Its other arguments are listed as the statement's values. |
| `Modelled` | Runs SQL that a compiler builds from what the call records, such as builder state. |

## Source models

The analysis is done by [Deriver](../../deriver/README.md). An extension that implements `SqlCatalog\Core\Extension\Model\ModelProviderInterface` adds models to it through `models(ModelContext $context): ModelSet`:

| `ModelSet` argument | Description |
|---------------------|-------------|
| `evaluators` | Deriver `MicroEvaluator`s: functions and methods whose value the model gives, without changing state. |
| `calls` | Deriver `CallEvaluator`s, such as `PlannedCall`: calls described by a plan that can read and write object state. |
| `slots` | The deriver `StateSlot`s the plans keep, such as the operations applied to a query builder. |
| `compilers` | `RecordCompilerInterface` compilers, keyed by the `model` of a `Modelled` sink. |
| `ancestors` | Classes outside the analyzed source that a class in it extends, such as a framework base class, keyed by class. A sink on the base class then matches calls on the subclass. |

`ModelContext` gives the `index` of the analyzed declarations, the deriver's `declarations`, and the selected `dialect`. Models are created for each analysis, only for enabled extensions. No application or framework class is loaded. See the [Deriver documentation](../../deriver/docs/evaluators.md) for how evaluators, plans and state slots work.

### Function and method models

A `MicroEvaluator` gives the value of a call from its arguments, or `null` to decline it:

```php
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\MicroEvaluator;
use SqlCatalog\Core\Extension\Model\ModelContext;
use SqlCatalog\Core\Extension\Model\ModelProviderInterface;
use SqlCatalog\Core\Extension\Model\ModelSet;

final class ApplicationSql implements ModelProviderInterface
{
    public function name(): string { return 'application'; }
    public function description(): string { return 'Application SQL helpers'; }
    public function sinks(): array { return []; }
    public function globals(): array { return []; }

    public function models(ModelContext $context): ModelSet
    {
        return new ModelSet(evaluators: [
            new MicroEvaluator('application.today_sql', '1', EvaluationOperation::Function, 'today_sql', static fn (Evaluation $call): Term => Term::constant('CURRENT_DATE')),
        ]);
    }
}
```

With this extension enabled, `$pdo->query('SELECT ' . today_sql())` is catalogued as `SELECT CURRENT_DATE`.

- A model replaces the function's body in the analyzed source, if there is one, and the [function models](configuration.md#function-models).
- Return `null` for an overload you do not support; the call is then analyzed as if there were no model.
- Build the value with deriver `Term`s, such as a `Concat` of the arguments. A `Term` keeps the alternatives and gaps of its inputs.
- A call that changes state, such as a builder method, needs a plan in `calls` rather than a `MicroEvaluator`.

### Query models

For a call whose SQL is built from state, such as a query builder:

1. Declare a `SinkSpec` with `SinkRole::Modelled` and a `model` key, such as `app.query`.
2. Register a `RecordCompilerInterface` under that key in `ModelSet::compilers`.
3. Optionally, register a plan for the sink's call that returns a `model` record with the payload the compiler needs, such as the builder's state. Without one, the call returns a `model` record whose payload is the list of its arguments.
4. Build the statements from the payload in `statements(Domain $payload)`, as a list of `QueryOutput(sql: Domain, bindings: Domain)`, where `bindings` is the array of values bound to the SQL.

```php
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;

// For the sink `new SinkSpec('app.find', SinkCallKind::FunctionCall, null, 'find_row', SinkRole::Modelled, model: 'app.find')`,
// `find_row('users', $id)` sends `SELECT * FROM users WHERE id = ?` with `$id` bound.
final class FindRow implements RecordCompilerInterface
{
    public function statements(Domain $payload): array
    {
        $arguments = array_map(static fn (ArrayEntry $entry): Domain => $entry->value, $payload->soleArray()->entries ?? []);
        if (count($arguments) !== 2) {
            return [];
        }

        return [new QueryOutput(
            Domain::literal('SELECT * FROM ')->concat($arguments[0])->concat(Domain::literal(' WHERE id = ?')),
            Domain::of(new ArrayTerm([new ArrayEntry(null, $arguments[1])])),
        )];
    }
}
```

The payload reaches the compiler with each branch already chosen, so the SQL and the values of one output always belong together. The analyzer adds the call site to every output. Set `truncated` or `combined` on a `QueryOutput` when the compiler had to cut or combine alternatives. A `Modelled` sink without a registered compiler produces an incomplete statement.

The `laravel` extension is built on this API: its plans record the operations applied to a builder in a state slot, and its compiler builds the SQL and the bindings from them.
