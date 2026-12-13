<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\BranchEvaluators;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Projection;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\CallPath;
use Deriver\Deriver\Evaluator\Request\EntryPoint;
use Deriver\Deriver\Evaluator\Request\ParameterQuery;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Request\StateQuery;
use Deriver\Deriver\Evaluator\Request\TupleQuery;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use Deriver\Exception\InvalidInputException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Medium]
final class ObservationApiTest extends TestCase
{
    public function testSqlAndBindingsStayInTheSameRowAtAnUnresolvedSink(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            function catalog($flag, $db) {
                if ($flag) {
                    $sql = 'SELECT :a';
                    $params = ['a'=>1];
                } else {
                    $sql = 'SELECT :b';
                    $params = ['b'=>2];
                }
                $db->executeQuery(sql: $sql, params: $params);
            }
            PHP)]));
        $site = $deriver->calls('executeQuery', 'app.php')[0];
        self::assertSame('catalog', $site->callable);
        self::assertSame('invoke-method', $site->operation);
        self::assertSame($site->argument(0), $site->argument('sql'));
        self::assertNotNull($site->receiver);
        self::assertNotNull($site->returned);
        $rows = $deriver->derive(new TupleQuery($site->beforeInvocation(), ['sql' => $site->argument('sql'), 'bindings' => $site->argument('params')]));
        self::assertSame([['sql' => 'SELECT :a', 'bindings' => ['a' => 1]], ['sql' => 'SELECT :b', 'bindings' => ['b' => 2]]], array_column(iterator_to_array($rows), 'result'));
        self::assertNotSame($rows[0]->evidence[0]->guard, $rows[1]->evidence[0]->guard);
        self::assertSame(['EXTERNAL_INPUT'], $deriver->derive(new ValueQuery($site->receiver))->exploration->reasons);
        self::assertContains('MISSING_SOURCE', $deriver->derive(new ValueQuery($site->returned))->exploration->reasons);
        self::assertSame([], $deriver->calls('executeQuery', 'elsewhere.php'));
    }

    public function testDiscoveryAndInvocationUseTheSameNamespacedModelAndFallback(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            namespace App;
            function f(){return localOp();}
            function g(){return other();}
            function h(){return KNOWN();}
            function known(){return 42;}
            PHP)]), new DeriverConfig(evaluators: [
                new MicroEvaluator('local', '1', EvaluationOperation::Function, 'App\localOp', static fn (): Term => Term::constant(30)),
                new MicroEvaluator('global', '1', EvaluationOperation::Function, 'other', static fn (): Term => Term::constant(60)),
            ]));
        $sites = $program->calls();
        self::assertSame(['App\localOp', 'other', 'App\KNOWN'], array_column($sites, 'target'));
        self::assertSame(array_column($sites, 'target'), array_map(static fn ($site) => $program->derive(new CalleesQuery($site))[0]->result, $sites));
        self::assertSame([30, 60, 42], array_map(static fn ($site) => $program->derive($site->callable . '#return')[0]->result, $sites));
    }

    public function testChainedCallsWithACommonStartAreIndependentlySelectable(): void
    {
        $code = 'function run($db){$db->table(1)->where(2)->get(3);}';
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php ' . $code)]));
        $sites = $deriver->calls();
        self::assertCount(3, $sites);
        self::assertCount(1, array_unique(array_map(static fn ($site): int => $site->source->start, $sites)));
        self::assertCount(3, array_unique(array_map(static fn ($site): string => $site->source->id(), $sites)));
        self::assertSame([1, 2, 3], array_map(static fn ($site) => $deriver->derive(new ValueQuery($site->argument(0)))[0]->result, $sites));
        self::assertSame([')', ')', ')'], array_map(static fn ($site): string => ('<?php ' . $code)[$site->source->end - 1], $sites));
        $this->expectException(InvalidInputException::class);
        $deriver->derive('app.php:1:' . $sites[1]->source->column . '#argument(0)');
    }

    public function testQueryingStateAndOneFieldRetainsTheNamedTuple(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php function app(){ $options=["ttl"=>30,"other"=>time()]; record($options); }')]));
        $site = $deriver->calls('record')[0];
        $field = new Projection(['ttl']);
        self::assertSame(30, $deriver->derive(new ValueQuery($site->argument(0), $field))[0]->result);
        self::assertSame(30, $deriver->derive(new StateQuery($site->beforeInvocation(), 'options', $field))[0]->result);
        $result = $deriver->derive(new TupleQuery($site->beforeInvocation(), ['field' => $site->argument(0)]));
        self::assertInstanceOf(Term::class, $result[0]->result);
        self::assertArrayHasKey('field', $result[0]->result->operands);
        self::assertContains('EXTERNAL_INPUT', $result->exploration->reasons);
    }

    public function testProjectedReturnsAndArgumentsSkipUnrelatedFieldsAndOverriddenWrites(): void
    {
        $calls = 0;
        $model = new MicroEvaluator('opaque', '1', EvaluationOperation::Function, 'other', static function () use (&$calls): Term {
            $calls++;
            return Term::parameter('value');
        });
        $program = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            function cache($flag): array {
                return ['metadata' => ['ttl' => other(), 'ttl' => $flag ? 30 : 60, 'tags' => other()]];
            }
            function explicitZero(){ return ['metadata' => ['ttl' => 0]]; }
            function disabled(){ return ['metadata' => ['ttl' => false]]; }
            function overrides($flag){ $data = cache($flag); $data['metadata']['ttl'] = 90; return $data; }
            function argument(){ record(['metadata' => ['ttl' => 30, 'tags' => other()]]); }
            PHP)]), new DeriverConfig(evaluators: [$model]));
        $ttl = new Projection(['metadata', 'ttl']);
        $query = static fn (string $subject): ReturnQuery => new ReturnQuery($subject, projection: $ttl);
        $selected = $program->derive($query('cache'));
        self::assertSame([30, 60], array_column(iterator_to_array($selected), 'result'));
        self::assertSame([], $selected->exploration->reasons);
        $stop = new Exploration(id: 'stop-at-other', version: '1', before: static fn (Dependency $d): Decision => $d->name === 'other' ? Decision::Stop : Decision::Continue);
        $focused = $program->derive($query('cache'), $stop);
        self::assertSame([30, 60], array_column(iterator_to_array($focused), 'result'));
        self::assertFalse($focused->interrupted);
        $cut = new Exploration(id: 'stop-at-key', version: '1', before: static fn (Dependency $d): Decision => $d->operation === 'array-set' ? Decision::Cut : Decision::Continue);
        self::assertSame(['POLICY_CUT'], $program->derive($query('cache'), $cut)->exploration->reasons);
        self::assertSame(0, $program->derive($query('explicitZero'))[0]->result);
        self::assertFalse($program->derive($query('disabled'))[0]->result);
        self::assertSame(30, $program->derive(new ValueQuery($program->calls('record')[0]->argument(0), $ttl))[0]->result);
        self::assertSame(0, $calls);
        $full = $program->derive('cache#return');
        self::assertSame(2, $calls);
        self::assertNotSame($selected->reference->id, $full->reference->id);
        self::assertInstanceOf(Term::class, $full[0]->result);
        self::assertSame([90], array_column(iterator_to_array($program->derive($query('overrides'))), 'result'));
    }

    public function testAReplacementIsProjectedOnceAndSlotSelectionRequiresACallSite(): void
    {
        $model = new MicroEvaluator('product', '1', EvaluationOperation::Function, 'ttl', static fn (): Term => Term::fromNative(['seconds' => 42]));
        $program = Deriver::prepare(new Sources([new Source('app.php', '<?php function ttl(){return ["seconds" => 15];}')]), new DeriverConfig(evaluators: [$model]));
        self::assertSame(42, $program->derive(new ReturnQuery('ttl', projection: new Projection(['seconds'])))[0]->result);
        $this->expectException(InvalidInputException::class);
        new ReturnQuery('ttl', projection: Projection::stateSlot('slot'));
    }

    public function testEntryInputsDistinguishGenuineOmissionAndExternalValues(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php function ttl(int $seconds=30){return $seconds;} function call(){return ttl(60);}')]));
        self::assertSame(60, $deriver->derive('ttl#return')[0]->result);
        $scope = static fn (EntryPoint $entry): QueryScope => QueryScope::fromEntrypoints([$entry]);
        self::assertSame(30, $deriver->derive(new ReturnQuery('ttl', $scope(new EntryPoint('ttl'))))[0]->result);
        self::assertSame(120, $deriver->derive(new ParameterQuery('ttl', 'seconds', $scope(new EntryPoint('ttl', ['seconds' => Term::constant(120)]))))[0]->result);
        $symbolic = $deriver->derive(new ReturnQuery('ttl', $scope(new EntryPoint('ttl', symbolicArguments: true))));
        self::assertSame(['EXTERNAL_INPUT'], $symbolic->exploration->reasons);
        self::assertSame('int', $symbolic[0]->type_name);
        self::assertSame('seconds', $deriver->declarations()->signature('ttl')?->parameters[0]->name);
    }

    public function testAnEmptyPathSelectionRetainsItsScope(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php function a(){} function f(){return 1;}')]));
        $scope = QueryScope::through(new CallPath(['a']));
        $result = $deriver->derive(new ReturnQuery('f', $scope));
        self::assertCount(0, $result);
        self::assertSame($scope, $result->exploration->scope);
        self::assertFalse($result->interrupted);
    }

    public function testOccurrenceMetadataRetainsUnpackingAndSourceRanges(): void
    {
        $code = 'function f(){sink(40 + 2, ...[99]);}';
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php ' . $code)]));
        $site = $deriver->calls('sink')[0];
        self::assertSame([1], $site->unpacked);
        $start = (int) strpos('<?php ' . $code, '40 + 2');
        $expressions = $deriver->expressions('f', $start, $start + 6);
        self::assertNotEmpty($expressions);
        self::assertSame(42, $deriver->derive(new ValueQuery($expressions[0]))[0]->result);
        self::assertSame([], $deriver->expressions('f', $start, $start + 5));
    }

    public function testAProfileReusesCapturedSourceWhileKeepingForeignHandlesOut(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php function f(){sink(false ? 1 : 2);}')]));
        $site = $deriver->calls()[0];
        $strict = $deriver->withConfig(new DeriverConfig(evaluators: BranchEvaluators::truth()));
        self::assertCount(2, $deriver->derive(new ValueQuery($site->argument(0))));
        self::assertSame(2, $strict->derive(new ValueQuery($strict->calls()[0]->argument(0)))[0]->result);
        self::assertCount(2, $deriver->derive(new ValueQuery($site->argument(0))));
        $this->expectException(InvalidInputException::class);
        $strict->derive(new ValueQuery($site->argument(0)));
    }

    public function testRuleOrderAndCapturedFactsEnterIdentityWithoutScanningOtherBuckets(): void
    {
        $base = Deriver::prepare(new Sources([new Source('app.php', '<?php function f(){return helper(10);}')]));
        $site = $base->calls()[0]->source;
        $broad = new MicroEvaluator('general', '1', EvaluationOperation::Function, 'helper', static fn (): Term => Term::constant(1));
        $narrow = new MicroEvaluator('specific', '1', EvaluationOperation::Function, 'helper', static fn (): Term => Term::constant(2), start: $site->start);
        $unused = new MicroEvaluator('irrelevant', '1', EvaluationOperation::Function, 'irrelevant', static fn (): Term => Term::constant(3));
        $run = static fn (MicroEvaluator ...$rules) => $base->withConfig(new DeriverConfig(evaluators: array_values($rules)))->derive('f#return');
        $first = $run($broad, $unused, $narrow);
        $second = $run($narrow, $unused, $broad);
        self::assertSame(1, $first[0]->result);
        self::assertSame(2, $second[0]->result);
        self::assertSame(1, $first->statistics->evaluatorAttempts);
        self::assertNotSame($first->reference->id, $second->reference->id);
        self::assertNotSame($first[0]->evidence[0]->snapshot->id, $second[0]->evidence[0]->snapshot->id);
        self::assertSame($first->reference->id, $run($unused, $broad, $narrow)->reference->id);
        $decline = new MicroEvaluator('decline', '1', EvaluationOperation::Function, 'helper', static function (Evaluation $input): ?Term {
            $input->input(0);
            return null;
        }, priority: 10);
        $result = $run($decline, $broad);
        self::assertSame(2, $result->statistics->evaluatorAttempts);
        self::assertSame(1, $result->statistics->evaluatorApplications);
        self::assertSame(1, $result[0]->result);
        $facts = new MicroEvaluator('general', '1', EvaluationOperation::Function, 'helper', static fn (): Term => Term::constant(1), configuration: 'v2');
        self::assertNotSame($run($broad)->reference->id, $run($facts)->reference->id);
    }
}
