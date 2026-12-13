<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Call\Provider;

use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest
 */
#[CoversClass(DispatchRequest::class)]
#[UsesClass(TargetProfile::class)]
#[UsesClass(SourceRef::class)]
#[UsesClass(Term::class)]
#[Small]
final class DispatchRequestTest extends TestCase
{
    public function testKeepsTheEvaluatedReceiverAndCallSite(): void
    {
        $source = new SourceRef('s', 'f.php', 0, 1);
        $receiver = Term::parameter('service', 'Contract');
        $request = new DispatchRequest($receiver, 'label', false, $source, new TargetProfile());
        self::assertSame($receiver, $request->receiver);
        self::assertSame($source, $request->source);
        self::assertFalse($request->static);
    }

    public function testInputRequestsOnlyTheSelectedArgument(): void
    {
        $request = new DispatchRequest(Term::parameter('s'), 'get', false, new SourceRef('s', 'a', 0, 1), new TargetProfile(), input: static fn (int|string $key): Term => Term::constant($key));
        self::assertSame('name', $request->input('name')->literal);
        self::assertSame(2, $request->input(2)->literal);
    }

    public function testInputRejectsUnavailableBindings(): void
    {
        $this->expectException(\Deriver\Exception\EvaluationContractException::class);
        (new DispatchRequest(Term::parameter('s'), 'get', false, new SourceRef('s', 'a', 0, 1), new TargetProfile()))->input(0);
    }

    public function testInputsRetainsOnlyArgumentsRequestedByThisAttempt(): void
    {
        $request = new DispatchRequest(Term::parameter('s'), 'get', false, new SourceRef('s', 'a', 0, 1), new TargetProfile(), input: static fn (int|string $key): Term => Term::constant($key));
        $first = clone $request;
        $second = clone $request;
        $first->input('key');
        $second->input(2);
        self::assertSame(['key'], array_keys($first->inputs()));
        self::assertSame([2], array_keys($second->inputs()));
        self::assertSame([], $request->inputs());
    }
}
