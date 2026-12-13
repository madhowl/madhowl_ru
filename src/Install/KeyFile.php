<?php

declare(strict_types=1);

namespace App\Install;

/**
 * Читает и проверяет ключ установки.
 *
 * Файл storage/install.key создаётся только вручную или командой
 * bin/install-key.php; веб-установщик никогда не создаёт его сам.
 */
final class KeyFile
{
    public function __construct(private readonly string $path) {}

    public function exists(): bool
    {
        return is_file($this->path) && is_readable($this->path);
    }

    public function read(): string
    {
        if (!$this->exists()) {
            return '';
        }

        $key = file_get_contents($this->path);

        return is_string($key) ? trim($key) : '';
    }

    public function matches(string $candidate): bool
    {
        $key = $this->read();
        $candidate = trim($candidate);

        return $key !== '' && $candidate !== '' && hash_equals($key, $candidate);
    }
}
