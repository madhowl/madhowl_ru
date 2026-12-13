<?php

declare(strict_types=1);

/** @var array<string, mixed> $values */
$driver = (string) ($values['driver'] ?? (extension_loaded('pdo_mysql') ? 'mysql' : 'sqlite'));
$host = (string) ($values['host'] ?? '127.0.0.1');
$port = (string) ($values['port'] ?? '3306');
$database = (string) ($values['database'] ?? ($driver === 'sqlite' ? '/storage/database.sqlite' : ''));
$username = (string) ($values['username'] ?? '');
?>
<h2>База данных</h2>
<p class="lead">
    Укажите пустую базу MySQL или путь к файлу SQLite. Существующие таблицы установщик не перезаписывает.
</p>

<form method="post" action="/install?step=database">
    <?= installCsrfField($csrf) ?>
    <input type="hidden" name="action" value="database">

    <div class="field">
        <label for="driver">Тип базы данных</label>
        <select id="driver" name="driver">
            <option value="mysql" <?= $driver === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB</option>
            <option value="sqlite" <?= $driver === 'sqlite' ? 'selected' : '' ?>>SQLite</option>
        </select>
    </div>

    <div class="grid">
        <div class="field">
            <label for="host">Хост MySQL</label>
            <input id="host" name="host" value="<?= installE($host) ?>" autocomplete="off">
        </div>
        <div class="field">
            <label for="port">Порт MySQL</label>
            <input id="port" name="port" value="<?= installE($port) ?>" inputmode="numeric" autocomplete="off">
        </div>
    </div>

    <div class="field">
        <label for="database">База данных или путь к SQLite</label>
        <input id="database" name="database" value="<?= installE($database) ?>" autocomplete="off" required>
        <p class="hint">
            Для MySQL — имя базы из панели хостинга. Для SQLite — путь от корня проекта,
            например <code>/storage/database.sqlite</code>; файл и каталог будут созданы автоматически.
        </p>
    </div>

    <div class="grid">
        <div class="field">
            <label for="username">Пользователь MySQL</label>
            <input id="username" name="username" value="<?= installE($username) ?>" autocomplete="off">
        </div>
        <div class="field">
            <label for="password">Пароль MySQL</label>
            <input id="password" name="password" type="password" autocomplete="new-password">
        </div>
    </div>

    <div class="alert warn">
        Для SQLite поля хоста, порта, пользователя и пароля игнорируются. На shared-хостинге SQLite подходит
        для небольших блогов, но MySQL обычно надёжнее при нескольких процессах PHP-FPM.
    </div>

    <div class="actions">
        <button class="button" type="submit">Проверить подключение</button>
        <a class="button secondary" href="/install?step=requirements">Назад</a>
    </div>
</form>
