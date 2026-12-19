<?php

declare(strict_types=1);

namespace Tests;

use App\Services\MySqlDumpService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MySqlDumpServiceTest extends TestCase
{
    public function testFormatLiteralEscapesValuesForMysql(): void
    {
        self::assertSame('NULL', MySqlDumpService::formatLiteral(null));
        self::assertSame('1', MySqlDumpService::formatLiteral(true));
        self::assertSame('0', MySqlDumpService::formatLiteral(false));
        self::assertSame('42', MySqlDumpService::formatLiteral(42));
        self::assertSame('-7', MySqlDumpService::formatLiteral(-7));
        self::assertSame('1.5', MySqlDumpService::formatLiteral(1.5));
        self::assertSame("'Привет'", MySqlDumpService::formatLiteral('Привет'));
        self::assertSame("'O\\'Reilly'", MySqlDumpService::formatLiteral("O'Reilly"));
        self::assertSame("'a\\\\b'", MySqlDumpService::formatLiteral('a\\b'));
        self::assertSame("'line1\\nline2\\r\\n'", MySqlDumpService::formatLiteral("line1\nline2\r\n"));
        self::assertSame("'a\\0b\\Zc'", MySqlDumpService::formatLiteral("a\0b\x1ac"));
        self::assertSame("''", MySqlDumpService::formatLiteral(''));
    }

    public function testQuoteIdentifierDoublesBackticks(): void
    {
        self::assertSame('`articles`', MySqlDumpService::quoteIdentifier('articles'));
        self::assertSame('`weird``name`', MySqlDumpService::quoteIdentifier('weird`name'));
    }

    public function testFormatLiteralRejectsUnsupportedValues(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MySqlDumpService::formatLiteral(['array']);
    }
}
