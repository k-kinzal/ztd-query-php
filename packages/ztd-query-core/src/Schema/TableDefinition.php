<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\PartialUniqueIndex;
use ZtdQuery\Schema\Partition\TablePartitioning;
use ZtdQuery\Schema\Partition\TablePartitionKey;
use ZtdQuery\Schema\Partition\TablePartitionRelation;

/**
 * Structured representation of a table's schema metadata.
 *
 * Values remain opaque to the neutral core until a platform interprets them.
 * This also preserves driver values such as LOB streams and caller literals.
 *
 * @phpstan-type RowValue mixed
 * @phpstan-type Row array<string, RowValue>
 */
final class TableDefinition
{
    /**
     * @var array<string, ColumnDeclaration>
     */
    public readonly array $typedColumns;

    /**
     * @var array<string, string>
     */
    public readonly array $columnDefaults;

    /**
     * @var array<string, IdentityGenerationStrategy>
     */
    public readonly array $identityStrategies;

    /**
     * @var array<string, string>
     */
    public readonly array $generatedExpressions;

    /**
     * @var array<string, ForeignKeyDefinition>
     */
    public readonly array $foreignKeys;

    /**
     * @var TablePartitioning|null How the table is divided, or null when it is not
     */
    public readonly ?TablePartitioning $partitioning;

    /**
     * @var TablePartitionKey|null What the division is by, or null when there is none
     */
    public readonly ?TablePartitionKey $partitionKey;

    /**
     * @var TablePartitionRelation|null The table this one is a partition of, or null when it is not one
     */
    public readonly ?TablePartitionRelation $partitionRelation;

    /**
     * @var array<string, PartialUniqueIndex>
     */
    public readonly array $partialUniqueIndexes;

    /**
     * @var list<CheckConstraint> The CHECK constraints, in the order the table declares them
     */
    public readonly array $checkConstraints;

    /**
     * @param list<string> $columns Column names in declaration order.
     * @param array<string, string> $columnTypes Column name => MySQL type string.
     * @param list<string> $primaryKeys Primary key column names.
     * @param list<string> $notNullColumns Columns with NOT NULL constraint.
     * @param array<string, list<string>> $uniqueConstraints Key name => column list.
     * @param array<string, ColumnDeclaration> $typedColumns Column name => structured ColumnDeclaration.
     * @param array<string, string> $columnDefaults Column name => SQL default expression.
     * @param array<string, IdentityGenerationStrategy> $identityStrategies Column name => shadow generation strategy.
     * @param array<string, string> $generatedExpressions Column name => database generated expression.
     * @param array<string, ForeignKeyDefinition> $foreignKeys Constraint name => foreign-key definition.
     * @param TablePartitioning|null $partitioning Named partition selection predicates.
     * @param TablePartitionKey|null $partitionKey Declarative partition key metadata.
     * @param TablePartitionRelation|null $partitionRelation Parent partition relationship.
     * @param array<string, PartialUniqueIndex> $partialUniqueIndexes Partial unique indexes keyed by name.
     * @param list<CheckConstraint> $checkConstraints CHECK constraints in declaration order.
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $columnTypes,
        public readonly array $primaryKeys,
        public readonly array $notNullColumns,
        public readonly array $uniqueConstraints,
        array $typedColumns = [],
        array $columnDefaults = [],
        array $identityStrategies = [],
        array $generatedExpressions = [],
        array $foreignKeys = [],
        ?TablePartitioning $partitioning = null,
        ?TablePartitionKey $partitionKey = null,
        ?TablePartitionRelation $partitionRelation = null,
        array $partialUniqueIndexes = [],
        array $checkConstraints = [],
    ) {
        $this->typedColumns = $typedColumns;
        $this->columnDefaults = $columnDefaults;
        $this->identityStrategies = $identityStrategies;
        $this->generatedExpressions = $generatedExpressions;
        $this->foreignKeys = $foreignKeys;
        $this->partitioning = $partitioning;
        $this->partitionKey = $partitionKey;
        $this->partitionRelation = $partitionRelation;
        $this->partialUniqueIndexes = $partialUniqueIndexes;
        $this->checkConstraints = $checkConstraints;
    }

    /**
     * Candidate keys.
     *
     * @return CandidateKeySet
     */
    public function candidateKeys(): CandidateKeySet
    {
        return CandidateKeySet::fromSchema($this->primaryKeys, $this->uniqueConstraints);
    }

