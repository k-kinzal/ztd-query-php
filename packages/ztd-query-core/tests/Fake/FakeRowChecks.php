<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Shadow\Mutation\RowChecks;

/**
 * Row checks that refuse the rows given, and record what they were asked.
 */
final class FakeRowChecks implements RowChecks
{
    /**
     * Rows asked about together, by table.
     *
     * @var list<array{string, array<int, array<string, mixed>>}>
     */
    public array $prepared = [];

    /**
     * Rows asked about one at a time, in order.
     *
     * @var list<array<string, mixed>>
     */
    public array $asked = [];

    /**
     * @param list<array<string, int|string|bool|null>> $broken Rows that break a constraint
     */
    public function __construct(private readonly array $broken = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function prepare(string $tableName, array $rows): void
    {
        $this->prepared[] = [$tableName, $rows];
    }

    /**
     * {@inheritDoc}
     */
    public function refusal(string $tableName, array $row): ?SimulationException
    {
        $this->asked[] = $row;

        return in_array($row, $this->broken, true)
            ? new CheckViolationException('SQL', $tableName, 'c', 'broken c', 'HY000', 3819)
            : null;
    }
}
