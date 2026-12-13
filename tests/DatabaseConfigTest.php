<?php

declare(strict_types=1);

namespace Tests;

use App\Install\DatabaseConfig;
use App\Install\InstallException;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testMysqlConfiguration(): void
    {
        $config = DatabaseConfig::fromArray([
            'driver' => 'mysql',
            'host' => 'db.example.com',
            'port' => '3307',
            'database' => 'blog',
            'username' => 'user',
            'password' => 'secret',
        ]);

        self::assertSame('mysql', $config->driver);
        self::assertSame(3307, (int) $config->overrides()['port']);
        self::assertSame('db.example.com', $config->overrides()['host']);
        self::assertSame('MySQL db.example.com:3307 / blog', $config->label());
    }

    public function testSqliteConfigurationIgnoresMysqlFields(): void
    {
        $config = DatabaseConfig::fromArray([
            'driver' => 'sqlite',
            'database' => '/storage/database.sqlite',
            'host' => 'ignored',
            'username' => 'ignored',
        ]);

        self::assertSame(
            ['driver' => 'sqlite', 'database' => '/storage/database.sqlite'],
            $config->overrides(),
        );
    }

    public function testUnsupportedDriverIsRejected(): void
    {
        $this->expectException(InstallException::class);

        DatabaseConfig::fromArray(['driver' => 'pgsql', 'database' => 'blog']);
    }

    public function testEmptyDatabaseIsRejected(): void
    {
        $this->expectException(InstallException::class);

        DatabaseConfig::fromArray(['driver' => 'mysql', 'database' => '']);
    }

    public function testInvalidPortIsRejected(): void
    {
        $this->expectException(InstallException::class);

        DatabaseConfig::fromArray([
            'driver' => 'mysql',
            'host' => 'localhost',
            'port' => '70000',
            'database' => 'blog',
            'username' => 'user',
        ]);
    }
}
