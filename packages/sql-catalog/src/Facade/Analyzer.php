<?php

declare(strict_types=1);

namespace SqlCatalog\Facade;

use RuntimeException;
use SqlCatalog\Core\Analysis\EntryFactory;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Sink\SinkModels;
use SqlCatalog\Core\Analysis\SourceReader;
use SqlCatalog\Core\Catalog\AnalysisProblem;
use SqlCatalog\Core\Catalog\Catalog;
use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Extension;
use SqlCatalog\Core\Extension\ExtensionRegistry;
use SqlCatalog\Core\Php\ParsedFile;
use SqlCatalog\Core\Php\ProgramIndexBuilder;
use SqlCatalog\Core\Php\SourceParser;
use SqlCatalog\Core\Php\SyntaxException;
use SqlCatalog\Core\Source;
use SqlCatalog\Core\Source\SourceFile;
use SqlCatalog\Core\Source\SourceScanner;

/**
 * Reads PHP source and reports the SQL statements it can issue.
 *
 * The whole source tree is indexed before any of it is walked, so a statement
 * assembled from a constant, an enum or a method in another file still resolves.
 *
 * @visibility public
 * @example Cataloguing a query written inline
 *     $catalog = (new \SqlCatalog\Facade\Analyzer())->analyzeSource([
 *         'users.php' => '<?php function all(PDO $db) { return $db->query("SELECT id FROM users"); }',
 *     ]);
 *     $catalog->entries()[0]->sql() // => 'SELECT id FROM users'
 *     $catalog->entries()[0]->tables // => ['users']
 *
 * @example Reporting a value spliced into the statement text
 *     $catalog = (new \SqlCatalog\Facade\Analyzer())->analyzeSource([
 *         'unsafe.php' => '<?php function find(PDO $db) { return $db->query("SELECT * FROM users WHERE id = " . $_GET["id"]); }',
 *     ]);
 *     $catalog->entries()[0]->sql() // => 'SELECT * FROM users WHERE id = {$}'
 *     $catalog->entries()[0]->severity()->value // => 'high'
 */
final class Analyzer
{
    private Registry $functionModels;

    private ExtensionRegistry $extensions;

    private SourceParser $parser;

    private ProgramIndexBuilder $indexes;

    private EntryFactory $entries;

    /**
     * @param ExtensionRegistry|null $extensions The extensions available to the run, or null for the built-in ones
     * @param Registry|null $functionModels The function interpretations, or null for the built-in models
     */
    public function __construct(?ExtensionRegistry $extensions = null, ?Registry $functionModels = null)
    {
        $this->functionModels = $functionModels ?? Registry::withBuiltins();
        $this->extensions = $extensions ?? Builtins::extensions();
        $this->parser = new SourceParser();
        $this->indexes = new ProgramIndexBuilder();
        $this->entries = new EntryFactory();
    }

    /**
     * An independent analyzer with the function registrations from catalog settings.
     *
     * @throws RuntimeException When a configured function model cannot be resolved
     */
    public function withConfiguration(Configuration $configuration): self
    {
        $models = $configuration->apply($this->functionModels);

        return new self($this->extensions, $models);
    }

    /**
     * The extensions this analyzer can be asked for.
     */
    public function extensions(): ExtensionRegistry
    {
        return $this->extensions;
    }

    /**
     * The statements the files under the given paths can issue.
     *
     * @param list<string> $paths Files and directories to read
     * @param string $root The directory reported paths are relative to
     * @param list<string> $excluded Patterns, matched against reported paths, to leave out
     * @throws Source\SourceScanException When one of the paths cannot be read
     * @throws Extension\UnknownExtensionException When the options name an extension that is not registered
     */
    public function analyzePaths(
        array $paths,
        ?AnalysisOptions $options = null,
        string $root = '.',
        array $excluded = [],
    ): Catalog {
        $sources = [];
        foreach ((new SourceScanner($root, $excluded))->scan($paths) as $file) {
            $sources[$file->path] = $file->code;
        }

        return $this->analyzeSource($sources, $options);
    }

    /**
     * The statements the given sources can issue.
     *
     * @param array<string, string> $sources Source text, keyed by the path the catalog reports
     * @throws Extension\UnknownExtensionException When the options name an extension that is not registered
     */
    public function analyzeSource(array $sources, ?AnalysisOptions $options = null): Catalog
    {
        $options ??= new AnalysisOptions();
        $files = [];
        $readable = [];
        $problems = [];
        foreach ($sources as $path => $code) {
            $parsed = $this->parse(new SourceFile($path, $code));
            if ($parsed instanceof ParsedFile) {
                $files[] = $parsed;
                $readable[$path] = $code;
                continue;
            }
            $problems[] = $parsed;
        }

        return new Catalog($this->entriesOf($files, $readable, $options), $problems, $sources);
    }

    /**
     * The file parsed, or the problem that stopped it from being parsed.
     */
    public function parse(SourceFile $file): ParsedFile|AnalysisProblem
    {
        try {
            return $this->parser->parse($file->path, $file->code);
        } catch (SyntaxException $exception) {
            return new AnalysisProblem($file->path, $exception->getMessage());
        }
    }

    /**
     * The catalog entries of a parsed source tree.
     *
     * @param list<ParsedFile> $files
     * @param array<string, string> $sources The text of the same files, keyed by path
     * @return list<CatalogEntry>
     * @throws Extension\UnknownExtensionException When the options name an extension that is not registered
     */
    public function entriesOf(array $files, array $sources, AnalysisOptions $options): array
    {
        $reader = new SourceReader(
            new SinkModels($this->extensions->sinksOf($options->extensions)),
            $this->extensions->modelProvidersOf($options->extensions),
            $this->extensions->globalsOf($options->extensions),
            $options->budget(),
            $this->functionModels,
            $options->dialect,
            $this->indexes->build($files),
        );

        return $this->sortRecords($this->entries->build($reader->analyze($sources)));
    }

    /**
     * The entries in the order a report lists them.
     *
     * @param list<CatalogEntry> $entries
     * @return list<CatalogEntry>
     */
    public function sortRecords(array $entries): array
    {
        return (new Catalog($entries))->sorted()->entries();
    }
}
