<?php

declare(strict_types=1);

/** @var array<string, mixed> $lock */
$installedAt = isset($lock['installed_at']) ? strtotime((string) $lock['installed_at']) : false;
?>
<h2>Сайт уже установлен</h2>
<p class="lead">
    Мастер заблокирован файлом <code>storage/installed.lock</code>. Это защищает работающий сайт от повторной
    установки и перезаписи базы данных.
</p>

<table class="summary">
    <?php if ($installedAt !== false): ?>
        <tr>
            <th>Установлено</th>
            <td><?= installE(date('d.m.Y H:i', $installedAt)) ?></td>
        </tr>
    <?php endif; ?>
    <?php if (!empty($lock['app_url'])): ?>
        <tr>
            <th>URL</th>
            <td><?= installE((string) $lock['app_url']) ?></td>
        </tr>
    <?php endif; ?>
</table>

<div class="actions">
    <a class="button" href="/">На сайт</a>
    <a class="button secondary" href="/login">Войти</a>
</div>

<p class="hint">
    Для переустановки удалите <code>storage/installed.lock</code>, очистите базу и создайте новый
    <code>storage/install.key</code>. Делайте это только на пустом или резервном окружении.
</p>
