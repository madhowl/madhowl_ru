<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

final class ArchitectureTest extends TestCase
{
    public function testPhpFilesDeclareStrictTypes(): void
    {
        $violations = [];

        foreach (['src', 'public', 'bin', 'install', 'config', 'tests'] as $directory) {
            foreach ($this->files($directory, 'php') as $file) {
                $content = (string) file_get_contents($this->root() . '/' . $file);

                if (!preg_match('/^<\?php\s+declare\(strict_types=1\);/', $content)) {
                    $violations[] = $file;
                }
            }
        }

        self::assertSame([], $violations, 'PHP-файлы без declare(strict_types=1): ' . implode(', ', $violations));
    }

    public function testModelsAreNotFinal(): void
    {
        $violations = [];

        foreach ($this->files('src/Models', 'php') as $file) {
            $content = (string) file_get_contents($this->root() . '/' . $file);

            if (preg_match('/\bfinal\s+class\b/', $content)) {
                $violations[] = $file;
            }
        }

        self::assertSame([], $violations, 'Модели не должны быть final: ' . implode(', ', $violations));
    }

    public function testServicesRepositoriesControllersAndDtosAreFinal(): void
    {
        $violations = [];

        $directories = ['src/Repositories', 'src/Services', 'src/Controllers', 'src/Core/Pagination'];

        foreach ($directories as $directory) {
            foreach ($this->files($directory, 'php') as $file) {
                if (str_starts_with(basename($file), 'Abstract')) {
                    continue;
                }

                $content = (string) file_get_contents($this->root() . '/' . $file);

                if (!preg_match('/\bfinal\s+class\b/', $content)) {
                    $violations[] = $file;
                }
            }
        }

        self::assertSame([], $violations, 'Сервисы, репозитории, DTO и контроллеры должны быть final: ' . implode(', ', $violations));
    }

    public function testModelsDoNotUseUnrestrictedMassAssignment(): void
    {
        $violations = [];

        foreach ($this->files('src', 'php') as $file) {
            $content = (string) file_get_contents($this->root() . '/' . $file);

            if (preg_match('/\$guarded\s*=\s*\[\s*\]/', $content)) {
                $violations[] = $file;
            }
        }

        self::assertSame([], $violations, 'Запрещено использовать $guarded = []: ' . implode(', ', $violations));
    }

    public function testRawSqlIsNotUsedInControllersAndServices(): void
    {
        $violations = [];
        $patterns = [
            '/\b(?:whereRaw|orWhereRaw|selectRaw|orderByRaw|groupByRaw|havingRaw|fromRaw|joinRaw)\s*\(/',
            '/\bDB::(?:select|statement|unprepared|insert|update|delete|raw)\s*\(/',
            '/->(?:statement|unprepared)\s*\(/',
        ];

        foreach (['src/Controllers', 'src/Services'] as $directory) {
            foreach ($this->files($directory, 'php') as $file) {
                $content = (string) file_get_contents($this->root() . '/' . $file);

                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $content)) {
                        $violations[] = $file;
                        break;
                    }
                }
            }
        }

        self::assertSame([], $violations, 'Сырой SQL в контроллерах/сервисах: ' . implode(', ', $violations));
    }

    public function testWindowConfirmIsOnlyUsedInConfirmActions(): void
    {
        $violations = [];

        foreach ($this->files('public/assets/js', 'js') as $file) {
            if ($file === 'public/assets/js/confirm-actions.js') {
                continue;
            }

            $content = (string) file_get_contents($this->root() . '/' . $file);

            if (str_contains($content, 'window.confirm')) {
                $violations[] = $file;
            }
        }

        self::assertSame([], $violations, 'Используйте window.adminConfirm() или data-confirm вместо window.confirm(): ' . implode(', ', $violations));
    }

    public function testFlashPartialHasAccessibleLiveRegion(): void
    {
        $content = (string) file_get_contents($this->root() . '/templates/partials/flash.html.twig');

        self::assertStringContainsString('aria-live="polite"', $content);
        self::assertStringContainsString('aria-atomic="true"', $content);
        self::assertStringContainsString('role="', $content);
    }

    /**
     * @return list<string>
     */
    private function files(string $relativeDirectory, string $extension): array
    {
        $basePath = $this->root() . '/' . trim($relativeDirectory, '/');
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($basePath, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== $extension) {
                continue;
            }

            $files[] = ltrim(str_replace($this->root(), '', $file->getPathname()), DIRECTORY_SEPARATOR);
        }

        sort($files);

        return $files;
    }

    private function root(): string
    {
        return dirname(__DIR__);
    }
}
