<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\Candidate;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\EntryPoint;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Search\Branch;
use Deriver\Deriver\Evaluator\Search\Coverage;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use Deriver\Exception\InvalidInputException;
use Deriver\Reporter\JsonReporter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Medium]
final class ExplorationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<bool>, int, Decision}>
     */
    public static function providerBooleanReturns(): iterable
    {
        for ($count = 2; $count <= 5; $count++) {
            for ($mask = 0; $mask < (1 << $count); $mask++) {
                $values = [];
                $parameters = [];
                $source = '<?php ';
                $body = '';
                for ($index = 0; $index < $count; $index++) {
                    $value = ($mask & (1 << $index)) !== 0;
                    $values[] = $value;
                    $source .= "function leaf$index(){return " . ($value ? 'true' : 'false') . ';}';
                    if ($index < $count - 1) {
                        $parameters[] = '$x' . $index;
                        $body .= 'if ($x' . $index . ') ';
                    }
                    $body .= "return leaf$index();";
                }
                $source .= 'function subject(' . implode(',', $parameters) . '):bool{' . $body . '}';
                $sequence = implode('', array_map(intval(...), $values));
                foreach (array_keys($values) as $last) {
                    foreach ([Decision::Cut, Decision::Stop] as $action) {
                        yield "$sequence $action->value at $last" => [$source, $values, $last, $action];
                    }
                }
            }
        }
    }

    /**
     * @param list<bool> $values Results from successive return sites
     */
    #[DataProvider('providerBooleanReturns')]
    public function testEveryStoppingPositionRetainsExactlyTheVisitedOrigins(string $source, array $values, int $last, Decision $action): void
    {
        $program = Deriver::prepare(new Sources([new Source('choices.php', $source)]));
        $visited = [];
        $policy = new Exploration(id: $action->value, version: '1', after: static function (Branch $branch) use (&$visited, $last, $action): Decision {
            if ($branch->owner !== 'subject' || $branch->group !== 'return') {
                return Decision::Continue;
            }
            $visited[] = $branch->value->literal;
            return $branch->index === $last ? $action : Decision::Continue;
        }, configuration: (string) $last);
        $rows = $program->derive('subject#return', $policy);
        $expected = array_slice($values, 0, $last + 1);
        $distinct = array_values(array_unique($expected, SORT_REGULAR));
        $candidates = iterator_to_array($rows);
        self::assertSame($expected, $visited);
        self::assertSame($distinct, array_column($candidates, 'result'));
        self::assertSame(
            array_map(static fn (bool $value): int => count(array_keys($expected, $value, true)), $distinct),
            array_map(static fn (Candidate $candidate): int => count($candidate->evidence), $candidates),
        );
        self::assertSame($action === Decision::Stop, $rows->interrupted);
        self::assertCount(1, $rows->exploration->boundaries);
        self::assertSame(count($values) - $last - 1, $rows->exploration->boundaries[0]->remaining);
        self::assertSame(range(0, $last), array_values(array_filter(array_keys($values), static fn (int $index): bool => isset($rows->statistics->expandedBodies['leaf' . $index]))));
    }

    public function testWitnessesAndOriginsRemainIndependentInBothOrders(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', <<<'PHP'
            <?php
            function first(){ return true; }
            function second(){ return false; }
            function last(){ return true; }
            function choice($a, $b): bool {
                if ($a) return first();
                if ($b) return second();
                return last();
            }
            function outer($a, $b): bool { return choice($a, $b); }
            PHP)]));
        $origins = new Exploration(Coverage::Origins);
        $short = $deriver->derive('outer#return');
        $all = $deriver->derive('outer#return', $origins);
        self::assertSame([true, false], array_column(iterator_to_array($short), 'result'));
        self::assertSame([true, false], array_column(iterator_to_array($all), 'result'));
        self::assertArrayNotHasKey('last', $short->statistics->expandedBodies);
        self::assertArrayHasKey('last', $all->statistics->expandedBodies);
        self::assertCount(1, $short[0]->evidence);
        self::assertCount(2, $all[0]->evidence);
        self::assertNotSame($all[0]->evidence[0]->root->id, $all[0]->evidence[1]->root->id);
        self::assertSame(0, $all->exploration->witnessCompletions);
        self::assertGreaterThan(0, $short->exploration->witnessCompletions);
        self::assertNotSame($short->reference->id, $all->reference->id);
        self::assertSame($short->reference->id, $deriver->derive('outer#return')->reference->id);
        self::assertCount(2, $deriver->derive('outer#return', $origins)[0]->evidence);
    }

    public function testStopAfterAReturnNeverStartsTheLaterModelAndFilterDoesNotResumeIt(): void
    {
        $runs = 0;
        $rule = new MicroEvaluator('count', '1', EvaluationOperation::Function, 'expensive', static function () use (&$runs): Term {
            $runs++;
            return Term::constant(90);
        });
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', '<?php function ttl($a,$b){ if ($a) return 0; if ($b) return 60; return expensive(); }')]), new DeriverConfig(evaluators: [$rule]));
        $stop = static fn (Branch $branch): Decision => $branch->group === 'return' && $branch->owner === 'ttl' && $branch->value->literal === 60 ? Decision::Stop : Decision::Continue;
        $policy = new Exploration(id: 'cache.ttl', version: '1', after: $stop);
        $partial = $deriver->derive('ttl#return', $policy);
        self::assertSame(0, $runs);
        self::assertSame([0, 60], array_column(iterator_to_array($partial), 'result'));
        self::assertTrue($partial->interrupted);
        self::assertSame('POLICY_STOP', $partial->exploration->interruption);
        self::assertSame(1, $partial->exploration->boundaries[0]->remaining);
        self::assertSame('fixture.php', $partial->exploration->boundaries[0]->source->path);
        $only = $partial->filter(static fn (Candidate $candidate): bool => $candidate->result === 60);
        self::assertCount(1, $only);
        self::assertSame($partial[1], $only[0]);
        $none = $only->filter(static fn (): bool => false)->forCaller('nothing');
        self::assertCount(0, $none);
        self::assertSame($partial->exploration, $none->exploration);
        self::assertSame($partial->statistics, $none->statistics);
        self::assertSame($partial->reference, $none->reference);
        self::assertStringContainsString('POLICY_STOP', (new JsonReporter())->report($none));
        self::assertStringContainsString('"maxCandidates": 32', (new JsonReporter())->report($none));
        self::assertStringContainsString('"guards": [', (new JsonReporter())->report($partial));
        self::assertSame(0, $runs);
        $full = $deriver->derive('ttl#return', new Exploration(id: 'cache.all', version: '1', after: static fn (): Decision => Decision::Continue));
        self::assertSame(1, $runs);
        self::assertCount(3, $full);
        self::assertFalse($full->interrupted);
        self::assertGreaterThan($partial->statistics->workUnits, $full->statistics->workUnits);
        self::assertNotSame($full->reference->id, $partial->reference->id);
        self::assertNotSame($partial->reference->id, $deriver->derive('ttl#return', new Exploration(id: 'cache.ttl', version: '2', after: $stop))->reference->id);
    }

    public function testALocalCutCanEndATernaryWithoutEndingTheParentSearch(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', '<?php function later(){return 3;} function f($a,$b){ if ($a) return $b ? 1 : later(); return 2; }')]));
        $policy = new Exploration(id: 'first-arm', version: '1', after: static fn (Branch $branch): Decision => $branch->group === 'condition' ? Decision::Cut : Decision::Continue);
        $result = $deriver->derive('f#return', $policy);
        self::assertFalse($result->interrupted);
        self::assertEqualsCanonicalizing([1, 2], array_column(iterator_to_array($result), 'result'));
        self::assertArrayNotHasKey('later', $result->statistics->expandedBodies);
        self::assertSame(['POLICY_CUT'], $result->exploration->reasons);
        self::assertNotEmpty($result->filter(static fn (Candidate $item): bool => $item->result === 1)[0]->evidence[0]->guard);
    }

    public function testDemandCanStopAtACallWithoutExpandingItsArguments(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', '<?php ' . "function input(){return 'users';} function table(\$s){return \$s;} function sql(){return 'SELECT * FROM '.table(input());}")]));
        $policy = new Exploration(id: 'catalog.table', version: '1', before: static fn (Dependency $point): Decision => $point->name === 'table' ? Decision::Cut : Decision::Continue);
        $result = $deriver->derive('sql#return', $policy);
        self::assertSame([], $result->statistics->expandedBodies);
        self::assertSame(['POLICY_CUT'], $result->exploration->reasons);
        self::assertInstanceOf(Term::class, $result[0]->result);
        self::assertSame(TermKind::Concat, $result[0]->result->kind);
        self::assertSame('SELECT * FROM ', $result[0]->result->operands[0]->literal);
        self::assertSame('SELECT * FROM users', $deriver->derive('sql#return')[0]->result);
    }

    public function testPoliciesCanStopOnAnActualArgumentOfAFormalParameter(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', '<?php function f($v){} function a(){f(5);} function b(){f(expensive());} function expensive(){return 6;}')]));
        $policy = new Exploration(id: 'first-call', version: '1', after: static fn (Branch $branch): Decision => $branch->group === 'caller' ? Decision::Stop : Decision::Continue);
        $result = $deriver->derive('f#parameter(v)', $policy);
        self::assertSame(5, $result[0]->result);
        self::assertArrayNotHasKey('expensive', $result->statistics->expandedBodies);
        self::assertSame('caller', $result->exploration->boundaries[0]->group);
    }

    public function testLimitsAreVisibleIndependentlyOfTheResultShape(): void
    {
        $fan = static fn (int $count): string => 'function fan' . $count . '($x){' . implode('', array_map(static fn (int $i): string => 'if ($x === ' . $i . ') return ' . $i . ';', range(1, $count - 1))) . 'return 0;}';
        $source = $fan(31) . $fan(32) . $fan(33) . 'function outer(){return mid();} function mid(){return fan31(1);}';
        $deriver = Deriver::prepare(new Sources([new Source('fixture.php', '<?php ' . $source)]));
        $below = $deriver->derive('fan31#return');
        $exact = $deriver->derive('fan32#return');
        self::assertCount(31, $below);
        self::assertCount(32, $exact);
        self::assertSame([], $below->exploration->reasons);
        self::assertSame([], $exact->exploration->reasons);
        $limited = $deriver->derive('fan33#return');
        self::assertSame(['ENUMERATION_LIMIT'], $limited->exploration->reasons);
        self::assertFalse($limited->interrupted);
        $capped = $deriver->derive(new ReturnQuery('fan33', budget: new Budget(partitions: 40)));
        self::assertCount(32, $capped);
        self::assertSame(['CANDIDATE_LIMIT'], $capped->exploration->reasons);
        $full = $deriver->derive(new ReturnQuery('fan33', budget: new Budget(partitions: 40, maxCandidates: 40)));
        self::assertCount(33, $full);
        self::assertSame([], $full->exploration->reasons);
        self::assertNotSame($capped->reference->id, $full->reference->id);
        $shallow = $deriver->derive(new ReturnQuery('outer', budget: new Budget(maxDepth: 0)));
        self::assertFalse($shallow->interrupted);
        self::assertContains('DEPTH_LIMIT', $shallow->exploration->reasons);
        $stopped = $deriver->derive(new ReturnQuery('outer', budget: new Budget(transfers: 1)));
        self::assertTrue($stopped->interrupted);
        self::assertSame('BUDGET_EXCEEDED', $stopped->exploration->interruption);
    }

    public function testTheCandidateCapCountsDistinctValuesAndPreservesGuardsOnOverflow(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('f.php', '<?php function same($x){return $x ? 30 : 30;} function more($x,$y){if($x)return 30;return $y ? 30 : 60;}')]));
        $origins = new Exploration(Coverage::Origins);
        $one = new Budget(maxCandidates: 1);
        $result = $deriver->derive(new ReturnQuery('same', budget: $one), $origins);
        self::assertCount(1, $result);
        self::assertSame(30, $result[0]->result);
        self::assertCount(2, $result[0]->evidence);
        self::assertNotSame($result[0]->evidence[0]->guard, $result[0]->evidence[1]->guard);
        self::assertSame([], $result->exploration->reasons);
        $limited = $deriver->derive(new ReturnQuery('more', budget: $one), $origins);
        self::assertSame(['CANDIDATE_LIMIT'], $limited->exploration->reasons);
        self::assertSame([], $limited[0]->evidence[0]->guard);
        self::assertInstanceOf(Term::class, $limited[0]->result);
        self::assertSame(TermKind::UnexpandedChoice, $limited[0]->result->kind);
        self::assertCount(3, $limited[0]->result->operands[0]->operands);
        $full = $deriver->derive(new ReturnQuery('more', budget: new Budget(maxCandidates: 2)), $origins);
        self::assertSame([30, 60], array_column(iterator_to_array($full), 'result'));
        self::assertCount(2, $full[0]->evidence);
        self::assertSame(3, $full->statistics->publishedAlternatives);
    }

    public function testAStopInsideADeclinedModelPreventsFallbackAndLaterBranches(): void
    {
        $calls = [];
        $decline = new MicroEvaluator('decline', '1', EvaluationOperation::Function, 'wrap', static function (Evaluation $evaluation) use (&$calls): ?Term {
            $calls[] = 'wrap';
            $evaluation->input(0);
            return null;
        }, priority: 5);
        $fallback = static function (Evaluation $evaluation) use (&$calls): Term {
            $calls[] = $evaluation->name;
            return Term::constant(1);
        };
        $models = [$decline, new MicroEvaluator('fallback', '1', EvaluationOperation::Function, 'wrap', $fallback), new MicroEvaluator('another', '1', EvaluationOperation::Function, 'later', $fallback)];
        $program = Deriver::prepare(new Sources([new Source('f.php', '<?php function f($x){ if($x) return wrap(opaque()); return later();}')]), new DeriverConfig(evaluators: $models));
        $policy = new Exploration(id: 'domain', version: '1', before: static fn (Dependency $dependency): Decision => $dependency->name === 'opaque' ? Decision::Stop : Decision::Continue);
        $result = $program->derive('f#return', $policy);
        self::assertSame(['wrap'], $calls);
        self::assertSame('POLICY_STOP', $result->exploration->interruption);
        self::assertCount(1, $result->exploration->boundaries);
        self::assertSame(['POLICY_STOP'], $result->exploration->reasons);
    }

    public function testCalleeQueriesHaveDefinitionHooksAndDepthLimits(): void
    {
        $program = Deriver::prepare(new Sources([new Source('f.php', '<?php function f($type){g(1); new $type(); $type::send();}')]));
        $sites = $program->calls();
        $policy = new Exploration(id: 'domain', version: '1', before: static fn (Dependency $dependency): Decision => $dependency->name === 'g' ? Decision::Cut : Decision::Continue);
        self::assertSame(['POLICY_CUT'], $program->derive(new CalleesQuery($sites[0]), $policy)->exploration->reasons);
        self::assertSame(['DEPTH_LIMIT'], $program->derive(new CalleesQuery($sites[0], budget: new Budget(maxDepth: 0)))->exploration->reasons);
        self::assertSame('g', $program->derive(new CalleesQuery($sites[0]))[0]->result);
        self::assertSame(['UNRESOLVED_DISPATCH'], $program->derive(new CalleesQuery($sites[1]))->exploration->reasons);
        self::assertSame(['UNRESOLVED_DISPATCH'], $program->derive(new CalleesQuery($sites[2]))->exploration->reasons);
    }

    public function testAConsumerCanDistinguishMultipleInvocationsOfTheSameEntry(): void
    {
        $program = Deriver::prepare(new Sources([new Source('f.php', '<?php function f($v){return $v;}')]));
        $scope = QueryScope::fromEntrypoints([new EntryPoint('f', [Term::constant(1)]), new EntryPoint('f', [Term::constant(2)])]);
        $contexts = [];
        $policy = new Exploration(id: 'entry', version: '1', after: static function (Branch $item) use (&$contexts): Decision {
            $contexts[$item->group][] = $item->context;
            return Decision::Continue;
        });
        $result = $program->derive(new ReturnQuery('f', $scope), $policy);
        self::assertSame([1, 2], array_column(iterator_to_array($result), 'result'));
        self::assertCount(2, array_unique($contexts['entry']));
        self::assertSame($contexts['return'], $contexts['entry']);
    }

    public function testATruthRequestCanRetainOriginsFromAllCallers(): void
    {
        $model = new MicroEvaluator('truth', '1', EvaluationOperation::Function, 'inspected', static fn (Evaluation $request): Term => $request->truth(0));
        $program = Deriver::prepare(new Sources([new Source('f.php', '<?php function inspected($v){} function a(){inspected(1);} function b(){inspected(0);} function c(){inspected(2);}')]), new DeriverConfig(evaluators: [$model]));
        $all = $program->derive('inspected#return', new Exploration(Coverage::Origins));
        self::assertSame([true, false], array_column(iterator_to_array($all), 'result'));
        self::assertCount(2, $all[0]->evidence);
        self::assertSame(0, $all->exploration->witnessCompletions);
        self::assertCount(1, $program->derive('inspected#return')[0]->evidence);
    }

    public function testTheSecondDynamicTargetDoesNotStartAfterALocalDispatchCut(): void
    {
        $program = Deriver::prepare(new Sources([new Source('callbacks.php', <<<'PHP'
            <?php
            function local(){return 42;}
            function remote(){return 43;}
            function run($flag){$fn=$flag?'local':'remote';return $fn();}
            PHP)]));
        $policy = new Exploration(id: 'first-target', version: '1', after: static fn (Branch $item): Decision => $item->group === 'dispatch' ? Decision::Cut : Decision::Continue);
        $partial = $program->derive('run#return', $policy);
        self::assertSame([42], array_column(iterator_to_array($partial), 'result'));
        self::assertArrayNotHasKey('remote', $partial->statistics->expandedBodies);
        self::assertSame(['POLICY_CUT'], $partial->exploration->reasons);
        self::assertSame([42, 43], array_column(iterator_to_array($program->derive('run#return')), 'result'));
    }

    public function testTheEntryDecisionAlsoAppliesToADescendantObservation(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', '<?php function run($v){return downstream($v);} function downstream($v){return $v;}')]));
        $scope = QueryScope::fromEntrypoints([new EntryPoint('run', [Term::constant(30)]), new EntryPoint('run', [Term::constant(60)])]);
        $query = new ReturnQuery('downstream', $scope);
        $policy = new Exploration(id: 'first-entry', version: '1', after: static fn (Branch $item): Decision => $item->group === 'entry' && $item->owner === 'run' ? Decision::Stop : Decision::Continue);
        $partial = $program->derive($query, $policy);
        self::assertSame([30], array_column(iterator_to_array($partial), 'result'));
        self::assertSame('POLICY_STOP', $partial->exploration->interruption);
        self::assertSame(1, $partial->exploration->boundaries[0]->remaining);
        self::assertSame([30, 60], array_column(iterator_to_array($program->derive($query)), 'result'));
    }

    public function testUnversionedCallbacksAreRejected(): void
    {
        $this->expectException(InvalidInputException::class);
        new Exploration(after: static fn (): Decision => Decision::Continue);
    }
}
