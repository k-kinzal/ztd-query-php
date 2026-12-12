<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertSourceKind;

#[CoversClass(InsertSourceKind::class)]
#[Small]
final class InsertSourceKindTest extends TestCase
{
    public function testCasesExposeInsertSourceKinds(): void
    {
        self::assertSame('values', InsertSourceKind::Values->value);
        self::assertSame('query', InsertSourceKind::Query->value);
        self::assertSame('default_values', InsertSourceKind::DefaultValues->value);
        self::assertSame('assignments', InsertSourceKind::Assignments->value);
    }
}
