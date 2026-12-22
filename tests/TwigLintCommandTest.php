<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

final class TwigLintCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-twig-lint-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testValidTemplatesPass(): void
    {
        mkdir($this->tempDir . '/nested');
        file_put_contents($this->tempDir . '/ok.twig', '{% if ok %}OK{% endif %}');
        file_put_contents($this->tempDir . '/nested/card.twig', '{{ title|e }}');

        $result = $this->runCommand([$this->tempDir]);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Twig lint OK: 2 templates', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    public function testInvalidTemplateReportsError(): void
    {
        file_put_contents($this->tempDir . '/broken.twig', '{% if %}');

        $result = $this->runCommand([$this->tempDir]);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('broken.twig:', $result['stderr']);
        self::assertStringContainsString('Twig lint failed: 1 error(s), 0 template(s) checked', $result['stderr']);
    }

    public function testMissingDirectoryFails(): void
    {
        $result = $this->runCommand([$this->tempDir . '/missing']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Templates directory not found:', $result['stderr']);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCommand(array $args): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/lint-twig.php'], $args);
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
            'stdout' => trim($stdout),
            'stderr' => trim($stderr),
        ];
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
