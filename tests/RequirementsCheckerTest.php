<?php

declare(strict_types=1);

namespace Tests;

use App\Install\RequirementsChecker;
use PHPUnit\Framework\TestCase;

final class RequirementsCheckerTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-requirements-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testCheckReturnsExpectedGroupsAndItems(): void
    {
        $checks = (new RequirementsChecker())->check($this->basePath);

        self::assertSame(['PHP', 'Расширения', 'Файлы и каталоги'], array_keys($checks));

        foreach ($checks as $items) {
            self::assertNotSame([], $items);

            foreach ($items as $item) {
                self::assertArrayHasKey('label', $item);
                self::assertArrayHasKey('ok', $item);
                self::assertArrayHasKey('hint', $item);
                self::assertIsBool($item['ok']);
                self::assertNotSame('', $item['label']);
                self::assertNotSame('', $item['hint']);
            }
        }
    }

    public function testAllPassedHandlesNestedChecks(): void
    {
        $checker = new RequirementsChecker();

        self::assertTrue($checker->allPassed([]));
        self::assertTrue($checker->allPassed([
            'PHP' => [$this->item(true), $this->item(true)],
            'Файлы' => [$this->item(true)],
        ]));
        self::assertFalse($checker->allPassed([
            'PHP' => [$this->item(true)],
            'Файлы' => [$this->item(false)],
        ]));
    }

    public function testMissingComposerDependenciesFailCheck(): void
    {
        $item = $this->findItem((new RequirementsChecker())->check($this->basePath), 'Зависимости Composer');

        self::assertFalse($item['ok']);
    }

    public function testCheckIncludesZipExtensionForBackups(): void
    {
        $item = $this->findItem((new RequirementsChecker())->check($this->basePath), 'ZIP');

        self::assertTrue($item['ok']);
        self::assertStringContainsString('резервных копий', $item['hint']);
    }

    public function testWritableProjectPathsPassCheck(): void
    {
        $this->createProjectStructure();
        $checks = (new RequirementsChecker())->check($this->basePath);

        foreach ([
            '.env доступен для записи',
            'storage доступен для записи',
            'storage/cache доступен для записи',
            'public/images/posts доступен для записи',
            'public/uploads/editor доступен для записи',
        ] as $label) {
            self::assertTrue($this->findItem($checks, $label)['ok'], $label);
        }

        self::assertTrue($this->findItem($checks, 'Зависимости Composer')['ok']);
    }

    public function testExistingEnvFileIsCheckedForWritability(): void
    {
        file_put_contents($this->basePath . '/.env', "APP_ENV=local\n");

        $checks = (new RequirementsChecker())->check($this->basePath);

        self::assertTrue($this->findItem($checks, '.env доступен для записи')['ok']);
    }

    private function createProjectStructure(): void
    {
        foreach ([
            'vendor',
            'storage',
            'storage/cache',
            'public/images/posts',
            'public/uploads/editor',
        ] as $directory) {
            mkdir($this->basePath . '/' . $directory, 0o775, true);
        }

        file_put_contents($this->basePath . '/vendor/autoload.php', "<?php\n");
    }

    /**
     * @param array<string, list<array{label: string, ok: bool, hint: string}>> $checks
     * @return array{label: string, ok: bool, hint: string}
     */
    private function findItem(array $checks, string $label): array
    {
        foreach ($checks as $items) {
            foreach ($items as $item) {
                if ($item['label'] === $label) {
                    return $item;
                }
            }
        }

        self::fail('Проверка не найдена: ' . $label);
    }

    /**
     * @return array{label: string, ok: bool, hint: string}
     */
    private function item(bool $ok): array
    {
        return ['label' => 'Проверка', 'ok' => $ok, 'hint' => 'Подсказка'];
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
