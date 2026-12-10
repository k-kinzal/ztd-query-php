<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql;

use InvalidArgumentException;
use SqlParser\Lexer\ParameterSyntax;
use SqlParser\MySql\MySqlParser;
use SqlParser\MySql\SqlMode;
use SqlParser\Parser\Node;
use SqlParser\Parser\SqlParser;
use SqlParser\Resource\VersionRegistry;
use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Productions;

/**
 * Wires MySQL grammar releases, parsers, contexts and CST overlay lowering.
 *
 * @visibility SqlSemantics
 */
final class Platform
{
    private static ?self $shared = null;

    /**
     * @var array<string, SqlParser>
     */
    private array $parsers = [];

    /**
     * Shares the parser cache within this database package.
     */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * Fixes the profile of a shipped MySQL release under an explicit session mode.
     *
     * @throws InvalidArgumentException When the release is unknown, mode is foreign, or pinned digests mismatch
     */
    public function profile(?string $version, ?\SqlSemantics\Contract\Mode $mode, ParameterStyle $parameters): LanguageProfile
    {
        if ($mode !== null && !$mode instanceof Mode) {
            throw new InvalidArgumentException('MySQL reads SQL under a MySQL session mode; ' . $mode::class . ' given.');
        }
        $registry = new VersionRegistry();
        $name = $version ?? $registry->resolve('mysql')->name;
        $release = GrammarRelease::tryFrom(str_starts_with($name, 'mysql-') ? $name : 'mysql-' . $name);
        if ($release === null || !in_array($release->value, $registry->names('mysql'), true)) {
            throw new InvalidArgumentException('No semantic profile exists for the selected grammar release.');
        }
        $artifact = $registry->resolve('mysql', $release->value);
        if (hash_file('sha256', $artifact->tablePath) !== $release->grammarDigest() || hash_file('sha256', $artifact->keywordPath) !== $release->keywordDigest()) {
            throw new InvalidArgumentException('The installed grammar artifacts do not match the fixed semantic profile.');
        }

        return new LanguageProfile($release, new LexicalSettings($mode === null ? '' : $mode->toString()), $parameters);
    }

    /**
     * Answers the parser for a profile, cached once per profile.
     */
    public function parser(LanguageProfile $profile): SqlParser
    {
        $lexical = $profile->lexical;
        $mode = new SqlMode($lexical->ansiQuotes, $lexical->pipesAsConcat, $lexical->highNotPrecedence, $lexical->noBackslashEscapes, $lexical->ignoreSpace);
        $key = $profile->grammar->value . '|' . $lexical->toString() . '|' . $profile->parameters->value;

        return $this->parsers[$key] ??= new MySqlParser(
            $profile->grammar->value,
            $mode,
            new VersionRegistry(),
            $profile->parameters === ParameterStyle::Named ? ParameterSyntax::Named : ParameterSyntax::Native,
        );
    }

    /**
     * Loads the shipped grammar productions for a release.
     */
    public function productions(LanguageProfile $profile): Productions
    {
        return Productions::load(dirname(__DIR__) . '/resources/productions/' . $profile->grammar->value . '.php');
    }

    /**
     * Builds an immutable MySQL analysis context.
     *
     * @param list<TableDeclaration> $tables
     */
    public function context(LanguageProfile $profile, ?SearchPath $searchPath, array $tables, bool $complete): AnalysisContext
    {
        $resolved = $searchPath ?? SearchPath::default();
        $catalog = new Catalog($tables, $resolved->schemas, false, $complete, $resolved->schemas[0]);

        return new AnalysisContext($profile, $catalog);
    }

    /**
     * Analyzes a parsed MySQL CST into a semantic overlay under the given context.
     */
    public function analyzeTree(Node $tree, AnalysisContext $context): Overlay
    {
        return (new Analyzer($context->catalog))->analyze($tree);
    }
}
