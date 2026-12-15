<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\ConflictTargetKeys;

#[CoversClass(ConflictTargetKeys::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(InvalidStatementException::class)]
#[UsesClass(UnsupportedSqlException::class)]
final class ConflictTargetKeysTest extends TestCase
{
    public function testOfWithoutATargetIsEveryDeclaredKey(): void
    {
        $declared = ['PRIMARY' => ['id'], 'code_UNIQUE' => ['code']];

        self::assertSame($declared, (new ConflictTargetKeys())->of($declared, [], 'sql'));
    }

    public function testOfIsTheKeyOverExactlyTheColumnsTheTargetNames(): void
    {
        $declared = ['PRIMARY' => ['id'], 'unique_0' => ['a', 'b'], 'unique_1' => ['a']];

        self::assertSame(['unique_0' => ['a', 'b']], (new ConflictTargetKeys())->of($declared, ['B', 'a'], 'sql'));
    }

    public function testOfRefusesATargetNoDeclaredKeyMatches(): void
    {
        try {
            (new ConflictTargetKeys())->of(['PRIMARY' => ['id']], ['email'], 'sql');
            self::fail('The target was taken as a key.');
        } catch (InvalidStatementException $refusal) {
            self::assertSame(ConflictTargetKeys::NO_MATCH, $refusal->databaseError()?->message);
        }
    }

    public function testNormalizedComparesNamesInAnyOrderAndCase(): void
    {
        self::assertSame(['a', 'b'], ConflictTargetKeys::normalized([3 => 'B', 1 => 'a']));
    }
}
