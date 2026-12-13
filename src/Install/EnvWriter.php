<?php

declare(strict_types=1);

namespace App\Install;

/**
 * Записывает .env атомарно и сохраняет резервную копию предыдущего файла.
 */
final class EnvWriter
{
    /**
     * @param array<string, string> $values
     *
     * @throws InstallException
     */
    public function write(string $path, array $values): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InstallException('Не удалось создать каталог для .env: ' . $directory);
        }

        if (is_file($path)) {
            $backup = $path . '.backup-' . date('Ymd-His');

            if (!copy($path, $backup)) {
                throw new InstallException('Не удалось создать резервную копию .env.');
            }

            @chmod($backup, 0o600);
        }

        $lines = [];

        foreach ($values as $key => $value) {
            if (preg_match('/^[A-Z0-9_]+$/', $key) !== 1) {
                throw new InstallException('Недопустимое имя переменной .env: ' . $key);
            }

            $lines[] = $key . '=' . $this->format($value);
        }

        $temporary = $path . '.tmp';

        if (file_put_contents($temporary, implode("\n", $lines) . "\n", LOCK_EX) === false) {
            throw new InstallException('Не удалось записать временный .env.');
        }

        @chmod($temporary, 0o600);

        if (!rename($temporary, $path)) {
            @unlink($temporary);

            throw new InstallException('Не удалось заменить .env.');
        }
    }

    public function format(string $value): string
    {
        if (preg_match('/[\r\n\x00-\x1F\x7F]/', $value) === 1) {
            throw new InstallException('Значения .env не должны содержать переводы строк и управляющие символы.');
        }

        if ($value === '' || preg_match('/^[A-Za-z0-9_.,:\/@+\-]+$/', $value) === 1) {
            return $value;
        }

        $escaped = str_replace(
            ['\\', '"', '$'],
            ['\\\\', '\\"', '\\$'],
            $value,
        );

        return '"' . $escaped . '"';
    }
}
