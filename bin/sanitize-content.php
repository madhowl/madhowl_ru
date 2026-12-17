<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Article;
use App\Models\Page;
use App\Services\ContentSanitizer;
use Dotenv\Dotenv;
use Illuminate\Database\Eloquent\Collection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$options = getopt('', ['apply', 'dry-run']);

if (isset($options['apply']) && isset($options['dry-run'])) {
    fwrite(STDERR, "Укажите что-то одно: --apply или --dry-run.\n");
    exit(1);
}

$apply = isset($options['apply']);

Database::boot($basePath);

$sanitizer = new ContentSanitizer();

/** @var array{checked: int, changed: int, ids: list<int>} $articleStats */
$articleStats = ['checked' => 0, 'changed' => 0, 'ids' => []];

Article::query()->orderBy('id')->chunkById(
    100,
    static function (Collection $batch) use ($sanitizer, $apply, &$articleStats): void {
        /** @var Article $article */
        foreach ($batch as $article) {
            ++$articleStats['checked'];

            $content = (string) ($article->content ?? '');
            $clean = $sanitizer->sanitize($content);

            if ($clean === $content) {
                continue;
            }

            ++$articleStats['changed'];
            $articleStats['ids'][] = (int) $article->id;

            if ($apply) {
                $article->timestamps = false;
                $article->content = $clean;
                $article->save();
            }
        }
    },
);

/** @var array{checked: int, changed: int, ids: list<int>} $pageStats */
$pageStats = ['checked' => 0, 'changed' => 0, 'ids' => []];

Page::query()->orderBy('id')->chunkById(
    100,
    static function (Collection $batch) use ($sanitizer, $apply, &$pageStats): void {
        /** @var Page $page */
        foreach ($batch as $page) {
            ++$pageStats['checked'];

            $content = (string) ($page->content ?? '');
            $clean = $sanitizer->sanitize($content);

            if ($clean === $content) {
                continue;
            }

            ++$pageStats['changed'];
            $pageStats['ids'][] = (int) $page->id;

            if ($apply) {
                $page->timestamps = false;
                $page->content = $clean;
                $page->save();
            }
        }
    },
);

$checked = $articleStats['checked'] + $pageStats['checked'];
$changed = $articleStats['changed'] + $pageStats['changed'];

if ($changed === 0) {
    echo "Проверено записей: {$checked} (статьи: {$articleStats['checked']}, страницы: {$pageStats['checked']}). Опасной разметки не найдено.\n";
    exit(0);
}

$details = [];

if ($articleStats['changed'] > 0) {
    $details[] = "статьи: {$articleStats['changed']} (ID: " . implode(', ', $articleStats['ids']) . ')';
}

if ($pageStats['changed'] > 0) {
    $details[] = "страницы: {$pageStats['changed']} (ID: " . implode(', ', $pageStats['ids']) . ')';
}

if ($apply) {
    echo "Проверено записей: {$checked} (статьи: {$articleStats['checked']}, страницы: {$pageStats['checked']}). Очищено: {$changed} (" . implode('; ', $details) . ").\n";
} else {
    echo "Проверено записей: {$checked} (статьи: {$articleStats['checked']}, страницы: {$pageStats['checked']}). Требуют очистки: {$changed} (" . implode('; ', $details) . ").\n";
    echo "Запустите с --apply, чтобы сохранить изменения.\n";
}
