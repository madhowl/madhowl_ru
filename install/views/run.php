<?php

declare(strict_types=1);

/** @var array<string, mixed> $site */
/** @var array<string, mixed> $database */
/** @var bool $demoChecked */
$driver = (string) ($database['driver'] ?? 'mysql');
$databaseLabel = $driver === 'sqlite'
    ? 'SQLite: ' . (string) ($database['database'] ?? '')
    : sprintf(
        'MySQL %s:%s / %s',
        (string) ($database['host'] ?? ''),
        (string) ($database['port'] ?? ''),
        (string) ($database['database'] ?? ''),
    );
?>
<h2>Всё готово к установке</h2>
<p class="lead">Проверьте параметры. После нажатия кнопки будут созданы таблицы, администратор и lock-файл.</p>

<table class="summary">
    <tr>
        <th>Сайт</th>
        <td>
            <?= installE((string) ($site['site_name'] ?? '')) ?><br>
            <span class="hint"><?= installE((string) ($site['site_description'] ?? '')) ?></span>
        </td>
    </tr>
    <tr>
        <th>URL</th>
        <td><?= installE((string) ($site['app_url'] ?? '')) ?></td>
    </tr>
    <tr>
        <th>База данных</th>
        <td><?= installE($databaseLabel) ?></td>
    </tr>
    <tr>
        <th>Администратор</th>
        <td>
            <?= installE((string) ($site['admin_name'] ?? '')) ?><br>
            <span class="hint"><?= installE((string) ($site['admin_email'] ?? '')) ?></span>
        </td>
    </tr>
</table>

<div class="alert warn">
    <strong>Перед установкой:</strong>
    <ul>
        <li>существующий <code>.env</code> будет сохранён как резервная копия;</li>
        <li><code>APP_DEBUG</code> выключится, HSTS включится при HTTPS;</li>
        <li><code>storage/install.key</code> будет удалён после успешной установки;</li>
        <li>повторный запуск мастера заблокирует <code>storage/installed.lock</code>.</li>
    </ul>
</div>

<form method="post" action="/install?step=run">
    <?= installCsrfField($csrf) ?>
    <input type="hidden" name="action" value="install">

    <div class="toggle">
        <input id="demo_content" name="demo_content" type="checkbox" value="1" <?= $demoChecked ? 'checked' : '' ?>>
        <label for="demo_content">
            Создать демонстрационный контент
            <span class="hint" style="display:block">
                Три категории, три тега и одна опубликованная статья. Всё можно удалить в админке.
            </span>
        </label>
    </div>

    <div class="actions">
        <button class="button" type="submit">Установить</button>
        <a class="button secondary" href="/install?step=site">Назад</a>
    </div>
</form>
