<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Logger;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LoggerTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-logger-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:15:00 UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->removeDirectory($this->basePath);
    }

    public function testWritesDailyLogAndRedactsSecrets(): void
    {
        $previousPassword = $_ENV['DB_PASSWORD'] ?? null;
        $_ENV['DB_PASSWORD'] = 'db-super-secret';

        try {
            $logger = new Logger($this->basePath, null, 14);

            self::assertSame($this->basePath . '/storage/logs', $logger->directory());
            self::assertSame(14, $logger->retentionDays());

            $exception = new RuntimeException(
                'Сбой подключения password=admin-pass Authorization: Bearer abc123 '
                . 'https://user:pass@example.com/path?token=query-token db-super-secret',
            );

            self::assertTrue($logger->exception($exception, 'Не удалось выполнить операцию'));
            self::assertTrue($logger->warning('Повтор ошибки token=second-token', [
                'password' => 'context-password',
                'api_token' => 'context-token',
                'url' => 'https://user:pass@example.com/?secret=shown',
                'nested' => ['private_key' => 'key-value'],
                'safe' => 'видимое значение',
            ]));

            $path = $this->basePath . '/storage/logs/app-2026-12-21.log';
            self::assertFileExists($path);
            $raw = (string) file_get_contents($path);
            self::assertStringNotContainsString('db-super-secret', $raw);
            self::assertStringNotContainsString('admin-pass', $raw);
            self::assertStringNotContainsString('abc123', $raw);
            self::assertStringNotContainsString('query-token', $raw);
            self::assertStringNotContainsString('context-password', $raw);
            self::assertStringNotContainsString('context-token', $raw);
            self::assertStringNotContainsString('shown', $raw);
            self::assertStringNotContainsString('key-value', $raw);
            self::assertStringContainsString('[REDACTED]', $raw);
            self::assertStringContainsString('видимое значение', $raw);

            $lines = explode("\n", trim($raw));
            self::assertCount(2, $lines);
            $entry = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('2026-12-21T10:15:00+00:00', $entry['timestamp']);
            self::assertSame('error', $entry['level']);
            self::assertStringContainsString('Не удалось выполнить операцию: Сбой подключения', $entry['message']);
            self::assertSame(RuntimeException::class, $entry['context']['exception']);
            self::assertIsString($entry['context']['file']);
            self::assertIsInt($entry['context']['line']);
            self::assertIsString($entry['context']['trace']);

            $warning = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('warning', $warning['level']);
            self::assertSame('[REDACTED]', $warning['context']['password']);
            self::assertSame('[REDACTED]', $warning['context']['api_token']);
            self::assertStringContainsString('[REDACTED]@example.com', $warning['context']['url']);
            self::assertSame('[REDACTED]', $warning['context']['nested']['private_key']);
            self::assertSame('видимое значение', $warning['context']['safe']);
        } finally {
            if ($previousPassword === null) {
                unset($_ENV['DB_PASSWORD']);
            } else {
                $_ENV['DB_PASSWORD'] = $previousPassword;
            }
        }
    }

    public function testRecentErrorsReturnsOnlyErrorsNewestFirst(): void
    {
        $logger = new Logger($this->basePath, 'storage/logs', 14);
        $logger->info('Информационное сообщение');
        $logger->error('Первая ошибка');

        Carbon::setTestNow(Carbon::parse('2026-12-22 11:30:05 UTC'));
        $logger->warning('Предупреждение');
        $logger->exception(new RuntimeException('Вторая ошибка'), 'Сбой задачи');

        $errors = $logger->recentErrors(10);

        self::assertCount(2, $errors);
        self::assertSame('Сбой задачи: Вторая ошибка', $errors[0]['message']);
        self::assertSame('22.12.2026 11:30:05', $errors[0]['timestamp_formatted']);
        self::assertSame('Ошибка', $errors[0]['level_label']);
        self::assertSame(RuntimeException::class, $errors[0]['exception']);
        self::assertNotSame('', $errors[0]['trace']);
        self::assertSame('Первая ошибка', $errors[1]['message']);
        self::assertSame('21.12.2026 10:15:00', $errors[1]['timestamp_formatted']);

        self::assertCount(1, $logger->recentErrors(1));
        self::assertSame('Сбой задачи: Вторая ошибка', $logger->recentErrors(1)[0]['message']);
    }

    public function testPrunesOldLogsAndKeepsForeignFiles(): void
    {
        $directory = $this->basePath . '/storage/logs';
        mkdir($directory, 0o775, true);
        file_put_contents($directory . '/app-2026-12-15.log', 'old' . "\n");
        file_put_contents($directory . '/app-2026-12-16.log', 'recent' . "\n");
        file_put_contents($directory . '/backup.log', 'foreign' . "\n");
        file_put_contents($directory . '/app-invalid.log', 'invalid' . "\n");

        Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00 UTC'));

        $logger = new Logger($this->basePath, null, 3);

        self::assertSame(1, $logger->prune());
        self::assertFileDoesNotExist($directory . '/app-2026-12-15.log');
        self::assertFileExists($directory . '/app-2026-12-16.log');
        self::assertFileExists($directory . '/backup.log');
        self::assertFileExists($directory . '/app-invalid.log');
        self::assertSame(0, $logger->prune());

        $logger->error('Новая ошибка');
        self::assertFileExists($directory . '/app-2026-12-18.log');
        self::assertFileExists($directory . '/app-2026-12-16.log');
    }

    public function testIgnoresMalformedLinesAndUnknownLevels(): void
    {
        $directory = $this->basePath . '/storage/logs';
        mkdir($directory, 0o775, true);
        file_put_contents(
            $directory . '/app-2026-12-21.log',
            "{broken\n"
            . json_encode(['timestamp' => '2026-12-21T10:00:00+00:00', 'level' => 'info', 'message' => 'Не ошибка', 'context' => []], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['timestamp' => '2026-12-21T10:01:00+00:00', 'level' => 'error', 'message' => 'Валидная ошибка', 'context' => []], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['level' => 'error', 'message' => 'Без времени'], JSON_THROW_ON_ERROR) . "\n",
        );

        $logger = new Logger($this->basePath, null, 14);
        $errors = $logger->recentErrors();

        self::assertCount(1, $errors);
        self::assertSame('Валидная ошибка', $errors[0]['message']);
        self::assertSame('', $errors[0]['exception']);
        self::assertSame('', $errors[0]['file']);
        self::assertNull($errors[0]['line']);
        self::assertSame('', $errors[0]['trace']);
    }

    public function testRejectsUnknownLevelAndReturnsFalseWhenDirectoryIsBlocked(): void
    {
        $logger = new Logger($this->basePath, null, 14);

        try {
            $logger->log('debug', 'Неизвестный уровень');
            self::fail('Ожидалось исключение для неизвестного уровня.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('debug', $exception->getMessage());
        }

        mkdir($this->basePath . '/storage', 0o775, true);
        file_put_contents($this->basePath . '/storage/logs', 'not a directory');

        self::assertFalse($logger->error('Ошибка без каталога'));
        self::assertSame([], $logger->recentErrors());
        self::assertSame(0, $logger->prune());
    }

    public function testRefusesSymlinkedLogDirectory(): void
    {
        $target = $this->basePath . '/outside';
        mkdir($target, 0o775, true);
        mkdir($this->basePath . '/storage', 0o775, true);

        if (!@symlink($target, $this->basePath . '/storage/logs')) {
            self::markTestSkipped('Символические ссылки недоступны в окружении.');
        }

        $logger = new Logger($this->basePath, null, 14);

        self::assertFalse($logger->error('Ошибка через symlink'));
        self::assertSame([], glob($target . '/app-*.log') ?: []);
        self::assertSame([], $logger->recentErrors());
        self::assertSame(0, $logger->prune());
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
