<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Call\Plan;

use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\PlannedCall;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlannedCall::class)]
#[Small]
final class PlannedCallTest extends TestCase
{
    public function testDescriptorRetainsTheChosenSymbolAndVersion(): void
    {
        $descriptor = new CallDescriptor('model', '1', 'target');
        $plan = new SemanticPlan([Action::returns(Expression::literal(Term::constant(42)))]);
        self::assertSame($descriptor, (new PlannedCall($descriptor, $plan))->descriptor());
    }

    public function testEvaluateSuppliesThePlanWithoutEvaluatingArguments(): void
    {
        $plan = new SemanticPlan([Action::returns(Expression::literal(Term::constant(42)))]);
        $rule = new PlannedCall(new CallDescriptor('model', '1', 'target'), $plan);
        self::assertSame($plan, $rule->evaluate(new CallDescription('target', new Signature(), new TargetProfile()))->plan);
    }
}
