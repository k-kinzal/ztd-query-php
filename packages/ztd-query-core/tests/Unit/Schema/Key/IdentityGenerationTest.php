<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Key;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\Key\IdentityGeneration;

#[CoversClass(IdentityGeneration::class)]
final class IdentityGenerationTest extends TestCase
{
    public function testListsWhenTheDatabaseNumbersAnIdentityColumn(): void
    {
        self::assertSame([IdentityGeneration::Always, IdentityGeneration::ByDefault], IdentityGeneration::cases());
    }
}
