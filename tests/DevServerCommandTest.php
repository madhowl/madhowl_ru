<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

final class DevServerCommandTest extends TestCase
{
    public function testHelpShowsUsage(): void
    {
        $result = $this->runCommand(['--help']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Использование: bash bin/dev-server.sh', $result['output']);
        self::assertStringContainsString('--reset', $result['output']);
        self::assertStringContainsString('--database=PATH', $result['output']);
    }

    public function testInvalidPortFails(): void
    {
        $result = $this->runCommand(['--port=abc']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Некорректный порт: abc', $result['output']);
    }

    public function testUnknownOptionFails(): void
    {
        $result = $this->runCommand(['--unknown']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Неизвестная опция: --unknown', $result['output']);
    }

    public function testMissingSeedFailsBeforeServerStart(): void
    {
        $result = $this->runCommand(['--seed=sql/does-not-exist.sql']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Файл сида не найден: sql/does-not-exist.sql', $result['output']);
        self::assertStringNotContainsString('Dev server:', $result['output']);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args): array
    {
        $command = array_merge(['bash', dirname(__DIR__) . '/bin/dev-server.sh'], $args);
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
        );

        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'output' => trim($stdout . "\n" . $stderr),
        ];
    }
}
