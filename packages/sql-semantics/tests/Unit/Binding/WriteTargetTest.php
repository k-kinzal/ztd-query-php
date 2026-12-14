<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(WriteTarget::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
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
