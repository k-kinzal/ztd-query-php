<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\QualifiedName;

#[CoversClass(QualifiedName::class)]
#[Small]
final class QualifiedNameTest extends TestCase
{
    public function testToStringFormatsOptionalSchema(): void
    {
        self::assertSame('users', (new QualifiedName(null, 'users'))->toString());
        self::assertSame('public.users', (new QualifiedName('public', 'users'))->toString());
    }

    public function testMatchesHonorsCaseSensitivity(): void
    {
        $a = new QualifiedName('public', 'Users');
        $b = new QualifiedName('PUBLIC', 'users');

        self::assertTrue($a->matches($b, true));
        self::assertFalse($a->matches($b, false));
        self::assertFalse($a->matches(new QualifiedName(null, 'users'), true));
    }

    public function testEqualPartComparesIdentifiers(): void
    {
        self::assertTrue(QualifiedName::equalPart('Users', 'users', true));
        self::assertFalse(QualifiedName::equalPart('Users', 'users', false));
    }
}
