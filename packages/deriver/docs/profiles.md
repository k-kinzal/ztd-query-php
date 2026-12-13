# Building an analysis profile

Use `Deriver::prepare($files)` with an array of local PHP file paths or a `Sources` collection. The program captures the source once. `withConfig($settings)` builds a separate interpretation of those captured inputs. It reuses unchanged syntax trees at the same PHP version. Each profile has its own declaration indexes, lowered bodies and model registry. Supply the complete configuration for the new profile.

`derive` accepts the existing [string selectors](queries.md) and typed requests from `Deriver\Deriver\Evaluator\Request`. Each query gets independent evaluation state. Reuse a program for many requests. Obtain handles from the profile you query. A handle from a different snapshot is rejected.

## Observe a database call

A catalog can discover a sink even when its library implementation is absent. Ask for SQL and bindings together to preserve the branch that selected them.

```php
use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Request\TupleQuery;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$program = Deriver::prepare(new Sources([new Source('orders.php', <<<'PHP'
    <?php
    function orders($db, $flag) {
        if ($flag) {
            $sql = 'SELECT :a';
            $params = ['a' => 1];
        } else {
            $sql = 'SELECT :b';
            $params = ['b' => 2];
        }
        $db->executeQuery(sql: $sql, params: $params);
    }
    PHP)]));

$site = $program->calls('executeQuery', 'orders.php')[0];
$rows = $program->derive(new TupleQuery($site->beforeInvocation(), [
    'sql' => $site->argument('sql'),
    'bindings' => $site->argument('params'),
]));
$pairs = array_column(iterator_to_array($rows), 'result');
$receiver = $program->derive(new ValueQuery($site->receiver));
```

The rows pair `SELECT :a` with `['a' => 1]` and `SELECT :b` with `['b' => 2]`. The receiver query reports `EXTERNAL_INPUT`. A tuple can include the receiver too. The whole row then stays a structured term if the receiver is symbolic. Inspect the known siblings in its `operands`. Taking the Cartesian product of separate queries loses correlation.

`calls()` lists source occurrences in file and byte order. The optional selector accepts a function name, method spelling, `Class::__construct` or `*`. Use the wildcard to include dynamic spellings. A call site identifies its `callable`, `operation`, `target`, `instruction` and `source`. A method spelling alone gives no assurance about the receiver's library. An application can use receiver information and declaration facts to decide which occurrences are sinks.

- `source->start` and `source->end` delimit a half-open byte range. Calls in a chain may share a start and have distinct ends. `expressions($owner, $start, $end)` returns references at an exact range in a lowered callable.
- `argument(0)` refers to a written position. `argument('sql')` requires a named argument. `unpacked` lists the positions written with `...`.
- `receiver` names the receiver or static class operand when present. `returned` names the result expression. A `ValueQuery` can select either one.
- `beforeInvocation()` is the point after argument evaluation. `afterInvocation()` is the point following normal completion. `StateQuery($point, 'query')` requests the local variable `$query` at that point.
- `ReturnQuery`, `ParameterQuery`, `ValueQuery`, `TupleQuery`, `StateQuery` and `CalleesQuery` all accept named `scope` and `budget` arguments. `TupleQuery` keeps the field names even for a single member. Its expressions must belong to the same callable.

## Resolve framework calls

Ask directly for targets when two implementations might produce the same return value. A binding can map a written method to a differently named implementation and restrict it to an entry, lexical owner or receiver type.

```php
use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\Provider\MethodBinding;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\EntryPoint;
use Deriver\Deriver\Evaluator\Request\ParameterQuery;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$source = new Source('bus.php', <<<'PHP'
    <?php
    class Local { function send($value) { return 1; } }
    class Cloud { function send($value) { return 1; } }
    function dispatch($bus) { return $bus->publish('order'); }
    function checkout($bus) { return dispatch($bus); }
    function admin($bus) { return dispatch($bus); }
    PHP);
$program = Deriver::prepare(new Sources([$source]));
$checkout = $program->withConfig(new DeriverConfig(extensions: new Contributions(
    providers: [
        new MethodBinding(
            'shop.bus', '3', 'publish', ['Local::send'],
            entry: 'checkout', owner: 'dispatch',
            exhaustive: true, assumptions: ['shop container export v3'],
        ),
    ],
)));
$scope = QueryScope::fromEntrypoints([
    new EntryPoint('checkout', symbolicArguments: true),
]);
$site = $checkout->calls('publish')[0];
$targets = $checkout->derive(new CalleesQuery($site, $scope));
$actuals = $checkout->derive(new ParameterQuery('Local::send', 'value', $scope));
// $targets[0]->result is 'Local::send'. $actuals[0]->result is 'order'.
```

The same rule participates in target lookup, ordinary calls, reverse caller discovery and effect selection. `CalleesQuery` resolves names without deriving the target's return body. It can still demand a receiver, a callable expression or a provider-selected argument. `declarations()->signature($symbol)` and `declarations()->class($class)` expose captured facts, including interfaces and declared method identities. A tool can retain a declaration edge separately from the implementation edges it infers.

A default binding is additive. Deriver keeps available source targets and an `UNRESOLVED_DISPATCH` remainder. An exhaustive binding requires named assumptions and must be the only matching decision. An uncertain target condition leaves the set open. The example's assumption applies only below `checkout`. Queries below `admin` cannot rely on it. Inspect `exploration->resolutions` for the provider, version, occurrence, invocation, targets, argument keys, assumptions and effective exhaustiveness.

