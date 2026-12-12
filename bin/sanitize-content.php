<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Article;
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
$checked = 0;
$changed = 0;
$ids = [];

Article::query()->orderBy('id')->chunkById(100, static function (Collection $articles) use ($sanitizer, $apply, &$checked, &$changed, &$ids): void {
    /** @var Article $article */
    foreach ($articles as $article) {
        ++$checked;

        $content = (string) ($article->content ?? '');
        $clean = $sanitizer->sanitize($content);

        if ($clean === $content) {
            continue;
        }

        ++$changed;
        $ids[] = (int) $article->id;

        if ($apply) {
            $article->timestamps = false;
            $article->content = $clean;
            $article->save();
        }
    }
});

if ($changed === 0) {
    echo "Проверено статей: {$checked}. Опасной разметки не найдено.\n";
    exit(0);
}

if ($apply) {
    echo "Проверено статей: {$checked}. Очищено: {$changed} (ID: " . implode(', ', $ids) . ").\n";
} else {
    echo "Проверено статей: {$checked}. Требуют очистки: {$changed} (ID: " . implode(', ', $ids) . ").\n";
    echo "Запустите с --apply, чтобы сохранить изменения.\n";
}
