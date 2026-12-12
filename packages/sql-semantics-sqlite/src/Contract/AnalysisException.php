<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Contract;

use RuntimeException;
use SqlSemantics\AnalysisException as CoreAnalysisException;

/**
 * Raised when SQLite SQL cannot be parsed or analyzed under the fixed profile.
 *
 * @visibility public
 * @example Constructing an analysis exception
 *     (new \SqlSemantics\Platform\Sqlite\Contract\AnalysisException('syntax error'))->getMessage() // => 'syntax error'
 */
class AnalysisException extends RuntimeException implements CoreAnalysisException
{
}
