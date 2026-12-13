<?php

declare(strict_types=1);

namespace App\Install;

use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentSanitizer;
use Illuminate\Support\Carbon;

/**
 * Создаёт минимальный демонстрационный контент после установки.
 */
final class DemoContent
{
    public function seed(User $author, ContentSanitizer $sanitizer): Article
    {
        $categories = [
            'php' => Category::query()->firstOrCreate(
                ['slug' => 'php'],
                [
                    'name' => 'PHP',
                    'description' => 'Язык, фреймворки и практики современного PHP.',
                    'sort_order' => 10,
                ],
            ),
            'arhitektura' => Category::query()->firstOrCreate(
                ['slug' => 'arhitektura'],
                [
                    'name' => 'Архитектура',
                    'description' => 'Слои, зависимости и проектирование приложений.',
                    'sort_order' => 20,
                ],
            ),
            'instrumenty' => Category::query()->firstOrCreate(
                ['slug' => 'instrumenty'],
                [
                    'name' => 'Инструменты',
                    'description' => 'Редакторы, терминал, отладка и автоматизация.',
                    'sort_order' => 30,
                ],
            ),
        ];

        $tags = [
            'php' => Tag::query()->firstOrCreate(
                ['slug' => 'php'],
                ['name' => 'PHP', 'description' => 'Материалы о PHP.'],
            ),
            'bezopasnost' => Tag::query()->firstOrCreate(
                ['slug' => 'bezopasnost'],
                ['name' => 'Безопасность', 'description' => 'Защита приложений и данных.'],
            ),
            'mysql' => Tag::query()->firstOrCreate(
                ['slug' => 'mysql'],
                ['name' => 'MySQL', 'description' => 'Базы данных и запросы.'],
            ),
        ];

        $article = Article::query()->firstOrCreate(
            ['slug' => 'dobro-pozhalovat-v-blog'],
            [
                'author_id' => $author->id,
                'title' => 'Добро пожаловать в блог',
                'excerpt' => 'Демонстрационная статья, созданная установщиком. Её можно отредактировать или удалить.',
                'content' => $sanitizer->sanitize($this->content()),
                'cover_path' => null,
                'status' => ArticleStatus::Published,
                'published_at' => Carbon::now()->subMinute(),
            ],
        );

        $article->categories()->syncWithoutDetaching([$categories['php']->id]);
        $article->tags()->syncWithoutDetaching([
            $tags['php']->id,
            $tags['bezopasnost']->id,
            $tags['mysql']->id,
        ]);

        return $article;
    }

    private function content(): string
    {
        $code = htmlspecialchars("<?php\necho 'Hello, world!';", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
            <p>Это первая статья на вашем сайте. Она создана автоматически, чтобы проверить работу главной страницы, списка статей и админки.</p>
            <h2>Что уже работает</h2>
            <ul>
                <li>публичные страницы блога, категорий и тегов;</li>
                <li>RSS-лента и карта сайта;</li>
                <li>вход в админку и загрузка изображений.</li>
            </ul>
            <pre class="language-php"><code>{$code}</code></pre>
            <p>Откройте админку, отредактируйте эту запись или удалите её и начните писать своё.</p>
            HTML;
    }
}
