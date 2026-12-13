<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$basePath = dirname(__DIR__);
$options = getopt('', ['force', 'quiet']);

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    fwrite(STDOUT, <<<TEXT
        Создание ключа установки

        Использование:
          php bin/install-key.php [--force] [--quiet]

          --force  перезаписать существующий storage/install.key
          --quiet  не выводить сам ключ

        TEXT);
    exit(0);
}

if (!is_dir($basePath . '/storage') && !mkdir($basePath . '/storage', 0o775, true) && !is_dir($basePath . '/storage')) {
    fwrite(STDERR, "Не удалось создать каталог storage.\n");
    exit(1);
}

$path = $basePath . '/storage/install.key';

if (is_file($path) && !isset($options['force'])) {
    fwrite(STDERR, "Ключ уже существует: storage/install.key\n");
    fwrite(STDERR, "Перезаписать: php bin/install-key.php --force\n");
    exit(1);
}

$key = bin2hex(random_bytes(32));

if (file_put_contents($path, $key . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "Не удалось записать storage/install.key.\n");
    exit(1);
}

@chmod($path, 0o600);

if (!isset($options['quiet'])) {
    fwrite(STDOUT, "Ключ установки создан: storage/install.key\n\n");
    fwrite(STDOUT, $key . "\n\n");
    fwrite(STDOUT, "Скопируйте ключ и вставьте его в веб-мастере /install.\n");
    fwrite(STDOUT, "После успешной установки файл будет удалён автоматически.\n");
}
