<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\AdminAction;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class AdminActionCleanupCommandTest extends TestCase
{
    private string $tempDir;
    private string $databasePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-audit-cleanup-cli-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
        $this->databasePath = $this->tempDir . '/blog.sqlite';
        touch($this->databasePath);

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testDryRunShowsCountWithoutDeletingOrMarker(): void
    {
        $this->makeAction('Старая', Carbon::now()->subDays(100));
        $this->makeAction('Свежая', Carbon::now()->subDays(5));

        $result = $this->runCommand(['--dry-run', '--days=90']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Записей журнала действий старше 90 дн.: 1', $result['output']);
        self::assertSame(2, AdminAction::query()->count());
        self::assertFileDoesNotExist($this->tempDir . '/task-status/cleanup-admin-actions.json');
    }

    public function testRunDeletesOldEntriesAndWritesSuccessMarker(): void
    {
        $this->makeAction('Старая', Carbon::now()->subDays(100));
        $this->makeAction('Свежая', Carbon::now()->subDays(5));

        $result = $this->runCommand(['--days=90']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Удалено записей журнала действий старше 90 дн.: 1.', $result['output']);
        self::assertSame(['Свежая'], AdminAction::query()->pluck('label')->all());

        $raw = (string) file_get_contents($this->tempDir . '/task-status/cleanup-admin-actions.json');
        $marker = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('cleanup-admin-actions', $marker['task']);
        self::assertSame('success', $marker['status']);
        self::assertStringContainsString('Удалено записей журнала действий: 1', $marker['message']);
        self::assertStringNotContainsString('password', $raw);
    }

    public function testHelpAndInvalidDaysDoNotWriteMarker(): void
    {
        $help = $this->runCommand(['--help']);
        self::assertSame(0, $help['exit']);
        self::assertStringContainsString('php bin/cleanup-admin-actions.php', $help['output']);
        self::assertFileDoesNotExist($this->tempDir . '/task-status/cleanup-admin-actions.json');

        foreach (['--days=0', '--days=abc'] as $argument) {
            $invalid = $this->runCommand([$argument]);
            self::assertSame(1, $invalid['exit']);
            self::assertStringContainsString('положительным целым числом', $invalid['output']);
            self::assertFileDoesNotExist($this->tempDir . '/task-status/cleanup-admin-actions.json');
        }
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/cleanup-admin-actions.php'], $args);
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $this->databasePath,
                'TASK_STATUS_DIR' => $this->tempDir . '/task-status',
                'LOG_DIR' => $this->tempDir . '/logs',
                'PATH' => (string) getenv('PATH'),
            ],
        );

        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'output' => trim((string) $stdout . "\n" . (string) $stderr),
        ];
    }

    private function makeAction(string $label, Carbon $createdAt): void
    {
        $action = new AdminAction();
        $action->user_name = 'Редактор';
        $action->user_email = 'editor@example.com';
        $action->action = 'article.update';
        $action->entity_type = 'article';
        $action->entity_id = 1;
        $action->label = $label;
        $action->ip_address = '203.0.113.9';
        $action->created_at = $createdAt;
        $action->updated_at = $createdAt;
        $action->save();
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
