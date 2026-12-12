<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(MutationTableLookup::class)]
final class MutationTableLookupTest extends TestCase
{
    public function testTableNameReturnsTheNameTheRegistryHoldsATableUnder(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));

        self::assertSame('Users', (new MutationTableLookup($registry))->tableName('users'));
    }

    public function testTableNameFindsADroppedTableAndAShadowTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Archive', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->markRemoved('Archive');
        $lookup = new MutationTableLookup($registry);

        self::assertSame('Archive', $lookup->tableName('ARCHIVE'));
        self::assertSame('Orders', $lookup->tableName('orders', ['Items', 'Orders']));
    }

    public function testTableNameReturnsTheNameItselfWhenTheSessionHoldsNoSuchTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));

        self::assertSame('Missing', (new MutationTableLookup($registry))->tableName('Missing', ['other']));
    }

    public function testDefinitionReturnsTheDefinitionOfATable(): void
    {
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', $definition);

        self::assertSame($definition, (new MutationTableLookup($registry))->definition('SELECT 1', 'users'));
    }

    public function testDefinitionRejectsAnUnknownTable(): void
    {
        $lookup = new MutationTableLookup(new TableDefinitionRegistry());

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('missing');

        $lookup->definition('UPDATE missing SET id = 1', 'missing');
    }

    public function testAssertTableWasNotRemovedAcceptsATableTheSessionHolds(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));

        (new MutationTableLookup($registry))->assertTableWasNotRemoved('DELETE FROM users', 'users');
        (new MutationTableLookup($registry))->assertTableWasNotRemoved('DELETE FROM missing', 'missing');

        self::assertFalse($registry->isRemoved('users'));
    }

    public function testAssertTableWasNotRemovedRejectsADroppedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->markRemoved('users');

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new MutationTableLookup($registry))->assertTableWasNotRemoved('DELETE FROM users', 'users');
    }
}
