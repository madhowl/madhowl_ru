<?php

declare(strict_types=1);

/** @var array<string, list<array{label: string, ok: bool, hint: string}>> $checks */
/** @var bool $checksPassed */
/** @var bool $authorized */
/** @var bool $keyExists */
?>
<h2>Проверка окружения</h2>
<p class="lead">Убедитесь, что хостинг подходит для приложения. Все пункты должны быть зелёными.</p>

<?php foreach ($checks as $group => $items): ?>
    <h3><?= installE($group) ?></h3>
    <ul class="checks">
        <?php foreach ($items as $item): ?>
            <li class="check <?= $item['ok'] ? 'ok' : 'fail' ?>">
                <span class="mark"><?= $item['ok'] ? '✓' : '✗' ?></span>
                <span>
                    <strong><?= installE($item['label']) ?></strong>
                    <small><?= installE($item['hint']) ?></small>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endforeach; ?>

<h2>Ключ установки</h2>

<?php if ($authorized): ?>
    <div class="alert warn">
        Ключ подтверждён. Не передавайте его третьим лицам. После завершения установки файл будет удалён.
    </div>
    <a class="button" href="/install?step=database">Продолжить</a>
<?php else: ?>
    <?php if (!$keyExists): ?>
        <div class="alert">
            Файл <code>storage/install.key</code> не найден. Создайте его по SSH или в терминале хостинга:
            <p><code>php bin/install-key.php</code></p>
            Веб-установщик не создаёт ключ автоматически — это защита от запуска установки посторонними.
        </div>
    <?php endif; ?>

    <p class="lead">
        Введите содержимое файла <code>storage/install.key</code>. Ключ подтверждает, что установку запускает владелец сайта.
    </p>

    <form method="post" action="/install?step=requirements">
        <?= installCsrfField($csrf) ?>
        <input type="hidden" name="action" value="authorize">
        <div class="field">
            <label for="key">Ключ установки</label>
            <input id="key" name="key" type="password" autocomplete="off" spellcheck="false" required
                   <?= $keyExists ? '' : 'disabled' ?>>
        </div>
        <div class="actions">
            <button class="button" type="submit" <?= $keyExists && $checksPassed ? '' : 'disabled' ?>>
                Подтвердить ключ
            </button>
            <?php if (!$checksPassed): ?>
                <span class="hint">Сначала исправьте ошибки окружения и обновите страницу.</span>
            <?php endif; ?>
        </div>
    </form>
<?php endif; ?>
