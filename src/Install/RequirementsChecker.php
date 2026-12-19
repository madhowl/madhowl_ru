<?php

declare(strict_types=1);

namespace App\Install;

/**
 * Проверяет окружение shared-хостинга до начала установки.
 */
final class RequirementsChecker
{
    /**
     * @return array<string, list<array{label: string, ok: bool, hint: string}>>
     */
    public function check(string $basePath): array
    {
        return [
            'PHP' => [
                $this->item(
                    'PHP 8.3 или новее',
                    version_compare(PHP_VERSION, '8.3.0', '>='),
                    'Текущая версия: ' . PHP_VERSION,
                ),
            ],
            'Расширения' => [
                $this->item('PDO', extension_loaded('pdo'), 'Нужен для работы с базой данных.'),
                $this->item(
                    'Драйвер MySQL или SQLite',
                    extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'),
                    'Установите pdo_mysql или pdo_sqlite.',
                ),
                $this->item('DOM', extension_loaded('dom'), 'Нужен санитайзеру HTML.'),
                $this->item('ZIP', extension_loaded('zip'), 'Нужен для архивирования резервных копий.'),
                $this->item('GD', extension_loaded('gd'), 'Нужен для обработки обложек.'),
                $this->item('fileinfo', extension_loaded('fileinfo'), 'Нужен для проверки MIME загружаемых файлов.'),
                $this->item('mbstring', extension_loaded('mbstring'), 'Нужен для работы с UTF-8.'),
                $this->item('session', extension_loaded('session'), 'Нужен для входа в админку.'),
                $this->item('json', extension_loaded('json'), 'Нужен для медиатеки и конфигурации.'),
            ],
            'Файлы и каталоги' => [
                $this->item(
                    'Зависимости Composer',
                    is_file($basePath . '/vendor/autoload.php'),
                    'Выполните composer install на сервере или загрузите каталог vendor.',
                ),
                $this->item(
                    '.env доступен для записи',
                    $this->fileWritable($basePath . '/.env'),
                    'Нужно создать или перезаписать файл .env в корне проекта.',
                ),
                $this->item(
                    'storage доступен для записи',
                    $this->dirWritable($basePath . '/storage'),
                    'Каталог storage хранит кэш, сессии и ключ установки.',
                ),
                $this->item(
                    'storage/cache доступен для записи',
                    $this->dirWritable($basePath . '/storage/cache'),
                    'В каталоге хранятся кэш Twig и счётчики входа.',
                ),
                $this->item(
                    'public/images/posts доступен для записи',
                    $this->dirWritable($basePath . '/public/images/posts'),
                    'Сюда сохраняются обложки статей.',
                ),
                $this->item(
                    'public/uploads/editor доступен для записи',
                    $this->dirWritable($basePath . '/public/uploads/editor'),
                    'Сюда сохраняются изображения из редактора.',
                ),
            ],
        ];
    }

    /**
     * @param array<string, list<array{label: string, ok: bool, hint: string}>> $checks
     */
    public function allPassed(array $checks): bool
    {
        foreach ($checks as $items) {
            foreach ($items as $item) {
                if (!$item['ok']) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array{label: string, ok: bool, hint: string}
     */
    private function item(string $label, bool $ok, string $hint): array
    {
        return ['label' => $label, 'ok' => $ok, 'hint' => $hint];
    }

    private function fileWritable(string $path): bool
    {
        return is_file($path) ? is_writable($path) : is_writable(dirname($path));
    }

    private function dirWritable(string $path): bool
    {
        return is_dir($path) ? is_writable($path) : is_writable(dirname($path));
    }
}