For dynamic factories implement `DispatchProvider` in `Deriver\Deriver\Evaluator\Call\Provider`. Its `resolve(DispatchRequest $request)` receives a receiver, method, static flag, lexical owner, outermost bound entry, context, target PHP profile, declaration lookup and written argument keys. Ask for one argument with `input($key)`. Return an empty `DispatchDecision` to decline or supply `DispatchTarget` objects with optional replacement receivers and conditions. Implement `IndexedDispatchProvider::methodsFor($symbol)` only when you can list every possible written spelling for that target. Other providers use conservative discovery and check the actual call. This can cost more on large projects.

## Supply entry facts

The default scope discovers captured source callers of formal parameters and retains unresolved inputs. `QueryScope::through(new CallPath(['entry', '...']))` restricts invocation ancestry. For a call-site request whose last named caller is the owner itself, set `atCall: true` on `CallPath`.

`QueryScope::fromEntrypoints` restricts a query to the supplied invocations. An entry can bind named or positional `Term` values, a receiver, initial properties and closure captures. Omitted optional arguments use declared defaults. Set `symbolicArguments: true` to keep omitted inputs external, including optional parameters. Supply values consistent with the application's signature. Deriver validates the entry identity, parameter names, duplicate assignments and capture names.

Trusted providers from `Deriver\Deriver\Providers` can supply declarations, environment values or entries. `DeclarationProvider` returns captured `Sources`. Use `new Source($path, $php, declarationsOnly: true)` for signatures without an implementation. `EnvironmentProvider` adds symbolic inputs. `EntryPointProvider` makes facts available through `entries()`. Pass the selected entries to the request scope explicitly. Profile creation rejects overlapping environment keys and duplicate provider identities.

## Request one metadata field

```php
use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Projection;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$program = Deriver::prepare(new Sources([new Source('policy.php', <<<'PHP'
    <?php
    function policy($short) {
        return ['cache' => ['ttl' => $short ? 30 : 60, 'tag' => unknownTag()]];
    }
    PHP)]));

$query = new ReturnQuery('policy', projection: new Projection(['cache', 'ttl']));
$seconds = array_column(iterator_to_array($program->derive($query)), 'result');
// [30, 60]
```

A field request can follow the last explicit write of a literal key and skip unrelated values. Dynamic keys, unpacking and aliases may require the ordinary value or storage search. A full return query still retains the unresolved tag. Treat `0`, `false`, `null` and an unresolved input separately when applying a consumer's cache rules. A fact about one field establishes nothing about another field or the feasibility of the containing branch.

## Describe state and effects

A `PlannedCall` supplies an immutable `SemanticPlan` with a signature, actions and declared effects. Deriver binds arguments, follows the requested reads, and applies writes to the selected receiver identity.

```php
use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\PlannedCall;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Projection;
use Deriver\Deriver\Evaluator\Request\StateQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$put = new PlannedCall(
    new CallDescriptor('builder.put', '1', 'Builder::put', new Signature([
        new Parameter('sql'),
    ])),
    new SemanticPlan([
        Action::write('builder.sql', Expression::parameter('sql')),
        Action::returns(Expression::receiver()),
    ], writes: ['builder.sql']),
);
$profile = new DeriverConfig(extensions: new Contributions(
    evaluators: [$put],
    stateSlots: [new StateSlot('builder.sql', 'string', Term::constant(''))],
));
$program = Deriver::prepare(new Sources([new Source('builder.php', <<<'PHP'
    <?php
    function run() {
        $builder = new Builder;
        $alias = $builder;
        $alias->put('SELECT 1');
    }
    PHP)]), $profile);
$site = $program->calls('put')[0];
$state = $program->derive(new StateQuery(
    $site->afterInvocation(), 'builder', Projection::stateSlot('builder.sql'),
));
// $state[0]->result is 'SELECT 1'.
```

A getter plan can return `Expression::state('builder.sql')` with `reads: ['builder.sql']`. A by-reference parameter can be assigned with `Action::assign(LocationRef::parameter('value'), $expression)` and `writes: ['parameter:value']`. Supply `byReference: true` on its `Parameter`. Select slots on a `ValueQuery` or `StateQuery` at a specific program position.

An allocated object's slot starts at the supplied initial term. Writes stay with the object across calls: a factory or plan that allocates and configures it, a function or callback that receives it, and the caller that holds it all see the same slot. A clone copies the slot at the cloning point by default. `ClonePolicy::Reset` selects the initial value instead. An unavailable receiver method can invalidate the slot with `UNKNOWN_EFFECT`. Choose `InvalidationPolicy::Preserve` only when the consumer contract guarantees preservation. Passing an object to unavailable code can also leave symbolic state or a missing signature.

Use `replaceSource: true` in a `CallDescriptor` to supersede an available body at a call. A custom `CallEvaluator` may decline or mark an unsupported case with an explicit fallback decision. Implement `ArgumentDemand` to request the formal inputs needed to choose a plan. Use a [micro evaluator](evaluators.md) for direct return replacements and smaller expression rules.

## Keep profiles reproducible

Give each provider, evaluator and policy a stable identity and version. Change the version when its semantics change. Include a digest of external configuration in `Contributions::configuration`, `MicroEvaluator::configuration` or `Exploration::configuration` as appropriate. PHP closures and arbitrary provider state are opaque to Deriver. Keep them deterministic and supply the same facts for the lifetime of a profile.

The snapshot incorporates source bytes and admission modes, language settings, input values, model metadata, declarative bindings and plans. A result reference also accounts for the observation, scope, budget and search policy. Equivalent source profiles can share parsed trees. Query-local results and decisions stay isolated across requests.
