<?php

declare(strict_types=1);

/** @var array<string, mixed> $lock */
$installedAt = isset($lock['installed_at']) ? strtotime((string) $lock['installed_at']) : false;
$appUrl = rtrim((string) ($lock['app_url'] ?? ''), '/');
?>
<h2>Установка завершена</h2>
<p class="lead">Сайт готов к работе. Ключ установки удалён, повторный запуск мастера заблокирован.</p>

<div class="alert warn">
    <strong>Осталось два шага:</strong>
    <ul>
        <li>удалите каталог <code>install/</code> с сервера;</li>
        <li>проверьте, что <code>APP_DEBUG=false</code> и сайт открывается по HTTPS.</li>
    </ul>
</div>

<table class="summary">
    <tr>
        <th>Сайт</th>
        <td><?= installE($appUrl !== '' ? $appUrl : '/') ?></td>
    </tr>
    <?php if ($installedAt !== false): ?>
        <tr>
            <th>Установлено</th>
            <td><?= installE(date('d.m.Y H:i', $installedAt)) ?></td>
        </tr>
    <?php endif; ?>
    <tr>
        <th>Администратор</th>
        <td><?= installE((string) ($lock['admin_email'] ?? '')) ?></td>
    </tr>
    <tr>
        <th>Демо-контент</th>
        <td><?= !empty($lock['demo_content']) ? 'создан' : 'не создавался' ?></td>
    </tr>
</table>

<div class="actions">
    <a class="button" href="/">Открыть сайт</a>
    <a class="button secondary" href="/login">Войти в админку</a>
</div>
