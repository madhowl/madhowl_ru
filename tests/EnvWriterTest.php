<?php

declare(strict_types=1);

namespace Tests;

use App\Install\EnvWriter;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

final class EnvWriterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mvc-env-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    public function testValuesAreWrittenAndReadBack(): void
    {
        $path = $this->directory . '/.env';
        $writer = new EnvWriter();
        $writer->write($path, [
            'APP_URL' => 'https://example.com',
            'SITE_NAME' => 'Блог «Тест»',
            'DB_PASSWORD' => 'p@$$ "word" \\ slash',
            'EMPTY' => '',
        ]);

        $values = Dotenv::createArrayBacked($this->directory)->load();

        self::assertSame('https://example.com', $values['APP_URL']);
        self::assertSame('Блог «Тест»', $values['SITE_NAME']);
        self::assertSame('p@$$ "word" \\ slash', $values['DB_PASSWORD']);
        self::assertSame('', $values['EMPTY']);
        self::assertSame(0o600, fileperms($path) & 0o777);
    }

    public function testExistingEnvIsBackedUp(): void
    {
        $path = $this->directory . '/.env';
        file_put_contents($path, "OLD=1\n");

        (new EnvWriter())->write($path, ['NEW' => '2']);

        $backups = glob($this->directory . '/.env.backup-*') ?: [];

        self::assertCount(1, $backups);
        self::assertSame("OLD=1\n", file_get_contents($backups[0]));
        self::assertStringContainsString('NEW=2', (string) file_get_contents($path));
    }

    public function testControlCharactersAreRejected(): void
    {
        $this->expectExceptionMessage('переводы строк');

        (new EnvWriter())->write($this->directory . '/.env', ['BAD' => "line\nbreak"]);
    }
}
