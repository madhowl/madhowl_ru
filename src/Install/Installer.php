<?php

declare(strict_types=1);

namespace App\Install;

use App\Core\Database;
use App\Core\Schema;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ContentSanitizer;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Выполняет установку: проверяет БД, пишет .env, создаёт схему,
 * администратора, демо-контент и lock-файл.
 */
final class Installer
{
    public function __construct(
        private readonly string $basePath,
        private readonly EnvWriter $envWriter = new EnvWriter(),
        private readonly DemoContent $demoContent = new DemoContent(),
    ) {}

    public function isInstalled(): bool
    {
        return is_file($this->lockPath());
    }

    /**
     * Проверяет подключение и отсутствие таблиц приложения.
     *
     * @throws InstallException
     */
    public function testDatabase(DatabaseConfig $db): void
    {
        $capsule = $this->connect($db);
        $this->assertDatabaseIsEmpty($capsule);
    }

    /**
     * @return array<string, mixed>
     */
    public function lockData(): array
    {
        if (!$this->isInstalled()) {
            return [];
        }

        $raw = file_get_contents($this->lockPath());
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * @param array{
     *     site_name: string,
     *     site_author: string,
     *     site_description: string,
     *     app_url: string,
     *     assets_base: string,
     *     demo_content: bool,
     *     admin_name: string,
     *     admin_email: string,
     *     admin_password_hash: string,
     *     db: DatabaseConfig
     * } $options
     * @param (callable(string): void)|null $log
     *
     * @throws InstallException
     */
    public function install(array $options, ?callable $log = null): User
    {
        $log ??= static function (string $message): void {};

        if ($this->isInstalled()) {
            throw new InstallException('Установка уже завершена. Удалите storage/installed.lock только для переустановки.');
        }

        $db = $options['db'];
        $log('Проверка подключения к базе данных…');
        $capsule = $this->connect($db);
        $this->assertDatabaseIsEmpty($capsule);
        $log('Подключение установлено: ' . $db->label());

        $this->ensureDirectories();
        $log('Каталоги для кэша и загрузок готовы.');

        $log('Запись .env…');
        $this->envWriter->write($this->basePath . '/.env', $this->buildEnv($options));

        $log('Создание таблиц…');
        Schema::create($capsule);

        $log('Создание администратора…');
        $user = $this->createAdmin($options, $log);

        $demoCreated = false;

        if ($options['demo_content']) {
            $log('Создание демонстрационного контента…');
            $this->demoContent->seed($user, new ContentSanitizer());
            $demoCreated = true;
        }

        $this->writeLock($options, $demoCreated);
        @unlink($this->basePath . '/storage/install.key');

        $log('Готово. Ключ установки удалён.');

        return $user;
    }

    /**
     * @throws InstallException
     */
    private function connect(DatabaseConfig $db): Capsule
    {
        try {
            $capsule = Database::boot($this->basePath, $db->overrides());
            $capsule->getConnection()->getPdo();
        } catch (Throwable $exception) {
            throw new InstallException(
                'Не удалось подключиться к базе данных: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        return $capsule;
    }

    /**
     * @throws InstallException
     */
    private function assertDatabaseIsEmpty(Capsule $capsule): void
    {
        $schema = $capsule->getConnection()->getSchemaBuilder();
        $existing = [];

        foreach (Schema::tables() as $table) {
            if ($schema->hasTable($table)) {
                $existing[] = $table;
            }
        }

        if ($existing !== []) {
            throw new InstallException(
                'В выбранной базе уже есть таблицы (' . implode(', ', $existing) . '). '
                . 'Укажите пустую базу или удалите таблицы вручную.'
            );
        }
    }

    /**
     * @throws InstallException
     */
    private function ensureDirectories(): void
    {
        $directories = [
            '/storage',
            '/storage/cache',
            '/storage/cache/twig',
            '/storage/cache/throttle',
            '/storage/cache/task-status',
            '/storage/logs',
            '/storage/backups',
            '/public/images/posts',
            '/public/uploads/editor',
        ];

        foreach ($directories as $directory) {
            $path = $this->basePath . $directory;

            if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
                throw new InstallException('Не удалось создать каталог: ' . $directory);
            }

            if (!is_writable($path)) {
                throw new InstallException('Каталог недоступен для записи: ' . $directory);
            }
        }
    }

    /**
     * @param array{
     *     site_name: string,
     *     site_author: string,
     *     site_description: string,
     *     app_url: string,
     *     assets_base: string,
     *     demo_content: bool,
     *     admin_name: string,
     *     admin_email: string,
     *     admin_password_hash: string,
     *     db: DatabaseConfig
     * } $options
     *
     * @return array<string, string>
     */
    private function buildEnv(array $options): array
    {
        $appUrl = rtrim(trim($options['app_url']), '/');
        $assetsBase = rtrim(trim($options['assets_base']), '/');

        $env = [
            'TEMPLATES_PATH' => 'templates',
            'APP_DEBUG' => 'false',
            'APP_URL' => $appUrl,
            'TRUST_PROXY' => '0',
            'HSTS_MAX_AGE' => str_starts_with($appUrl, 'https://') ? '31536000' : '0',
            'SESSION_SECURE' => 'auto',
            'SITE_NAME' => $this->oneline($options['site_name']),
            'SITE_AUTHOR' => $this->oneline($options['site_author']),
            'SITE_DESCRIPTION' => $this->oneline($options['site_description']),
            'ASSETS_BASE' => $assetsBase,
            'DB_CONNECTION' => $options['db']->driver,
        ];

        if ($options['db']->driver === 'sqlite') {
            $env['DB_DATABASE'] = $options['db']->database;
        } else {
            $env['DB_HOST'] = $options['db']->host;
            $env['DB_PORT'] = $options['db']->port;
            $env['DB_DATABASE'] = $options['db']->database;
            $env['DB_USERNAME'] = $options['db']->username;
            $env['DB_PASSWORD'] = $options['db']->password;
        }

        $env['ADMIN_NAME'] = $this->oneline($options['admin_name']);
        $env['ADMIN_EMAIL'] = strtolower(trim($options['admin_email']));

        return $env;
    }

    /**
     * @param array{
     *     site_name: string,
     *     site_author: string,
     *     site_description: string,
     *     app_url: string,
     *     assets_base: string,
     *     demo_content: bool,
     *     admin_name: string,
     *     admin_email: string,
     *     admin_password_hash: string,
     *     db: DatabaseConfig
     * } $options
     *
     * @throws InstallException
     */
    private function createAdmin(array $options, callable $log): User
    {
        $email = strtolower(trim($options['admin_email']));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InstallException('Укажите корректный email администратора.');
        }

        if (trim($options['admin_name']) === '') {
            throw new InstallException('Укажите имя администратора.');
        }

        if (strlen($options['admin_password_hash']) < 20) {
            throw new InstallException('Не удалось подготовить хеш пароля администратора.');
        }

        $user = new User();
        $user->name = $this->oneline($options['admin_name']);
        $user->email = $email;
        $user->password_hash = $options['admin_password_hash'];
        $user->role = UserRole::Admin;
        $user->save();

        $log('Администратор создан: ' . $email);

        return $user;
    }

    /**
     * @param array{
     *     site_name: string,
     *     site_author: string,
     *     site_description: string,
     *     app_url: string,
     *     assets_base: string,
     *     demo_content: bool,
     *     admin_name: string,
     *     admin_email: string,
     *     admin_password_hash: string,
     *     db: DatabaseConfig
     * } $options
     *
     * @throws InstallException
     */
    private function writeLock(array $options, bool $demoCreated): void
    {
        $data = [
            'installed_at' => date(DATE_ATOM),
            'app_url' => rtrim(trim($options['app_url']), '/'),
            'driver' => $options['db']->driver,
            'admin_email' => strtolower(trim($options['admin_email'])),
            'demo_content' => $demoCreated,
        ];

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (
            !is_string($json)
            || file_put_contents($this->lockPath(), $json . "\n", LOCK_EX) === false
        ) {
            throw new InstallException('Не удалось записать storage/installed.lock.');
        }

        @chmod($this->lockPath(), 0o640);
    }

    private function lockPath(): string
    {
        return $this->basePath . '/storage/installed.lock';
    }

    private function oneline(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
