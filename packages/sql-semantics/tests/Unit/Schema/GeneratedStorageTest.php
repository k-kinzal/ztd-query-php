<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\GeneratedStorage;

#[CoversClass(GeneratedStorage::class)]
#[Small]
final class GeneratedStorageTest extends TestCase
{
    public function testCasesExposeGeneratedStorageKinds(): void
    {
        self::assertSame('virtual', GeneratedStorage::Virtual->value);
        self::assertSame('stored', GeneratedStorage::Stored->value);
    }
}
