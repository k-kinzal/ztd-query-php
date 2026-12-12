<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\LoadData;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFile;

#[CoversClass(InputFile::class)]
final class InputFileTest extends TestCase
{
    public function testRead(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(16, fwrite($stream, "1,hello\n2,world\n"));
        $path = stream_get_meta_data($stream)['uri'] ?? null;
        self::assertIsString($path);

        self::assertSame("1,hello\n2,world\n", (new InputFile())->read($path, 'LOAD DATA'));
    }

    public function testReadRejectsMissingFile(): void
    {
        $this->expectException(UnsupportedSqlException::class);

        (new InputFile())->read(sys_get_temp_dir() . '/ztd-missing-load-input.csv', 'LOAD DATA');
    }

    public function testReadRejectsEmptyPath(): void
    {
        $this->expectException(UnsupportedSqlException::class);

        (new InputFile())->read('', 'LOAD DATA');
    }
}
