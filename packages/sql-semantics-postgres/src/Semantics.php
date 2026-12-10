<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql;

use function array_push;

use InvalidArgumentException;
use SqlParser\Lexer\SourceException;
use SqlParser\Parser\SqlParser;
use SqlSemantics\AnalysisContext as Context;
use SqlSemantics\Analyzer;
use SqlSemantics\Contract\Mode;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisException;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Contract\SearchPath;
use SqlSemantics\Platform\PostgreSql\Contract\SemanticException;
use SqlSemantics\Platform\PostgreSql\Contract\Splitter;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer as LoweringAnalyzer;

/**
 * Analyzes PostgreSQL SQL into read-only CST-anchored semantic operations.
 *
 * Each operation preserves the lossless CST (`toString()` returns the exact
 * input SQL) alongside a semantic `Overlay` holding resolved tables, columns,
 * result shape, write targets, parameters, schema effects, and diagnostics.
 *
 * @visibility public
 * @example Resolving a query against the declaration it depends on
 *     $semantics = new \SqlSemantics\Platform\PostgreSql\Semantics();
 *     $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)');
 *     $query = $semantics->analyze('SELECT name FROM users WHERE id = $1', [$users]);
 *     $query->field('name')?->sourceColumn?->name // => 'name'
 * @example Preserving exact source SQL via the lossless CST
 *     $semantics = new \SqlSemantics\Platform\PostgreSql\Semantics();
 *     $semantics->analyze('select   1')->toString() // => 'select   1'
 * @example Finding the statements of a script
 *     $semantics = new \SqlSemantics\Platform\PostgreSql\Semantics();
 *     $semantics->split("SELECT 1; SELECT ';'") // => ['SELECT 1;', " SELECT ';'"]
 */
final class Semantics implements Analyzer
{
    private readonly Platform $platform;

    private readonly LanguageProfile $profile;

    private readonly SqlParser $parser;

    /**
     * @var list<string>|null
     */
    private readonly ?array $searchPath;

    /**
     * Fixes the PostgreSQL language profile: grammar release, session mode (none), parameter style, and search path.
     *
     * @param string|null $grammarVersion A release tag shipped by this package (e.g. `pg-17.2`), or null for the default
     * @param Mode|null $mode Always null for PostgreSQL
     * @param ParameterStyle $parameters Parameter marker style
     * @param SearchPath|null $searchPath Schema search path, or null for `public`
     *
     * @throws InvalidArgumentException When the release, mode, or search path is invalid for PostgreSQL
     */
    public function __construct(?string $grammarVersion = null, ?Mode $mode = null, ParameterStyle $parameters = ParameterStyle::Native, ?SearchPath $searchPath = null)
    {
        $this->platform = Platform::shared();
        $this->profile = $this->platform->profile($grammarVersion, $mode, $parameters);
        $this->parser = $this->platform->parser($this->profile);
        $this->searchPath = $searchPath?->schemas;
        $this->platform->context($this->profile, $this->searchPath, [], false);
    }

    /**
     * Returns the fixed PostgreSQL language profile.
     */
    public function profile(): LanguageProfile
    {
        return $this->profile;
    }

    /**
     * Prepares an immutable declaration context or verifies a supplied context.
     *
     * @param list<TableDeclaration|Operation>|Context|null $declarations Declaration list, prepared context, or null for open context
     * @param bool $complete Whether a supplied list enumerates every existing relation
     *
     * @throws InvalidArgumentException When a context or operation belongs to another dialect or profile
     */
    public function context(array|Context|null $declarations = null, bool $complete = true): AnalysisContext
    {
        if ($declarations instanceof Context) {
            if (!$declarations instanceof AnalysisContext) {
                throw new InvalidArgumentException('The context must belong to the selected database.');
            }
            if (!$this->profile->compatibleWith($declarations->profile)) {
                throw new InvalidArgumentException('The context must match the selected language profile.');
            }

            return $declarations;
        }
        $tables = [];
        foreach ($declarations ?? [] as $declaration) {
            if ($declaration instanceof Operation) {
                if (!$this->profile->compatibleWith($declaration->profile())) {
                    throw new InvalidArgumentException('A declaring operation must belong to the selected language profile.');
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
     * Analyzes SQL and returns a checked operation, throwing `SemanticException` on semantic errors.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     *
     * @throws AnalysisException When the grammar rejects the SQL
     * @throws SemanticException When the overlay contains semantic errors
     * @throws InvalidArgumentException When the context belongs to another dialect or profile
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
     * Parses SQL and derives its semantic `Overlay`, retaining any diagnostics instead of throwing.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     *
     * @throws AnalysisException When the grammar rejects the SQL
     * @throws InvalidArgumentException When the context belongs to another dialect or profile
     */
    public function inspect(string $sql, array|Context|null $context = null): Operation
    {
        $declarations = $this->context($context);
        try {
            $tree = $this->parser->parse($sql);
        } catch (SourceException $error) {
            throw new AnalysisException($error->getMessage(), 0, $error);
        }
        $overlay = LoweringAnalyzer::analyze($tree, $sql, $declarations->catalog, $this->platform->productions($this->profile));

        return new Operation($declarations, $tree, $overlay);
    }

    /**
     * Analyzes each statement of a script against the same explicit declaration context.
     *
     * @param list<TableDeclaration|Operation>|Context|null $context
     * @return list<Operation>
     *
     * @throws AnalysisException When a statement is outside the selected grammar
     * @throws SemanticException When a statement has a semantic error
     */
    public function analyzeAll(string $sql, array|Context|null $context = null): array
    {
        $declarations = $this->context($context);
        $operations = [];
        foreach ($this->split($sql) as $statement) {
            $operations[] = $this->analyze($statement, $declarations);
        }

        return $operations;
    }

    /**
     * Splits a SQL script into individual statements using the PostgreSQL grammar.
     *
     * @return list<string>
     *
     * @throws AnalysisException When a statement is outside the selected grammar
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