    /**
     * With partitioning.
     *
     * @param ?TablePartitioning $partitioning
     * @return self
     */
    public function withPartitioning(?TablePartitioning $partitioning): self
    {
        return new self(
            $this->columns,
            $this->columnTypes,
            $this->primaryKeys,
            $this->notNullColumns,
            $this->uniqueConstraints,
            $this->typedColumns,
            $this->columnDefaults,
            $this->identityStrategies,
            $this->generatedExpressions,
            $this->foreignKeys,
            $partitioning,
            $this->partitionKey,
            $this->partitionRelation,
            $this->partialUniqueIndexes,
            $this->checkConstraints,
        );
    }

    /**
     * With partition key.
     *
     * @param ?TablePartitionKey $partitionKey
     * @return self
     */
    public function withPartitionKey(?TablePartitionKey $partitionKey): self
    {
        return new self(
            $this->columns,
            $this->columnTypes,
            $this->primaryKeys,
            $this->notNullColumns,
            $this->uniqueConstraints,
            $this->typedColumns,
            $this->columnDefaults,
            $this->identityStrategies,
            $this->generatedExpressions,
            $this->foreignKeys,
            $this->partitioning,
            $partitionKey,
            $this->partitionRelation,
            $this->partialUniqueIndexes,
            $this->checkConstraints,
        );
    }

    /**
     * With partition relation.
     *
     * @param ?TablePartitionRelation $partitionRelation
     * @return self
     */
    public function withPartitionRelation(?TablePartitionRelation $partitionRelation): self
    {
        return new self(
            $this->columns,
            $this->columnTypes,
            $this->primaryKeys,
            $this->notNullColumns,
            $this->uniqueConstraints,
            $this->typedColumns,
            $this->columnDefaults,
            $this->identityStrategies,
            $this->generatedExpressions,
            $this->foreignKeys,
            $this->partitioning,
            $this->partitionKey,
            $partitionRelation,
            $this->partialUniqueIndexes,
            $this->checkConstraints,
        );
    }

    /**
     * With partial unique index.
     *
     * @param PartialUniqueIndex $index
     * @return self
     */
    public function withPartialUniqueIndex(PartialUniqueIndex $index): self
    {
        $indexes = $this->partialUniqueIndexes;
        $indexes[$index->name] = $index;

        return new self(
            $this->columns,
            $this->columnTypes,
            $this->primaryKeys,
            $this->notNullColumns,
            $this->uniqueConstraints,
            $this->typedColumns,
            $this->columnDefaults,
            $this->identityStrategies,
            $this->generatedExpressions,
            $this->foreignKeys,
            $this->partitioning,
            $this->partitionKey,
            $this->partitionRelation,
            $indexes,
            $this->checkConstraints,
        );
    }
    /**
     * With check constraints.
     *
     * @param list<CheckConstraint> $checkConstraints The CHECK constraints, in declaration order
     * @return self
     */
    public function withCheckConstraints(array $checkConstraints): self
    {
        return new self(
            $this->columns,
            $this->columnTypes,
            $this->primaryKeys,
            $this->notNullColumns,
            $this->uniqueConstraints,
            $this->typedColumns,
            $this->columnDefaults,
            $this->identityStrategies,
            $this->generatedExpressions,
            $this->foreignKeys,
            $this->partitioning,
            $this->partitionKey,
            $this->partitionRelation,
            $this->partialUniqueIndexes,
            $checkConstraints,
        );
    }
}
