<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Binding\WriteKind;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;

#[CoversClass(WriteTarget::class)]
#[Small]
final class WriteTargetTest extends TestCase
{
    public function testExposesWriteTargetProperties(): void
    {
        $table = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $write = new WriteTarget(new Span(0, 30), WriteKind::Insert, $table, ['id']);

        self::assertSame(WriteKind::Insert, $write->kind);
        self::assertSame($table, $write->table);
        self::assertSame(['id'], $write->targetColumns);
    }
}
