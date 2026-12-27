<?php

declare(strict_types=1);

/** @var string $title */
/** @var string $message */
?>
<h2><?= installE($title) ?></h2>
<p><?= installE($message) ?></p>
<div class="actions">
    <a class="button" href="/install">Повторить</a>
</div>
