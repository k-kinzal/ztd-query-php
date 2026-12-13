<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchDecision;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchProvider;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget;
use Deriver\Deriver\Evaluator\Call\Provider\MethodBinding;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\EntryPoint;
use Deriver\Deriver\Evaluator\Request\ParameterQuery;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use Deriver\Exception\EvaluationContractException;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Medium]
final class DispatchProfileTest extends TestCase
{
    public function testACutReceiverCannotBeClosedByAnUnconditionalBinding(): void
    {
        $source = new Source('app.php', '<?php function run(){ return factory()->publish(); }');
        $profile = new Contributions(providers: [
            new MethodBinding('binding', '1', 'publish', ['DefaultBus::send'], exhaustive: true, assumptions: ['default installation']),
        ]);
        $program = Deriver::prepare(new Sources([$source]), new DeriverConfig(extensions: $profile));
        $query = new CalleesQuery($program->calls('publish')[0]);
        $policy = new Exploration(id: 'skip-factory', version: '1', before: static fn (Dependency $d): Decision => $d->name === 'factory' ? Decision::Cut : Decision::Continue);
        $limited = $program->derive($query, $policy);
        self::assertSame(['POLICY_CUT'], $limited->exploration->reasons);
        self::assertSame([], $limited->exploration->resolutions);
        self::assertInstanceOf(Term::class, $limited[0]->result);
        self::assertSame('DefaultBus::send', $program->derive($query)[0]->result);
    }

    public function testTypedAndFactoryReceiversSelectImplementationsWithoutTurningCallableReferencesIntoCalls(): void
    {
        $source = new Source('app.php', <<<'PHP'
            <?php
            interface Port { function send($v); }
            final class Local implements Port { function send($v){return 1;} }
            final class Cloud implements Port { function send($v){return 1;} }
            final class Other { function send($v){return 1;} }
            function typed(Port $p){$callback=$p->send(...); $p->send('first'); $p->send('second');}
            function factory(){return service('transport')->send('third');}
            function independent(Other $p){return $p->send('other');}
            PHP);
        $program = Deriver::prepare(new Sources([$source]));
        $factory = new MicroEvaluator('app.service', '1', EvaluationOperation::Function, 'service', static fn (Evaluation $e): ?Term => $e->input(0)->literal === 'transport' ? new Term(TermKind::Object, 'service', attributes: ['class' => 'Local', 'type' => 'Local']) : null);
        $binding = new MethodBinding('app.port', '1', 'send', ['Local::send', 'Cloud::send'], receiverType: 'Port', exhaustive: true, assumptions: ['installed transports']);
        $profile = $program->withConfig(new DeriverConfig(evaluators: [$factory], extensions: new Contributions(providers: [$binding])));
        $sites = $profile->calls('send');
        self::assertCount(4, $sites);
        self::assertNotSame($sites[0]->source->start, $sites[1]->source->start);
        self::assertSame('Port::send', $program->derive(new CalleesQuery($program->calls('send')[0]))[0]->result);
        self::assertSame(['Local::send', 'Cloud::send'], array_column(iterator_to_array($profile->derive(new CalleesQuery($sites[0]))), 'result'));
        self::assertSame('Local::send', $profile->derive(new CalleesQuery($sites[2]))[0]->result);
        self::assertSame('Other::send', $profile->derive(new CalleesQuery($sites[3]))[0]->result);
        $local = $profile->derive(new ParameterQuery('Local::send', 'v'));
        $cloud = $profile->derive(new ParameterQuery('Cloud::send', 'v'));
        $other = $profile->derive(new ParameterQuery('Other::send', 'v'));
        self::assertEqualsCanonicalizing(['first', 'second', 'third'], array_column(iterator_to_array($local), 'result'));
        self::assertSame(['first', 'second'], array_column(iterator_to_array($cloud), 'result'));
        self::assertSame(['other'], array_column(iterator_to_array($other), 'result'));
    }

