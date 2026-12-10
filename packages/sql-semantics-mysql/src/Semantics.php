<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql;

use InvalidArgumentException;
use SqlParser\Lexer\SourceException;
use SqlParser\Parser\SqlParser;
use SqlSemantics\AnalysisContext as Context;
use SqlSemantics\Analyzer;
use SqlSemantics\Contract\Mode as ModeContract;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\AnalysisException;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Contract\SemanticException;
use SqlSemantics\Platform\MySql\Contract\Splitter;

/**
 * Analyzes MySQL SQL into CST-anchored read-only semantic operations.
 *
 * @visibility public
 * @example Resolving a query against a declared table
 *     $semantics = new \SqlSemantics\Platform\MySql\Semantics();
 *     $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
 *     $query = $semantics->analyze('SELECT name FROM users WHERE id = 1', [$users]);
 *     $query->field('name')->sourceColumn->name // => 'name'
 * @example Preserving the exact SQL text through the lossless CST
 *     $semantics = new \SqlSemantics\Platform\MySql\Semantics();
 *     $semantics->analyze('select   1')->toString() // => 'select   1'
 * @example Splitting a script into statements
 *     $semantics = new \SqlSemantics\Platform\MySql\Semantics();
 *     $semantics->split("SELECT 1; SELECT ';'") // => ['SELECT 1;', " SELECT ';'"]
 */
final class Semantics implements Analyzer
{
    private readonly Platform $platform;

    private readonly LanguageProfile $profile;

    private readonly SqlParser $parser;

    private readonly ?SearchPath $searchPath;

    /**
     * Fixes the MySQL grammar release, session mode, parameter style and current database.
     *
     * @throws InvalidArgumentException When the release or mode does not belong to MySQL
     */
    public function __construct(
        ?string $grammarVersion = null,
        ?ModeContract $mode = null,
        ParameterStyle $parameters = ParameterStyle::Native,
        ?SearchPath $searchPath = null,
    ) {
        $this->platform = Platform::shared();
        $this->profile = $this->platform->profile($grammarVersion, $mode, $parameters);
        $this->parser = $this->platform->parser($this->profile);
        $this->searchPath = $searchPath;
    }

    /**
     * Answers the fixed language profile.
     */
    public function profile(): LanguageProfile
    {
        return $this->profile;
    }

    /**
     * Prepares an immutable declaration context or validates a supplied context.
     *
     * @param list<TableDeclaration|Operation>|Context|null $declarations
     * @throws InvalidArgumentException When a context or operation belongs to another profile
     */
    public function context(array|Context|null $declarations = null, bool $complete = true): AnalysisContext
    {
        if ($declarations instanceof Context) {
            if (!$declarations instanceof AnalysisContext || !$this->profile->compatibleWith($declarations->profile)) {
                throw new InvalidArgumentException('The context must match the selected MySQL language profile.');
            }

            return $declarations;
        }
        $tables = [];
        foreach ($declarations ?? [] as $declaration) {
            if ($declaration instanceof Operation) {
                if (!$this->profile->compatibleWith($declaration->profile())) {
                    throw new InvalidArgumentException('A declaring operation must belong to the selected MySQL language profile.');
                }
                array_push($tables, ...$declaration->declarations());
            } else {
                $tables[] = $declaration;
            }
        }

        return $this->platform->context($this->profile, $this->searchPath, $tables, $declarations !== null && $complete);
    }

    /**
     * Returns a new context obtained by applying an operation's DDL `schemaEffects` to `$context`.
     */
    public function apply(Operation $operation, AnalysisContext $context): AnalysisContext
    {
        $verified = $this->context($context);
        $catalog = $verified->catalog;
        foreach ($operation->overlay->schemaEffects as $effect) {
            $catalog = $catalog->apply($effect);
        }

        return new AnalysisContext($verified->profile, $catalog);
    }

    /**
     * Analyzes SQL and throws SemanticException when binding reports error diagnostics.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     * @throws AnalysisException When the parser rejects the SQL
     * @throws SemanticException When binding reports one or more semantic error diagnostics
     */
    public function analyze(string $sql, array|Context|null $context = null): Operation
    {
        $operation = $this->inspect($sql, $context);
        $errors = [];
        foreach ($operation->overlay->diagnostics as $diag) {
            if ($diag->severity === DiagnosticSeverity::Error) {
                $errors[] = $diag;
            }
        }
        if ($errors !== []) {
            throw new SemanticException($errors);
        }

        return $operation;
    }

    /**
     * Analyzes SQL into an Operation without throwing on semantic diagnostics.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     * @throws AnalysisException When the parser rejects the SQL
     */
    public function inspect(string $sql, array|Context|null $context = null): Operation
    {
        $analysisContext = $this->context($context);
        try {
            $tree = $this->parser->parse($sql);
        } catch (SourceException $error) {
            throw new AnalysisException($error->getMessage(), 0, $error);
        }

        return new Operation($analysisContext, $tree, $this->platform->analyzeTree($tree, $analysisContext));
    }

    /**
     * Analyzes each statement of a script against the same explicit declaration context.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     * @return list<Operation>
     * @throws AnalysisException When a statement cannot be parsed
     * @throws SemanticException When a statement has a semantic error
     */
    public function analyzeAll(string $sql, array|Context|null $context = null): array
    {
        $analysisContext = $this->context($context);
        $operations = [];
        foreach ($this->split($sql) as $statement) {
            $operations[] = $this->analyze($statement, $analysisContext);
        }

        return $operations;
    }

    /**
     * Splits a MySQL script into individual statement texts.
     *
     * @return list<string>
     * @throws AnalysisException When a statement cannot be parsed
     */
    public function split(string $sql): array
    {
        try {
            return (new Splitter($this->parser))->split($sql);
        } catch (SourceException $error) {
            throw new AnalysisException($error->getMessage(), 0, $error);
        }
    }
}
