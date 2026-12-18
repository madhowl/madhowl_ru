<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Services\MediaReferenceService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class MediaReferenceServiceTest extends TestCase
{
    private MediaReferenceService $references;
    private int $userId;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);

        $user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;

        $this->references = new MediaReferenceService(new ArticleRepository(), new BookRepository());
    }

    public function testUsagesIncludeArticlesBooksAndTrashedChapters(): void
    {
        $cover = 'images/posts/books/shared-cover.jpg';
        $inline = 'uploads/editor/shared.png';

        $article = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p><img src="/' . $inline . '"></p>',
            'cover_path' => $cover,
            'status' => ArticleStatus::Published,
        ]);

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Книга',
            'slug' => 'book',
            'cover_path' => $cover,
            'status' => BookStatus::Published,
        ]);
        $activeChapter = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Активная глава',
            'slug' => 'active',
            'content' => '<p><img src="/' . $inline . '"></p>',
            'sort_order' => 1,
        ]);
        $trashedChapter = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Удалённая глава',
            'slug' => 'trashed',
            'content' => '<p><img src="/' . $inline . '"></p>',
            'sort_order' => 2,
        ]);
        $trashedChapter->delete();

        $trashedBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Удалённая книга',
            'slug' => 'trashed-book',
            'cover_path' => $cover,
            'status' => BookStatus::Draft,
        ]);
        $trashedBook->delete();

        self::assertSame(3, $this->references->countUsages('covers', $cover));
        self::assertSame(0, $this->references->countUsages('editor', $cover));
        self::assertSame(3, $this->references->countUsages('editor', $inline));
        self::assertSame(3, $this->references->countUsages('covers', $inline));
        self::assertSame(
            [$cover => 3, $inline => 3, 'missing.png' => 0],
            $this->references->usageMap('covers', [$cover, $inline, 'missing.png']),
        );
        self::assertSame(
            [$cover => 0, $inline => 3, 'missing.png' => 0],
            $this->references->usageMap('editor', [$cover, $inline, 'missing.png']),
        );
        self::assertSame(0, $this->references->rewriteFolderPrefix('editor', 'images/posts', 'images/new'));

        self::assertSame(3, $this->references->rewriteFolderPrefix('covers', 'images/posts', 'images/new'));
        self::assertSame('images/new/books/shared-cover.jpg', Article::query()->find($article->id)?->cover_path);
        self::assertSame('images/new/books/shared-cover.jpg', Book::query()->find($book->id)?->cover_path);
        self::assertSame('images/new/books/shared-cover.jpg', Book::withTrashed()->find($trashedBook->id)?->cover_path);

        self::assertSame(
            3,
            $this->references->rewriteFileReferences('editor', $inline, 'uploads/editor/moved.png'),
        );
        self::assertStringContainsString('uploads/editor/moved.png', (string) Article::query()->find($article->id)?->content);
        self::assertStringContainsString('uploads/editor/moved.png', (string) BookChapter::query()->find($activeChapter->id)?->content);
        self::assertStringContainsString('uploads/editor/moved.png', (string) BookChapter::withTrashed()->find($trashedChapter->id)?->content);

        $newCover = 'images/new/books/shared-cover.jpg';
        self::assertSame(
            3,
            $this->references->rewriteFileReferences('covers', $newCover, 'images/posts/book-cover.jpg'),
        );
        self::assertSame('images/posts/book-cover.jpg', Book::withTrashed()->find($trashedBook->id)?->cover_path);
        self::assertSame('images/posts/book-cover.jpg', Article::query()->find($article->id)?->cover_path);
        self::assertSame('images/posts/book-cover.jpg', Book::query()->find($book->id)?->cover_path);
    }
}
