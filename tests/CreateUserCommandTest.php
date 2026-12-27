<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

final class CreateUserCommandTest extends TestCase
{
    private string $tempDir;
    private string $databasePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-create-user-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
        $this->databasePath = $this->tempDir . '/blog.sqlite';

        $capsule = Database::boot(dirname(__DIR__), [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
        ]);
        Schema::create($capsule, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->tempDir);
    }

    public function testCommandCreatesEditorAndAdminAndUpdatesRole(): void
    {
        $editor = $this->runCommand([
            '--name=Редактор',
            '--email=editor@example.com',
            '--password=St9#rTz2mQx7',
            '--role=editor',
        ]);

        self::assertSame(0, $editor['exit']);
        self::assertStringContainsString('Пользователь создан: editor@example.com (Редактор)', $editor['output']);
        self::assertSame('editor', $this->roleOf('editor@example.com'));

        $admin = $this->runCommand([
            '--name=Администратор',
            '--email=admin@example.com',
            '--password=Vj7#mQ2pLx9a',
        ]);

        self::assertSame(0, $admin['exit']);
        self::assertStringContainsString('Пользователь создан: admin@example.com (Администратор)', $admin['output']);
        self::assertSame('admin', $this->roleOf('admin@example.com'));

        $updated = $this->runCommand([
            '--name=Редактор',
            '--email=EDITOR@example.com',
            '--password=St9#rTz2mQx7',
            '--role=admin',
        ]);

        self::assertSame(0, $updated['exit']);
        self::assertStringContainsString('Пользователь обновлён: editor@example.com (Администратор)', $updated['output']);
        self::assertSame('admin', $this->roleOf('editor@example.com'));
    }

    public function testCommandRejectsInvalidRole(): void
    {
        $result = $this->runCommand([
            '--name=Автор',
            '--email=author@example.com',
            '--password=St9#rTz2mQx7',
            '--role=owner',
        ]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Роль должна быть admin или editor.', $result['output']);
        self::assertNull($this->roleOf('author@example.com'));
    }

    public function testCommandRejectsDemotingLastAdmin(): void
    {
        $created = $this->runCommand([
            '--name=Администратор',
            '--email=admin@example.com',
            '--password=Vj7#mQ2pLx9a',
        ]);
        self::assertSame(0, $created['exit']);

        $demote = $this->runCommand([
            '--name=Администратор',
            '--email=admin@example.com',
            '--password=Vj7#mQ2pLx9a',
            '--role=editor',
        ]);

        self::assertSame(1, $demote['exit']);
        self::assertStringContainsString('Нельзя понизить последнего администратора.', $demote['output']);
        self::assertSame('admin', $this->roleOf('admin@example.com'));
    }

    private function roleOf(string $email): ?string
    {
        $pdo = new PDO('sqlite:' . $this->databasePath);
        $statement = $pdo->prepare('SELECT role FROM users WHERE email = :email');
        $statement->execute(['email' => $email]);
        $role = $statement->fetchColumn();

        return is_string($role) ? $role : null;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args): array
    {
        $command = array_merge(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/bin/create-user.php',
                '--driver=sqlite',
                '--database=' . $this->databasePath,
            ],
            $args,
        );
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            ['PATH' => (string) getenv('PATH')],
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
}
