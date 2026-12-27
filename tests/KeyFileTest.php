<?php

declare(strict_types=1);

namespace Tests;

use App\Install\KeyFile;
use PHPUnit\Framework\TestCase;

final class KeyFileTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mvc-key-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o775, true);
        $this->path = $this->directory . '/install.key';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @rmdir($this->directory);
    }

    public function testReadsAndMatchesKey(): void
    {
        file_put_contents($this->path, "abc123\n");
        $keyFile = new KeyFile($this->path);

        self::assertTrue($keyFile->exists());
        self::assertSame('abc123', $keyFile->read());
        self::assertTrue($keyFile->matches(' abc123 '));
        self::assertFalse($keyFile->matches('wrong'));
        self::assertFalse($keyFile->matches(''));
    }

    public function testMissingKeyNeverMatches(): void
    {
        $keyFile = new KeyFile($this->path);

        self::assertFalse($keyFile->exists());
        self::assertSame('', $keyFile->read());
        self::assertFalse($keyFile->matches(''));
    }
}
