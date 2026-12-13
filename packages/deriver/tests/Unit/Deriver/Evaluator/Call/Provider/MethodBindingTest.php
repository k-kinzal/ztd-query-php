<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Call\Provider;

use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\MethodBinding;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\SourceRef;
use Deriver\Exception\InvalidInputException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(MethodBinding::class)]
#[Small]
final class MethodBindingTest extends TestCase
{
    public function testIdAppearsInTheRuleManifest(): void
    {
        self::assertSame('rule', (new MethodBinding('rule', '1', 'publish', ['Bus::send']))->id());
    }

    public function testVersionDescribesTheConsumerContract(): void
    {
        self::assertSame('2', (new MethodBinding('rule', '2', 'publish', ['Bus::send']))->version());
    }

    public function testMethodsForSelectsAnAliasCaseInsensitively(): void
    {
        $rule = new MethodBinding('rule', '1', 'publish', ['Bus::send']);
        self::assertSame(['publish'], $rule->methodsFor('BUS::Send'));
        self::assertSame([], $rule->methodsFor('Other::send'));
    }

    public function testResolveChecksTypeAndScopeBeforePublishingTargets(): void
    {
        $rule = new MethodBinding('rule', '1', 'publish', ['Bus::send'], entry: 'main', owner: 'send', receiverType: 'Port');
        $request = static fn (string $type, string $entry, bool $static = false): DispatchRequest => new DispatchRequest(Term::parameter('service', $type), 'Publish', $static, new SourceRef('s', 'a', 0, 1), new TargetProfile(), 'send', $entry);
        self::assertSame('Bus::send', $rule->resolve($request('Port', 'main'))->targets[0]->symbol);
        self::assertSame([], $rule->resolve($request('Other', 'main'))->targets);
        self::assertSame([], $rule->resolve($request('Port', 'admin'))->targets);
        self::assertSame([], $rule->resolve($request('Port', 'main', true))->targets);
    }

    public function testExhaustiveBindingsRequireANonemptyAssumption(): void
    {
        $this->expectException(InvalidInputException::class);
        new MethodBinding('rule', '1', 'publish', ['Bus::send'], exhaustive: true, assumptions: [' ']);
    }
}
