<?php

declare(strict_types=1);

namespace Fuzz\Target;

use Error;
use Faker\Factory;
use Faker\Generator;
use SqlFaker\Generation\Choice\BytePlanCompiler;
use SqlFaker\Generation\Choice\PlanBuilder;
use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Plan\ProductionPattern;
use SqlFaker\MySql\Grammar\MySqlGrammar;
use SqlFaker\MySql\MySqlProvider;
use SqlFixture\Provider\FixtureGenerator;
use SqlFixture\Provider\PlatformFactory;
use SqlFixture\Schema\Exception\InvalidSqlException;
use SqlFixture\Schema\SchemaParserInterface;
use SqlSemantics\Platform\MySql\Contract\SemanticException;

/**
 * Mutates SQL structure and lexical choices, then checks schema acceptance and the generated row contract.
 */
final class CreateTableTarget
{
    private readonly Generator $faker;
    private readonly MySqlProvider $sqlProvider;
    private readonly PlanBuilder $planner;
    private readonly SchemaParserInterface $parser;

    /**
     * @var GenerationPlan<bool>
     */
    private readonly GenerationPlan $constraints;

    /**
     * Bounds grammar expansion while keeping raw input choices available to the planner.
     */
    public function __construct(private readonly string $grammarVersion, int $maxExpansions = 128)
    {
        $this->faker = Factory::create();
        $this->sqlProvider = new MySqlProvider($this->faker, $grammarVersion);
        $this->planner = $this->sqlProvider->planner();
        $this->parser = PlatformFactory::createSchemaParser(PlatformFactory::DRIVER_MYSQL, $grammarVersion);
        $this->constraints = GenerationPlan::constrained('create_table_stmt', self::columnListPatterns($grammarVersion))
            ->requiringNonEmpty()
            ->withExpansionBudget($maxExpansions);
    }

    /**
     * Directs the walk to a column list holding at least one column, as the server requires of a table.
     *
     * MySQL 8.0 and later write CREATE TABLE under create_table_stmt; MySQL 5.6 and 5.7
     * write it under the shared create rule, whose column list lies under create2.
     *
     * @return array<string, non-empty-list<ProductionPattern>>
     */
    public static function columnListPatterns(string $grammarVersion): array
    {
        if (isset(MySqlGrammar::load($grammarVersion)->ruleMap['create_table_stmt'])) {
            return [
                'create_table_stmt' => [ProductionPattern::containing('table_element_list')],
                'table_element' => [ProductionPattern::containing('column_def')],
            ];
        }

        return [
            'create2' => [ProductionPattern::containing('create2a')],
            'create2a' => [ProductionPattern::containing('create_field_list')],
            'field_list_item' => [ProductionPattern::containing('column_def')],
        ];
    }

    /**
     * Accepted schemas must generate exactly their writable columns, including explicit overrides.
     *
     * A statement rejected for a semantic diagnostic, such as a column defined twice, is one the
     * server refuses too, and is not a finding. A statement the grammar of the release cannot read is.
     *
     * @throws Error When generated fixture columns differ from the parsed schema
     * @throws InvalidSqlException When the grammar of the release cannot read the statement
     */
    public function __invoke(string $input): void
    {
        $plan = (new BytePlanCompiler())->compile($input, $this->planner, $this->constraints);
        $sql = $this->sqlProvider->generate($plan);
        try {
            $schema = $this->parser->parse($sql);
        } catch (InvalidSqlException $e) {
            if ($e->getPrevious() instanceof SemanticException) {
                return;
            }
            throw $e;
        }
        $this->faker->seed(crc32(str_pad($input, 4, "\0")));
        $generator = new FixtureGenerator($this->faker);
        $row = $generator->generate($schema);
        $writable = array_filter($schema->columns, static fn ($column): bool => !$column->autoIncrement && !$column->generated);
        if (array_keys($row) !== array_keys($writable)) {
            throw new Error("Writable column mismatch; grammar={$this->grammarVersion}; input=" . bin2hex($input) . "\nSQL: " . $sql);
        }
        $overridden = $generator->generate($schema, $row);
        if ($overridden !== $row) {
            throw new Error('Override preservation mismatch; input=' . bin2hex($input) . "\nSQL: " . $sql);
        }
    }
}
