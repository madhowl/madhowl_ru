<?php

declare(strict_types=1);

use App\Install\DatabaseConfig;
use App\Install\InstallException;
use App\Security\PasswordPolicy;

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    fwrite(STDOUT, <<<TEXT
        Установка блога MVC Project 2026 (CLI)

        Использование:
          php bin/install-key.php     # создать storage/install.key
          php install/install.php     # интерактивный мастер

        Мастер спросит параметры БД, сайта и администратора, создаст .env,
        таблицы, учётную запись и при необходимости демонстрационный контент.

        TEXT);
    exit(0);
}

fwrite(STDOUT, "Установка блога MVC Project 2026\n");
fwrite(STDOUT, "================================\n\n");

if ($installer->isInstalled()) {
    fwrite(STDERR, "Установка уже завершена: storage/installed.lock существует.\n");
    exit(1);
}

if (!$keyFile->exists()) {
    fwrite(STDERR, "Не найден storage/install.key. Создайте ключ командой:\n  php bin/install-key.php\n");
    exit(1);
}

try {
    $driver = strtolower(cliPrompt('Тип БД (mysql/sqlite)', extension_loaded('pdo_mysql') ? 'mysql' : 'sqlite'));

    if (!in_array($driver, ['mysql', 'sqlite'], true)) {
        throw new InstallException('Тип БД должен быть mysql или sqlite.');
    }

    if ($driver === 'mysql') {
        $host = cliPrompt('Хост MySQL', '127.0.0.1');
        $port = cliPrompt('Порт MySQL', '3306');
        $database = cliPrompt('Имя базы данных');
        $username = cliPrompt('Пользователь MySQL');
        $password = cliPromptSecret('Пароль MySQL');
    } else {
        $host = '';
        $port = '';
        $database = cliPrompt('Путь к SQLite от корня проекта', '/storage/database.sqlite');
        $username = '';
        $password = '';
    }

    $db = DatabaseConfig::fromArray([
        'driver' => $driver,
        'host' => $host,
        'port' => $port,
        'database' => $database,
        'username' => $username,
        'password' => $password,
    ]);

    fwrite(STDOUT, "\nПроверка подключения…\n");
    $installer->testDatabase($db);
    fwrite(STDOUT, "Подключение установлено: {$db->label()}\n\n");

    $siteName = cliPrompt('Название сайта', 'Мой блог');
    $siteAuthor = cliPrompt('Автор', 'Администратор');
    $siteDescription = cliPrompt('Описание сайта', 'Блог о веб-разработке.');
    $appUrl = rtrim(cliPrompt('URL сайта', 'https://example.com'), '/');
    $assetsBase = cliPrompt('Префикс статики (пусто или /public)', '');
    $adminName = cliPrompt('Имя администратора', 'Администратор');
    $adminEmail = strtolower(cliPrompt('Email администратора'));

    if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
        throw new InstallException('Укажите корректный email администратора.');
    }

    $policy = new PasswordPolicy();
    $passwordHash = '';

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $adminPassword = cliPromptSecret('Пароль администратора (12+ символов, буква и цифра)');
        $passwordErrors = $policy->validate($adminPassword, $adminEmail, $adminName);

        if ($passwordErrors !== []) {
            fwrite(STDERR, implode("\n", $passwordErrors) . "\n");
            continue;
        }

        $confirm = cliPromptSecret('Повторите пароль');

        if ($adminPassword !== $confirm) {
            fwrite(STDERR, "Пароли не совпадают.\n");
            continue;
        }

        $passwordHash = password_hash($adminPassword, PASSWORD_DEFAULT);
        break;
    }

    if ($passwordHash === '') {
        throw new InstallException('Не удалось задать пароль администратора.');
    }

    $demo = strtolower(cliPrompt('Создать демо-контент (y/n)', 'y')) !== 'n';

    fwrite(STDOUT, "\nПараметры установки:\n");
    fwrite(STDOUT, "  Сайт:       {$siteName} ({$appUrl})\n");
    fwrite(STDOUT, "  БД:         {$db->label()}\n");
    fwrite(STDOUT, "  Админ:      {$adminName} <{$adminEmail}>\n");
    fwrite(STDOUT, '  Демо:       ' . ($demo ? 'да' : 'нет') . "\n\n");

    if (strtolower(cliPrompt('Начать установку? (yes/no)', 'no')) !== 'yes') {
        fwrite(STDOUT, "Установка отменена.\n");
        exit(1);
    }

    fwrite(STDOUT, "\n");

    $user = $installer->install([
        'site_name' => $siteName,
        'site_author' => $siteAuthor,
        'site_description' => $siteDescription,
        'app_url' => $appUrl,
        'assets_base' => $assetsBase,
        'demo_content' => $demo,
        'admin_name' => $adminName,
        'admin_email' => $adminEmail,
        'admin_password_hash' => $passwordHash,
        'db' => $db,
    ], static function (string $message): void {
        fwrite(STDOUT, '  → ' . $message . "\n");
    });

    fwrite(STDOUT, "\nУстановка завершена. Администратор: {$user->email}\n");
    fwrite(STDOUT, "1. Удалите каталог install/.\n");
    fwrite(STDOUT, "2. Откройте {$appUrl} и войдите через /login.\n");
} catch (InstallException $exception) {
    fwrite(STDERR, "\nОшибка: " . $exception->getMessage() . "\n");
    exit(1);
}

/**
 * @return string
 */
function cliPrompt(string $label, string $default = ''): string
{
    $suffix = $default !== '' ? ' [' . $default . ']' : '';
    fwrite(STDOUT, $label . $suffix . ': ');
    $line = fgets(STDIN);

    if ($line === false) {
        exit(1);
    }

    $value = trim($line);

    return $value === '' ? $default : $value;
}

function cliPromptSecret(string $label): string
{
    fwrite(STDOUT, $label . ': ');
    $hidden = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec');

    if ($hidden) {
        @shell_exec('stty -echo 2>/dev/null');
    }

    $line = fgets(STDIN);

    if ($hidden) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    }

    if ($line === false) {
        exit(1);
    }

    return trim($line);
}
