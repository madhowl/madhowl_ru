<?php

declare(strict_types=1);

return [
    'name' => $_ENV['SITE_NAME'] ?? 'MADHOWL',
    'author' => $_ENV['SITE_AUTHOR'] ?? 'madhowl.ru',
    'description' => $_ENV['SITE_DESCRIPTION'] ?? 'Персональный блог о веб-разработке: PHP, архитектура, базы данных и безопасность.',
    'url' => rtrim($_ENV['APP_URL'] ?? '', '/'),
    'assets_base' => rtrim($_ENV['ASSETS_BASE'] ?? '', '/'),
    'rss_path' => '/rss.xml',
    'nav' => [
        ['key' => 'home', 'label' => 'Главная', 'url' => '/'],
        ['key' => 'blog', 'label' => 'Блог', 'url' => '/blog'],
        ['key' => 'books', 'label' => 'Книги', 'url' => '/books'],
        ['key' => 'rss', 'label' => 'RSS', 'url' => '/rss'],
    ],
    'socials' => [],
    'observability' => [
        'backup_max_age_days' => (int) ($_ENV['OBSERVABILITY_BACKUP_MAX_AGE_DAYS'] ?? 2),
        'disk_used_percent' => (int) ($_ENV['OBSERVABILITY_DISK_USED_PERCENT'] ?? 90),
        'history_retention_days' => (int) ($_ENV['OBSERVABILITY_HISTORY_RETENTION_DAYS'] ?? 90),
        'history_max_records' => (int) ($_ENV['OBSERVABILITY_HISTORY_MAX_RECORDS'] ?? 500),
    ],
    'footer_links' => [
        ['label' => 'Главная', 'url' => '/'],
        ['label' => 'Блог', 'url' => '/blog'],
        ['label' => 'Книги', 'url' => '/books'],
        ['label' => 'RSS', 'url' => '/rss'],
        ['label' => 'RSS XML', 'url' => '/rss.xml'],
    ],
    'admin_nav' => [
        ['key' => 'dashboard', 'label' => 'Дашборд', 'url' => '/admin', 'icon' => 'bi-speedometer2'],
        ['key' => 'articles', 'label' => 'Статьи', 'url' => '/admin/articles', 'icon' => 'bi-file-earmark-text'],
        ['key' => 'books', 'label' => 'Книги', 'url' => '/admin/books', 'icon' => 'bi-book'],
        ['key' => 'media', 'label' => 'Медиатека', 'url' => '/admin/media', 'icon' => 'bi-images'],
        ['key' => 'categories', 'label' => 'Категории', 'url' => '/admin/categories', 'icon' => 'bi-folder2-open'],
        ['key' => 'tags', 'label' => 'Теги', 'url' => '/admin/tags', 'icon' => 'bi-tags'],
        ['key' => 'pages', 'label' => 'Страницы', 'url' => '/admin/pages', 'icon' => 'bi-file-earmark-richtext'],
        ['key' => 'users', 'label' => 'Авторы', 'url' => '/admin/users', 'icon' => 'bi-people'],
        ['key' => 'redirects', 'label' => 'Редиректы', 'url' => '/admin/redirects', 'icon' => 'bi-signpost-split'],
        ['key' => 'settings', 'label' => 'Настройки', 'url' => '/admin/settings', 'icon' => 'bi-gear'],
        ['key' => 'system', 'label' => 'Система', 'url' => '/admin/system', 'icon' => 'bi-cpu'],
        ['key' => 'audit', 'label' => 'Журнал действий', 'url' => '/admin/audit', 'icon' => 'bi-clock-history'],
    ],
];
