<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\ArgumentDemand;
use Deriver\Deriver\Evaluator\Call\CallDecision;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\Location\LocationRef;
use Deriver\Deriver\Evaluator\Call\Plan\PlannedCall;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Call\Provider\RefinementEvaluator;
use Deriver\Deriver\Evaluator\Call\State\ClonePolicy;
use Deriver\Deriver\Evaluator\Call\State\InvalidationPolicy;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Projection;
use Deriver\Deriver\Evaluator\Request\StateQuery;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Medium]
final class EffectProfileTest extends TestCase
{
    public function testAStopWhileSelectingAPlanSkipsTheModelAndRetainsTheBoundary(): void
    {
        $model = new class () implements ArgumentDemand {
            public int $attempts = 0;

            #[Override]
            public function descriptor(): CallDescriptor
            {
                return new CallDescriptor('cache.mode', '2', 'ttl', new Signature([new Parameter('mode')]));
            }

            #[Override]
            public function demand(CallDescription $call): array
            {
                return ['mode'];
            }

            #[Override]
            public function evaluate(CallDescription $call): CallDecision
            {
                $this->attempts++;
                return CallDecision::unsupported('CACHE_UNKNOWN_MODE');
            }
        };
        $source = new Source('f.php', '<?php function mode(){return 4;} function subject(){return ttl(mode());}');
        $program = Deriver::prepare(new Sources([$source]), new DeriverConfig(extensions: new Contributions(evaluators: [$model])));
        $policy = new Exploration(id: 'stop', version: '1', before: static fn (Dependency $point): Decision => $point->name === 'mode' ? Decision::Stop : Decision::Continue);
        $limited = $program->derive('subject#return', $policy);
        self::assertSame('POLICY_STOP', $limited->exploration->interruption);
        self::assertSame(0, $model->attempts);
        $full = $program->derive('subject#return');
        self::assertSame(1, $model->attempts);
        self::assertSame(['UNSUPPORTED_EVALUATOR_CASE'], $full->exploration->reasons);
        self::assertStringContainsString('CACHE_UNKNOWN_MODE', (new \Deriver\Reporter\JsonReporter())->report($full));
    }

    public function testTheSameSlotFollowsAliasBranchCloneAndFluentReturnIdentities(): void
    {
        $source = new Source('app.php', <<<'PHP'
            <?php
            function simple(){ $q=new Builder; $q->put('A'); return $q->get(); }
            function aliasing(){ $q=new Builder; $r=$q; $r->put('A'); return $q->get(); }
            function branched($x){ $q=new Builder; if($x)$q->put('A'); else $q->put('B'); return $q->get(); }
            function cloning(){ $q=new Builder; $q->put('A'); $r=clone $q; $q->put('B'); return $r->get(); }
            function unknown(){ $q=new Builder; $q->put('A'); $q->opaque(); return $q->get(); }
            function forwarded(){ $q=new Builder; $q->put('A'); opaque($q); return $q->get(); }
            function chain(){ $q=new Builder; return $q->put('A')->get(); }
            PHP);
        $models = [
            new PlannedCall(new CallDescriptor('state.put', '1', 'Builder::put', new Signature([new Parameter('text')])), new SemanticPlan([Action::write('query.sql', Expression::parameter('text')), Action::returns(Expression::receiver())], writes: ['query.sql'])),
            new PlannedCall(new CallDescriptor('state.get', '1', 'Builder::get'), new SemanticPlan([Action::returns(Expression::state('query.sql'))], reads: ['query.sql'])),
        ];
        $profile = static fn (StateSlot $slot): DeriverConfig => new DeriverConfig(extensions: new Contributions(evaluators: $models, stateSlots: [$slot]));
        $deriver = Deriver::prepare(new Sources([$source]), $profile(new StateSlot('query.sql', 'string', Term::constant(''))));
        self::assertSame('A', $deriver->derive('simple#return')[0]->result);
        self::assertSame('A', $deriver->derive('aliasing#return')[0]->result);
        self::assertSame('A', $deriver->derive('cloning#return')[0]->result);
        self::assertSame('A', $deriver->derive('chain#return')[0]->result);
        self::assertSame(['A', 'B'], array_column(iterator_to_array($deriver->derive('branched#return')), 'result'));
        self::assertSame(['UNKNOWN_EFFECT'], $deriver->derive('unknown#return')->exploration->reasons);
        self::assertContains('MISSING_SIGNATURE', $deriver->derive('forwarded#return')->exploration->reasons);
        $call = $deriver->calls('put')[0];
        self::assertNotNull($call->returned);
        $slot = Projection::stateSlot('query.sql');
        self::assertSame('A', $deriver->derive(new ValueQuery($call->returned, $slot))[0]->result);
        self::assertSame('A', $deriver->derive(new StateQuery($call->afterInvocation(), 'q', $slot))[0]->result);
        $custom = $deriver->withConfig($profile(new StateSlot('query.sql', 'string', Term::constant(''), ClonePolicy::Reset, InvalidationPolicy::Preserve)));
        self::assertSame('', $custom->derive('cloning#return')[0]->result);
        self::assertSame('A', $custom->derive('unknown#return')[0]->result);
        self::assertNotSame($custom->derive('simple#return')->reference->id, $deriver->derive('simple#return')->reference->id);
    }

