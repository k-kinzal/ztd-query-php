# Deriver

[![Packagist Downloads](https://img.shields.io/packagist/dt/k-kinzal/deriver.svg?label=Packagist)](https://packagist.org/packages/k-kinzal/deriver)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docs](https://img.shields.io/badge/docs-deriver-0969da?logo=php&logoColor=white)](https://k-kinzal.github.io/ztd-query-php/k-kinzal/deriver/)
[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/k-kinzal/ztd-query-php)

Deriver finds candidate values of PHP expressions without executing application code. Results retain unresolved inputs and the evidence behind each candidate.

Deriver starts at an observation and follows the dependencies that can contribute to it. Your application can supply source and entry facts, model framework calls and state, and decide when the search has enough evidence. For example, a catalog can keep a known SQL prefix and mark an unknown helper. A call graph can ask for all modeled implementations of the same call. A cache audit can ask for a single field of a returned array.

Candidates describe value alternatives without proving that their control-flow conditions hold. For example, `return false ? 1 : 2` yields both `1` and `2`. Conditions and loop counts are not evaluated merely to select candidates. Applications can supply evaluators or evaluate and filter the returned candidates themselves. See [candidate dependencies](docs/queries.md#candidate-dependencies).

## Requirements

- PHP 8.1+

## Getting Started

```console
$ composer require --dev k-kinzal/deriver
$ vendor/bin/deliver --help
Description:
  Derive candidate values from PHP source without executing it.

Usage:
  deliver [options] [--] <query>

Arguments:
  query                          Selector, for example App\answer#return.

Options:
  -c, --config=CONFIG            Load a YAML configuration file.
      --path=PATH                Search root; repeat for multiple directories. Defaults to the current directory. (multiple values allowed)
      --include=INCLUDE          Root-relative include wildcard; repeat to combine patterns. Defaults to **/*.php. (multiple values allowed)
      --exclude=EXCLUDE          Root-relative exclude wildcard; exclusions win. (multiple values allowed)
      --php-version=PHP-VERSION  Target PHP major.minor version; defaults to the library setting.
      --coverage=COVERAGE        Search for value witnesses or retain all reachable origins within the budget. [default: "witnesses"]
      --format=FORMAT            Report format: text or json. Defaults to text.
  -h, --help                     Display help for the given command. When no command is given display help for the deliver command
  -q, --quiet                    Do not output any message
  -V, --version                  Display this application version
      --ansi|--no-ansi           Force (or disable --no-ansi) ANSI output
  -n, --no-interaction           Do not ask any interactive question
  -v|vv|vvv, --verbose           Increase the verbosity of messages: 1 for normal output, 2 for more verbose output and 3 for debug
```

See the [command line](docs/cli.md), [configuration](docs/configuration.md), [queries](docs/queries.md), and [reports](docs/reports.md).

## PHP API

Prepare a program once and reuse it for multiple observations. The same request can use different stopping conditions.

```php
use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Search\Coverage;
use Deriver\Deriver\Evaluator\Search\Exploration;

$program = Deriver::prepare(['src/Answer.php']);
$values = $program->derive('App\answer#return');
$origins = $program->derive('App\answer#return', new Exploration(Coverage::Origins));
```

- [Build an analysis profile](docs/profiles.md) to observe several inputs together, bind a framework call, supply entry facts or describe a state change.
- [Choose what to explore](docs/search.md) to stop at a dependency or after an alternative, inspect the remaining work and filter the results.
- [Define an evaluator](docs/evaluators.md) to replace an operation or refine branches using only the inputs you need.

## PHP manual coverage

The manual inventory tracks which PHP syntax and function entries have linked specifications. Its revision is independent of the PHP version you select for analysis. You can [verify the pinned excerpts offline](https://github.com/k-kinzal/ztd-query-php/blob/main/packages/deriver/requirements/manual/README.md) in a source checkout.

## License

Deriver is available under the [MIT License](LICENSE). The PHP Documentation Group licenses the PHP Manual excerpts in the source repository under [CC BY 3.0 or later](https://www.php.net/manual/en/copyright.php).
