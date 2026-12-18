<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\RssController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Schema;
use App\Core\Session;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\PageRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\SettingsService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class RssFeedTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig = [
        'name' => 'MADHOWL',
        'author' => 'madhowl.ru',
        'description' => 'Блог о разработке',
        'url' => 'https://example.com',
        'assets_base' => '',
    ];

    /** @var array<string, mixed> */
    private array $config;
    private int $userId;

    protected function setUp(): void
    {
        $this->config = require dirname(__DIR__) . '/config/site.php';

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
            'name' => 'Михаил',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;

        Category::query()->create(['name' => 'PHP', 'slug' => 'php']);
        Tag::query()->create(['name' => 'Laravel', 'slug' => 'laravel']);
    }

    public function testFeedIsValidXmlAndEscapesContent(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'));

        $xml = $twig->render('rss/feed.xml.twig', [
            'site_url' => 'https://example.com',
            'site_name' => 'A & B',
            'site_description' => 'Test <description>',
            'items' => [[
                'title' => 'PHP & XML <test>',
                'url' => 'https://example.com/post/test',
                'guid' => 'https://example.com/post/test',
                'description' => 'Text & <tags>',
                'author' => 'Автор',
                'date' => date(DATE_RSS),
            ]],
            'last_build_date' => date(DATE_RSS),
        ]);

        $feed = simplexml_load_string($xml);

        self::assertNotFalse($feed);
        self::assertStringContainsString(
            '<atom:link href="https://example.com/rss.xml" rel="self" type="application/rss+xml"/>',
            $xml,
        );
        self::assertSame('A & B', (string) $feed->channel->title);
        self::assertSame('PHP & XML <test>', (string) $feed->channel->item->title);
        self::assertSame('Text & <tags>', (string) $feed->channel->item->description);
    }

    public function testRssFeedIncludesPublishedArticlesBooksAndChapters(): void
    {
        $this->article('rss-article', 'Статья RSS', 'Кратко о статье', '<p>Текст статьи</p>', ArticleStatus::Published, Carbon::now()->subDays(1));
        $this->article('rss-draft', 'Черновик RSS', null, '<p>Черновик</p>', ArticleStatus::Draft, null);
        $this->article('rss-future', 'Будущая RSS статья', null, '<p>Будущая</p>', ArticleStatus::Published, Carbon::now()->addDay());

        $book = $this->book('rss-book', 'Книга RSS', BookType::Textbook, BookStatus::Published, Carbon::now()->subDays(2));
        $book->annotation = 'Аннотация книги RSS';
        $book->save();
        $chapter = $this->chapter($book->id, 'rss-chapter', 'Глава RSS', '<p>Текст главы RSS</p>');
        $chapter->forceFill(['created_at' => Carbon::now()->subHour()])->save();

        $trashedChapter = $this->chapter($book->id, 'rss-trashed-chapter', 'Удалённая глава RSS', '<p>Текст</p>');
        $trashedChapter->delete();

        $draftBook = $this->book('rss-draft-book', 'Черновик книги RSS', BookType::Book, BookStatus::Draft, null);
        $this->chapter($draftBook->id, 'rss-draft-chapter', 'Глава черновика RSS', '<p>Текст</p>');

        $futureBook = $this->book('rss-future-book', 'Будущая книга RSS', BookType::Book, BookStatus::Published, Carbon::now()->addDay());
        $this->chapter($futureBook->id, 'rss-future-chapter', 'Глава будущей книги RSS', '<p>Текст</p>');

        $archivedBook = $this->book('rss-archived-book', 'Архивная книга RSS', BookType::Book, BookStatus::Archived, Carbon::now()->subDay());
        $this->chapter($archivedBook->id, 'rss-archived-chapter', 'Глава архива RSS', '<p>Текст</p>');

        $deletedBook = $this->book('rss-deleted-book', 'Удалённая книга RSS', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($deletedBook->id, 'rss-deleted-chapter', 'Глава удалённой книги RSS', '<p>Текст</p>');
        $deletedBook->delete();

        $xmlResponse = $this->controller()->show(new ServerRequest(method: 'GET', uri: '/rss.xml'));
        $xml = (string) $xmlResponse->getBody();
        $feed = simplexml_load_string($xml);

        self::assertSame(200, $xmlResponse->getStatusCode());
        self::assertSame('application/rss+xml; charset=UTF-8', $xmlResponse->getHeaderLine('Content-Type'));
        self::assertNotFalse($feed);
        self::assertCount(3, $feed->channel->item);

        $items = [];
        foreach ($feed->channel->item as $item) {
            $items[] = [
                'title' => (string) $item->title,
                'url' => (string) $item->link,
                'guid' => (string) $item->guid,
                'description' => (string) $item->description,
                'author' => (string) $item->author,
            ];
        }

        self::assertSame(['Глава RSS', 'Статья RSS', 'Книга RSS'], array_column($items, 'title'));
        self::assertSame([
            'https://example.com/books/rss-book/chapters/rss-chapter',
            'https://example.com/post/rss-article',
            'https://example.com/books/rss-book',
        ], array_column($items, 'url'));
        self::assertSame(array_column($items, 'url'), array_column($items, 'guid'));
        self::assertCount(3, array_unique(array_column($items, 'guid')));
        self::assertSame('Текст главы RSS', $items[0]['description']);
        self::assertSame('Кратко о статье', $items[1]['description']);
        self::assertSame('Аннотация книги RSS', $items[2]['description']);
        self::assertSame('Михаил', $items[0]['author']);

        foreach ([
            'Черновик RSS',
            'Будущая RSS статья',
            'Удалённая глава RSS',
            'Черновик книги RSS',
            'Глава черновика RSS',
            'Будущая книга RSS',
            'Глава будущей книги RSS',
            'Архивная книга RSS',
            'Глава архива RSS',
            'Удалённая книга RSS',
            'Глава удалённой книги RSS',
        ] as $hidden) {
            self::assertStringNotContainsString($hidden, $xml);
        }

        $pageResponse = $this->controller()->page(new ServerRequest(method: 'GET', uri: '/rss'));
        $pageBody = (string) $pageResponse->getBody();

        self::assertSame(200, $pageResponse->getStatusCode());
        self::assertStringContainsString('href="/post/rss-article"', $pageBody);
        self::assertStringContainsString('href="/books/rss-book"', $pageBody);
        self::assertStringContainsString('href="/books/rss-book/chapters/rss-chapter"', $pageBody);
        self::assertStringContainsString('Статья', $pageBody);
        self::assertStringContainsString('Книга', $pageBody);
        self::assertStringContainsString('Глава', $pageBody);
        self::assertStringContainsString('Кратко о статье', $pageBody);
        self::assertStringNotContainsString('Черновик RSS', $pageBody);
        self::assertStringNotContainsString('Удалённая глава RSS', $pageBody);
    }

    public function testRssFeedIsLimitedToTwentyNewestItems(): void
    {
        for ($index = 1; $index <= 19; $index++) {
            $this->article(
                'limit-' . $index,
                'Материал ' . $index,
                null,
                '<p>Текст</p>',
                ArticleStatus::Published,
                Carbon::now()->subMinutes($index + 10),
            );
        }

        $book = $this->book('limit-book', 'Самая старая книга', BookType::Book, BookStatus::Published, Carbon::now()->subDays(2));
        $book->annotation = 'Аннотация';
        $book->save();
        $chapter = $this->chapter($book->id, 'limit-chapter', 'Новая глава', '<p>Текст главы</p>');
        $chapter->forceFill(['created_at' => Carbon::now()->subMinute()])->save();

        $response = $this->controller()->show(new ServerRequest(method: 'GET', uri: '/rss.xml'));
        $feed = simplexml_load_string((string) $response->getBody());

        self::assertNotFalse($feed);
        self::assertCount(20, $feed->channel->item);
        self::assertSame('Новая глава', (string) $feed->channel->item[0]->title);
        self::assertStringNotContainsString('Самая старая книга', (string) $response->getBody());
    }

    private function controller(): RssController
    {
        return new RssController(
            new ArticleRepository(),
            new BookRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
            new SettingsService(new SettingsRepository(), new PageRepository(), $this->siteConfig),
        );
    }

    private function frontView(): FrontView
    {
        $session = new Session();
        $flash = new Flash($session);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $twig->addGlobal('site', $this->siteConfig);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', 'Блог о разработке');
        $twig->addGlobal('nav', $this->config['nav']);
        $twig->addGlobal('socials', []);
        $twig->addGlobal('contacts', []);
        $twig->addGlobal('footer_pages', []);
        $twig->addGlobal('footer_links', $this->config['footer_links']);
        $twig->addGlobal('admin_nav', $this->config['admin_nav']);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', (new Csrf($session))->token());
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', $flash);
        $twig->addGlobal('current_user', null);

        return new FrontView($twig);
    }

    private function article(
        string $slug,
        string $title,
        ?string $excerpt,
        string $content,
        ArticleStatus $status,
        ?Carbon $publishedAt,
    ): Article {
        return Article::query()->create([
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => $excerpt,
            'content' => $content,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function book(string $slug, string $title, BookType $type, BookStatus $status, ?Carbon $publishedAt): Book
    {
        return Book::query()->create([
            'type' => $type,
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function chapter(int $bookId, string $slug, string $title, string $content): BookChapter
    {
        return BookChapter::query()->create([
            'book_id' => $bookId,
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'sort_order' => 1,
        ]);
    }
}