    public function testReplacingCapturedSourceRequiresExplicitIntentAndVersionsThePlan(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', '<?php function known(){return 7;} function f(){return known();}')]));
        $profile = static fn (int $value, bool $replace): DeriverConfig => new DeriverConfig(extensions: new Contributions(evaluators: [
            new PlannedCall(new CallDescriptor('rule', '1', 'known', replaceSource: $replace), new SemanticPlan([Action::returns(Expression::literal(Term::constant($value)))])),
        ]));
        $source = $program->withConfig($profile(10, false))->derive('f#return');
        $first = $program->withConfig($profile(10, true))->derive('f#return');
        $second = $program->withConfig($profile(20, true))->derive('f#return');
        self::assertSame(7, $source[0]->result);
        self::assertSame(10, $first[0]->result);
        self::assertSame(20, $second[0]->result);
        self::assertNotSame($source->reference->id, $first->reference->id);
        self::assertNotSame($first->reference->id, $second->reference->id);
        self::assertArrayNotHasKey('known', $first->statistics->expandedBodies);
    }

    public function testAReferenceWriteIsVisibleOnlyAfterInvocation(): void
    {
        $plan = new SemanticPlan([
            Action::assign(LocationRef::parameter('v'), Expression::literal(Term::constant(42))),
            Action::returns(Expression::literal(Term::constant(null))),
        ], writes: ['parameter:v']);
        $descriptor = new CallDescriptor('ref', '1', 'edit', new Signature([new Parameter('v', byReference: true)]));
        $deriver = Deriver::prepare(new Sources([new Source('app.php', '<?php function fromReference(){ $v=1; edit($v); return $v; }')]), new DeriverConfig(extensions: new Contributions(evaluators: [new PlannedCall($descriptor, $plan)])));
        $site = $deriver->calls('edit')[0];
        self::assertSame(1, $deriver->derive(new StateQuery($site->beforeInvocation(), 'v'))[0]->result);
        self::assertSame(42, $deriver->derive(new StateQuery($site->afterInvocation(), 'v'))[0]->result);
        self::assertSame(42, $deriver->derive('fromReference#return')[0]->result);
    }

    public function testStableInputCorrelationIsOptionalAndDoesNotCrossWritesOrReferenceBindings(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            function stable($x){return ($x?10:20)+($x?1:2);}
            function reassigned($x){$a=$x?10:20; $x=nextFlag(); return $a+($x?1:2);}
            function viaReference(&$x){return ($x?10:20)+($x?1:2);}
            PHP)]));
        $profile = $program->withConfig(new DeriverConfig(correlatePredicates: true));
        self::assertSame([11, 12, 21, 22], array_column(iterator_to_array($program->derive('stable#return')), 'result'));
        self::assertSame([11, 22], array_column(iterator_to_array($profile->derive('stable#return')), 'result'));
        self::assertSame([11, 12, 21, 22], array_column(iterator_to_array($profile->derive('reassigned#return')), 'result'));
        self::assertSame([11, 12, 21, 22], array_column(iterator_to_array($profile->derive('viaReference#return')), 'result'));
    }

    public function testAnExplicitRefinementCanRuleOutOnlyTheJustifiedArm(): void
    {
        $provider = new class () implements RefinementEvaluator {
            #[Override]
            public function id(): string
            {
                return 'deployment';
            }

            #[Override]
            public function version(): string
            {
                return '1';
            }

            #[Override]
            public function refine(Term $predicate, bool $truth): ?Term
            {
                return !$truth && $predicate->kind === TermKind::Reference && $predicate->literal === '$enabled' ? Term::constant(false) : null;
            }
        };
        $program = Deriver::prepare(new Sources([new Source('app.php', '<?php function ttl($enabled){return $enabled ? 30 : 0;}')]));
        $profile = $program->withConfig(new DeriverConfig(extensions: new Contributions(providers: [$provider])));
        self::assertCount(2, $program->derive('ttl#return'));
        $selected = $profile->derive('ttl#return');
        self::assertSame([30], array_column(iterator_to_array($selected), 'result'));
        self::assertSame(1, $selected->statistics->evaluatorApplications);
    }
}
