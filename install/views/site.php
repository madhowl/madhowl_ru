<?php

declare(strict_types=1);

/** @var array<string, mixed> $values */
$siteName = (string) ($values['site_name'] ?? 'Мой блог');
$siteAuthor = (string) ($values['site_author'] ?? '');
$siteDescription = (string) ($values['site_description'] ?? 'Блог о веб-разработке.');
$appUrl = (string) ($values['app_url'] ?? '');
$assetsBase = (string) ($values['assets_base'] ?? '');
$adminName = (string) ($values['admin_name'] ?? 'Администратор');
$adminEmail = (string) ($values['admin_email'] ?? '');
?>
<h2>Сайт и администратор</h2>
<p class="lead">Эти значения попадут в <code>.env</code>, шапку сайта и учётную запись первого администратора.</p>

<form method="post" action="/install?step=site">
    <?= installCsrfField($csrf) ?>
    <input type="hidden" name="action" value="site">

    <div class="grid">
        <div class="field">
            <label for="site_name">Название сайта</label>
            <input id="site_name" name="site_name" value="<?= installE($siteName) ?>" maxlength="120" required>
        </div>
        <div class="field">
            <label for="site_author">Автор</label>
            <input id="site_author" name="site_author" value="<?= installE($siteAuthor) ?>" maxlength="120" required>
        </div>
    </div>

    <div class="field">
        <label for="site_description">Описание сайта</label>
        <textarea id="site_description" name="site_description" maxlength="500"><?= installE($siteDescription) ?></textarea>
        <p class="hint">Используется в метатегах, RSS и подписи блога.</p>
    </div>

    <div class="grid">
        <div class="field">
            <label for="app_url">URL сайта</label>
            <input id="app_url" name="app_url" type="url" value="<?= installE($appUrl) ?>" required>
            <p class="hint">Например <code>https://example.com</code>, без слэша на конце.</p>
        </div>
        <div class="field">
            <label for="assets_base">Префикс статики</label>
            <input id="assets_base" name="assets_base" value="<?= installE($assetsBase) ?>">
            <p class="hint">
                Пусто при docroot = <code>public/</code>. Значение <code>/public</code> — если docroot указывает
                на корень проекта.
            </p>
        </div>
    </div>

    <h2>Администратор</h2>

    <div class="grid">
        <div class="field">
            <label for="admin_name">Имя</label>
            <input id="admin_name" name="admin_name" value="<?= installE($adminName) ?>" maxlength="120" required>
        </div>
        <div class="field">
            <label for="admin_email">Email для входа</label>
            <input id="admin_email" name="admin_email" type="email" value="<?= installE($adminEmail) ?>" required>
        </div>
    </div>

    <div class="grid">
        <div class="field">
            <label for="password">Пароль</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required>
            <p class="hint">Не менее 12 символов, хотя бы одна буква и одна цифра.</p>
        </div>
        <div class="field">
            <label for="password_confirm">Повторите пароль</label>
            <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required>
        </div>
    </div>

    <div class="actions">
        <button class="button" type="submit">К проверке</button>
        <a class="button secondary" href="/install?step=database">Назад</a>
    </div>
</form>
