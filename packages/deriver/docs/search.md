# Choosing what to explore

A query identifies the observation you want. An `Exploration` controls which dependencies Deriver opens while answering it. A filter selects from the answers already produced. All three work on a single prepared program.

## Stop after collecting enough evidence

Suppose a cache audit needs one example of a 60-second lifetime. The final branch below calls a helper whose value the audit can leave open. The policy gets a chance to stop before Deriver opens that branch.

```php
use Deriver\Deriver;
use Deriver\Deriver\Candidate;
use Deriver\Deriver\Evaluator\Search\Branch;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$program = Deriver::prepare(new Sources([new Source('cache.php', <<<'PHP'
    <?php
    function lifetime($disabled, $standard) {
        if ($disabled) return 0;
        if ($standard) return 60;
        return remoteSetting();
    }
    PHP)]));

$policy = new Exploration(
    id: 'cache.find-minute',
    version: '1',
    after: static fn (Branch $branch): Decision =>
        $branch->group === 'return'
        && $branch->owner === 'lifetime'
        && $branch->value->literal === 60
            ? Decision::Stop
            : Decision::Continue,
);

$rows = $program->derive('lifetime#return', $policy);
$values = array_column(iterator_to_array($rows), 'result'); // [0, 60]
$minute = $rows->filter(static fn (Candidate $c): bool => $c->result === 60);
$reason = $minute->exploration->interruption; // 'POLICY_STOP'
$remaining = $minute->exploration->boundaries[0]->remaining; // 1
```

The recorded 60 is a witness. A consumer asking whether *all* lifetimes are at most 60 still needs to account for the unopened helper. Calling `derive` again without the policy gives that query a fresh budget and fresh evaluation state.

## Stop at a dependency

The `before` hook receives a `Dependency` before a definition is expanded. A local cut at a call can preserve the rest of a string and avoid the call's arguments and body.

```php
use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$program = Deriver::prepare(new Sources([new Source('sql.php', <<<'PHP'
    <?php
    function statement() { return 'SELECT * FROM ' . tableName(request()); }
    PHP)]));

$policy = new Exploration(
    id: 'catalog.table-boundary',
    version: '1',
    before: static fn (Dependency $d): Decision =>
        $d->operation === 'invoke' && $d->name === 'tableName'
            ? Decision::Cut
            : Decision::Continue,
);

$row = $program->derive('statement#return', $policy);
$prefix = $row[0]->result->operands[0]->literal; // 'SELECT * FROM '
$reasons = $row->exploration->reasons; // ['POLICY_CUT']
```

Use `owner`, `context` and `source` to scope a decision to a callable, an invocation and a source range. A dependency also reports its operation, static spelling when available, remaining depth and work count. Dynamic receiver resolution takes place later. For a decision that needs a receiver or arguments, use a [dispatch provider](profiles.md#resolve-framework-calls).

| Decision | Before a definition | After a local alternative |
|---|---|---|
| `Continue` | Follow the dependency. | Consider the next alternative. |
| `Cut` | Retain a deferred term with `POLICY_CUT`. | Keep the current alternative and end this group. Enclosing groups may continue. |
| `Stop` | Leave the definition deferred and halt further expansion. | Keep the current alternative and halt further expansion. |

`after` receives a `Branch`. The group identifies the local choice. Groups include `return`, `condition`, `assignment`, `caller`, `dispatch`, `path`, `declaration` and `entry`. Check both the group and owner when the selected expression contains other calls. The value is a local `Term`. Conversions and operations higher in the expression may still change the published answer.

`index` is the zero-based branch position and `count` counts the branches in that group. One branch can yield several compatible alternatives with different guards. `guard` describes the choices attached to an alternative, and `evidence` can carry its proof. A boundary's `remaining` counts later sibling branches. The hook observes local choices as they are evaluated, so it does not receive one event per distinct final candidate.

With a callback, Deriver schedules the controlled alternatives in order. Work needed together, such as two operands of an addition, can already be in progress. A stop cannot undo work or preempt running PHP callbacks. Use a new closure per query when keeping an accumulator. Code supplied as a policy or model runs as trusted PHP. The analyzed files remain data.

## Choose coverage and bounds

```php
use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Search\Coverage;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;

$program = Deriver::prepare(new Sources([new Source('flags.php', <<<'PHP'
    <?php
    function enabled($a, $b): bool {
        if ($a) return true;
        if ($b) return false;
        return true;
    }
    PHP)]));

$request = new ReturnQuery('enabled', budget: new Budget(
    maxDepth: 12, transfers: 1000, partitions: 64, maxCandidates: 32,
));
$quick = $program->derive($request);
$origins = $program->derive($request, new Exploration(Coverage::Origins));
$proofs = count($origins[0]->evidence); // 2 proofs for true
```

- `Coverage::Witnesses` is the default. Deriver can stop when each possible value of a finite return type or boolean demand has a witness. The declared type alone never supplies a witness.
- `Coverage::Origins` disables those shortcuts, including in nested demands. Equal values still share a candidate. Each retained derivation has its own evidence and guard. Installing `after` also disables the shortcuts so the policy can inspect alternatives.
- Both modes preserve the compatible selections of a [joint observation](profiles.md#observe-a-database-call). Source branch feasibility depends on the chosen interpretation. Limits, unsupported constructs and model assumptions still apply.

When reading the coverage mode from a string setting, use `Deriver::coverage('origins')` or `Deriver::coverage('witnesses')` to build the policy for `derive`. Unknown mode names raise `InvalidInputException`.

| Limit | Default | Effect |
|---|---:|---|
| `maxDepth` | 64 | Bounds reference expansion on a dependency path. A depth boundary can leave a partial result. |
| `transfers` | 100000 | Bounds logical work, including inspection of policy alternatives. |
| `nodes` | 20000 | Bounds constructed definitions. |
| `partitions` | 32 | Bounds distribution of correlated alternatives. A larger product can stay symbolic with `ENUMERATION_LIMIT`. |
| `maxCandidates` | 32 | Bounds distinct published values. On overflow the final position retains the remainder with `CANDIDATE_LIMIT`. Equal proofs share their value's position. |

A query can return an analyzed value alongside an open branch. Inspect `exploration->reasons`, `boundaries`, `resolutions`, `witnessCompletions` and `interruption` before drawing a conclusion about the whole scope. A symbolic input can itself be the desired boundary. `interrupted` signals a query-wide halt. A local cut, unresolved input, depth limit or retained product can appear with `interrupted === false`.

## Select the results to keep

- `filter(callable)` passes each `Candidate` to your predicate.
- `filterEvidence(callable)` selects individual `Candidate\Alternative` proofs. A value with no surviving proof disappears from the view.
- `forCaller(string)` restricts the supporting invocation contexts by caller.

All three return a read-only view with the original reference, work statistics and coverage, even when the view is empty. Filtering never runs the search again. To narrow work before expansion, use a caller path, explicit entry, targeted model or search policy.

`statistics` includes work units, constructed nodes, expanded bodies and references, shared-node hits, micro-evaluator attempts, evaluator applications and published alternatives. Timing and process peak memory are observations. Compare deterministic counts alongside timings for the same sources, profile, scope and limits.