    public function testAnAliasIsScopedInBothDirectionsEvenWhenImplementationsReturnTheSameValue(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            interface Port {function send($value);}
            class Local implements Port {function send($value){return 1;}}
            class Cloud implements Port {function send($value){return 1;}}
            class Other {function send($value){return 1;}}
            function checkout($p){return $p->publish('A');}
            function admin($p){return $p->publish('B');}
            function unrelated($p){return $p->other('C');}
            function parentCall($p){return checkout($p);}
            PHP)]));
        $model = new Contributions(providers: [
            new MethodBinding('checkout', '1', 'publish', ['Local::send'], owner: 'checkout', exhaustive: true, assumptions: ['local installation']),
            new MethodBinding('admin', '1', 'publish', ['Cloud::send'], owner: 'admin', exhaustive: true, assumptions: ['remote admin']),
        ]);
        $deriver = $program->withConfig(new DeriverConfig(extensions: $model));
        $calls = $deriver->calls('publish');
        $local = $deriver->derive(new CalleesQuery($calls[0]));
        self::assertSame(['Local::send'], array_column(iterator_to_array($local), 'result'));
        self::assertSame([], $local->statistics->expandedBodies);
        self::assertSame(['local installation'], $local->exploration->resolutions[0]->assumptions);
        self::assertSame($calls[0]->source->id(), $local->exploration->resolutions[0]->source->id());
        self::assertStringContainsString('"exhaustive": true', (new \Deriver\Reporter\JsonReporter())->report($local));
        self::assertSame(['Cloud::send'], array_column(iterator_to_array($deriver->derive(new CalleesQuery($calls[1]))), 'result'));
        self::assertSame(1, $deriver->derive('checkout#return')[0]->result);
        self::assertSame(1, $deriver->derive('admin#return')[0]->result);
        self::assertSame(['A'], array_column(iterator_to_array($deriver->derive('Local::send#parameter(value)')), 'result'));
        self::assertCount(0, $deriver->derive('admin -> Local::send#parameter(value)'));
        self::assertSame('B', $deriver->derive('admin -> Cloud::send#parameter(value)')[0]->result);
        self::assertSame(1, $deriver->derive('parentCall -> ... -> Local::send#return')[0]->result);
        self::assertSame(['UNRESOLVED_DISPATCH'], $deriver->derive(new CalleesQuery($deriver->calls('other')[0]))->exploration->reasons);
        $scope = static fn (string $entry): ParameterQuery => new ParameterQuery('Local::send', 'value', QueryScope::fromEntrypoints([new EntryPoint($entry)]));
        self::assertSame('A', $deriver->derive($scope('parentCall'))[0]->result);
        self::assertCount(0, $deriver->derive($scope('admin')));
    }

    public function testOpenAndClosedSetsRemainDifferentAcrossProfiles(): void
    {
        $program = Deriver::prepare(new Sources([new Source('app.php', '<?php class A{function send($x){return $x;}} function f($s){return $s->send(42);}')]));
        $bind = static fn (string $symbol, bool $closed): Deriver => $program->withConfig(new DeriverConfig(extensions: new Contributions(providers: [
            new MethodBinding('route', '1', 'send', [$symbol], exhaustive: $closed, assumptions: ['local config']),
        ])));
        $targets = static fn (Deriver $profile) => $profile->derive(new CalleesQuery($profile->calls()[0]));
        $open = $bind('A::send', false);
        $closed = $bind('A::send', true);
        self::assertCount(2, $targets($open));
        self::assertSame(['UNRESOLVED_DISPATCH'], $targets($open)->exploration->reasons);
        self::assertSame(['UNRESOLVED_DISPATCH'], $open->derive('f#return')->exploration->reasons);
        self::assertSame(['UNRESOLVED_DISPATCH'], $open->derive('A::send#parameter(x)')->exploration->reasons);
        self::assertSame(['A::send'], array_column(iterator_to_array($targets($closed)), 'result'));
        self::assertSame(42, $closed->derive('f#return')[0]->result);
        self::assertNotSame($targets($open)->reference->id, $targets($closed)->reference->id);
        self::assertNotSame($targets($bind('B::send', true))->reference->id, $targets($closed)->reference->id);
        self::assertSame($targets($bind('A::send', false))->reference->id, $targets($open)->reference->id);
    }

    public function testAnEntryBindingOnlyAppliesToInvocationsFromThatEntry(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            class Local {function send($value){return $value;}}
            function forward($p){return $p->publish('A');}
            function web($p){return forward($p);}
            function cli($p){return forward($p);}
            PHP)]), new DeriverConfig(extensions: new Contributions(providers: [
                new MethodBinding('local', '1', 'publish', ['Local::send'], entry: 'web', owner: 'forward', exhaustive: true, assumptions: ['web container']),
            ])));
        $site = $deriver->calls('publish')[0];
        $query = static fn (string $entry): CalleesQuery => new CalleesQuery($site, QueryScope::fromEntrypoints([new EntryPoint($entry, symbolicArguments: true)]));
        self::assertSame('Local::send', $deriver->derive($query('web'))[0]->result);
        self::assertSame(['UNRESOLVED_DISPATCH'], $deriver->derive($query('cli'))->exploration->reasons);
        self::assertSame('A', $deriver->derive('web -> ... -> Local::send#parameter(value)')[0]->result);
        self::assertCount(0, $deriver->derive('cli -> ... -> Local::send#parameter(value)'));
    }

    public function testAProgrammaticProviderRequestsOneInputAndKeepsAnUncertainTargetOpen(): void
    {
        $provider = new class () implements DispatchProvider {
            #[Override]
            public function id(): string
            {
                return 'resolver';
            }

            #[Override]
            public function version(): string
            {
                return '2';
            }

            #[Override]
            public function resolve(DispatchRequest $request): DispatchDecision
            {
                return $request->method === 'route' && $request->arguments === ['name', 'unused'] && $request->input('name')->literal === 'inbox'
                    ? new DispatchDecision([new DispatchTarget('Local::send', condition: Term::parameter('enabled')), new DispatchTarget('Cloud::send', condition: Term::constant(false))], true, ['registered routes'])
                    : new DispatchDecision();
            }
        };
        $deriver = Deriver::prepare(new Sources([new Source('app.php', <<<'PHP'
            <?php
            class Local {function send($name,$unused){return $name;}}
            function name(){return 'inbox';}
            function expensive(){return 10;}
            function f($s){return $s->route(name: name(), unused: expensive());}
            function g($s){return $s->another('other');}
            PHP)]), new DeriverConfig(extensions: new Contributions(providers: [$provider])));
        $targets = $deriver->derive(new CalleesQuery($deriver->calls('route')[0]));
        self::assertSame('Local::send', $targets[0]->result);
        self::assertCount(2, $targets);
        self::assertFalse($targets->exploration->resolutions[0]->exhaustive);
        self::assertSame(['name'], $targets->exploration->resolutions[0]->inputs);
        self::assertSame(['UNRESOLVED_DISPATCH'], $targets->exploration->reasons);
        self::assertSame(['name' => 1], $targets->statistics->expandedBodies);
        self::assertSame('inbox', $deriver->derive('Local::send#parameter(name)')[0]->result);
        self::assertCount(0, $deriver->derive('g -> Local::send#parameter(name)'));
    }

    public function testAmbiguousExhaustiveBindingsAreRejected(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php function f($s){return $s->send();}')]), new DeriverConfig(extensions: new Contributions(providers: [
            new MethodBinding('one', '1', 'send', ['A::send'], exhaustive: true, assumptions: ['production']),
            new MethodBinding('two', '1', 'send', ['B::send']),
        ])));
        $this->expectException(EvaluationContractException::class);
        $deriver->derive(new CalleesQuery($deriver->calls()[0]));
    }
}
