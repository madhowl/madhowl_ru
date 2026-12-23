<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\User;
use App\Models\UserRole;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\UserRepository;
use App\Security\PasswordPolicy;
use App\Services\UserService;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class UserServiceTest extends TestCase
{
    private UserService $users;
    private UserRepository $userRepository;
    private User $admin;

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

        $this->userRepository = new UserRepository();
        $this->users = new UserService(
            $this->userRepository,
            new ArticleRepository(),
            new BookRepository(),
            new PasswordPolicy(),
        );

        $this->admin = $this->users->create('Администратор', 'admin@example.com', 'Vj7#mQ2pLx9a');
    }

    public function testCreateNormalizesEmailAndHashesPassword(): void
    {
        $author = $this->users->create('  Новый Автор  ', ' New.Author@Example.COM ', 'St9#rTz2mQx7');

        self::assertSame('Новый Автор', $author->name);
        self::assertSame('new.author@example.com', $author->email);
        self::assertNotSame('St9#rTz2mQx7', $author->password_hash);
        self::assertTrue(password_verify('St9#rTz2mQx7', $author->password_hash));
        self::assertTrue($this->users->emailExists('NEW.AUTHOR@example.com'));
        self::assertFalse($this->users->emailExists('new.author@example.com', (int) $author->id));
        self::assertNotNull($this->userRepository->findByEmail('NEW.AUTHOR@EXAMPLE.COM'));
    }

    public function testAuthorsForAdminReturnsCountsIncludingTrashedContent(): void
    {
        $author = $this->users->create('Автор статей', 'writer@example.com', 'St9#rTz2mQx7');
        $emptyAuthor = $this->users->create('Свободный автор', 'empty@example.com', 'St9#rTz2mQx7');

        Article::query()->create([
            'author_id' => $author->id,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);
        $trashedArticle = Article::query()->create([
            'author_id' => $author->id,
            'title' => 'Удалённая статья',
            'slug' => 'trashed-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);
        $trashedArticle->delete();

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $author->id,
            'title' => 'Книга',
            'slug' => 'book',
            'status' => BookStatus::Draft,
            'sort_order' => 0,
        ]);
        $book->delete();

        $rows = $this->users->authorsForAdmin((int) $this->admin->id);
        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) $row['user']->id] = $row;
        }

        self::assertFalse($byId[(int) $this->admin->id]['can_delete']);
        self::assertSame('Нельзя удалить собственный аккаунт.', $byId[(int) $this->admin->id]['delete_reason']);
        self::assertSame(2, $byId[(int) $author->id]['articles_count']);
        self::assertSame(1, $byId[(int) $author->id]['books_count']);
        self::assertFalse($byId[(int) $author->id]['can_delete']);
        self::assertStringContainsString('материалами', (string) $byId[(int) $author->id]['delete_reason']);
        self::assertTrue($byId[(int) $emptyAuthor->id]['can_delete']);
        self::assertNull($byId[(int) $emptyAuthor->id]['delete_reason']);
    }

    public function testDeleteRejectsSelf(): void
    {
        try {
            $this->users->delete((int) $this->admin->id, $this->admin);
            self::fail('Ожидалось DomainException для собственного аккаунта.');
        } catch (DomainException $exception) {
            self::assertSame('Нельзя удалить собственный аккаунт.', $exception->getMessage());
        }

        self::assertNotNull($this->userRepository->findById((int) $this->admin->id));
    }

    public function testDeleteRejectsLastUser(): void
    {
        try {
            $this->users->delete(999, $this->admin);
            self::fail('Ожидалось DomainException для последнего пользователя.');
        } catch (DomainException $exception) {
            self::assertSame('Нельзя удалить последнего пользователя.', $exception->getMessage());
        }

        self::assertNotNull($this->userRepository->findById((int) $this->admin->id));
    }

    public function testDeleteRejectsAuthorWithArticlesOrTrashedBooks(): void
    {
        $withArticle = $this->users->create('Автор статьи', 'article@example.com', 'St9#rTz2mQx7');
        $withBook = $this->users->create('Автор книги', 'book@example.com', 'St9#rTz2mQx7');

        Article::query()->create([
            'author_id' => $withArticle->id,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $withBook->id,
            'title' => 'Книга',
            'slug' => 'book',
            'status' => BookStatus::Draft,
            'sort_order' => 0,
        ]);
        $book->delete();

        foreach ([$withArticle, $withBook] as $author) {
            try {
                $this->users->delete((int) $this->admin->id, $author);
                self::fail('Ожидалось DomainException для автора с материалами.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('Нельзя удалить автора с материалами', $exception->getMessage());
            }

            self::assertNotNull($this->userRepository->findById((int) $author->id));
        }
    }

    public function testDeleteRemovesAuthorWithoutContent(): void
    {
        $author = $this->users->create('Свободный автор', 'empty@example.com', 'St9#rTz2mQx7');

        $this->users->delete((int) $this->admin->id, $author);

        self::assertNull($this->userRepository->findById((int) $author->id));
    }

    public function testUpdateProfileChangesDataAndPasswordAfterCurrentPasswordCheck(): void
    {
        $hashBefore = $this->admin->password_hash;

        try {
            $this->users->updateProfile(
                $this->admin,
                'Новое имя',
                'new@example.com',
                'wrong-password',
                'St9#rTz2mQx7',
            );
            self::fail('Ожидалось DomainException при неверном текущем пароле.');
        } catch (DomainException $exception) {
            self::assertSame('Текущий пароль указан неверно.', $exception->getMessage());
        }

        $stored = $this->userRepository->findById((int) $this->admin->id);
        self::assertSame('Администратор', $stored?->name);
        self::assertSame('admin@example.com', $stored?->email);
        self::assertSame($hashBefore, $stored?->password_hash);

        $changed = $this->users->updateProfile(
            $this->admin,
            'Новое имя',
            'New@Example.com',
            'Vj7#mQ2pLx9a',
            'St9#rTz2mQx7',
        );

        self::assertTrue($changed);
        self::assertSame('Новое имя', $this->admin->name);
        self::assertSame('new@example.com', $this->admin->email);
        self::assertTrue(password_verify('St9#rTz2mQx7', $this->admin->password_hash));

        $again = $this->users->updateProfile($this->admin, 'Имя без пароля', 'plain@example.com', '');
        $reloaded = $this->userRepository->findById((int) $this->admin->id);

        self::assertFalse($again);
        self::assertSame('Имя без пароля', $reloaded?->name);
        self::assertSame('plain@example.com', $reloaded?->email);
        self::assertTrue(password_verify('St9#rTz2mQx7', (string) $reloaded?->password_hash));
    }

    public function testUpdateCanKeepOrReplacePassword(): void
    {
        $author = $this->users->create('Автор', 'author@example.com', 'St9#rTz2mQx7');
        $hash = $author->password_hash;

        $this->users->update($author, 'Обновлённый автор', 'updated@example.com');
        $reloaded = $this->userRepository->findById((int) $author->id);

        self::assertSame('Обновлённый автор', $reloaded?->name);
        self::assertSame('updated@example.com', $reloaded?->email);
        self::assertSame($hash, $reloaded?->password_hash);

        $this->users->update($reloaded ?? $author, 'Обновлённый автор', 'updated@example.com', 'Nw8$kPq3vRt5');
        $withNewPassword = $this->userRepository->findById((int) $author->id);

        self::assertTrue(password_verify('Nw8$kPq3vRt5', (string) $withNewPassword?->password_hash));
    }

    public function testContentCountsAndPasswordErrors(): void
    {
        $author = $this->users->create('Автор', 'author@example.com', 'St9#rTz2mQx7');

        $article = Article::query()->create([
            'author_id' => $author->id,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);
        $article->delete();

        Book::query()->create([
            'type' => BookType::Textbook,
            'author_id' => $author->id,
            'title' => 'Учебник',
            'slug' => 'textbook',
            'status' => BookStatus::Draft,
            'sort_order' => 0,
            'published_at' => Carbon::now(),
        ]);

        self::assertSame(['articles' => 1, 'books' => 1], $this->users->contentCounts($author));
        self::assertNotSame([], $this->users->passwordErrors('short', 'author@example.com', 'Автор'));
    }

    public function testRoleCreateUpdateAndLastAdminProtection(): void
    {
        $editor = $this->users->create('Редактор', 'editor@example.com', 'St9#rTz2mQx7', UserRole::Editor);

        self::assertFalse($editor->isAdmin());
        self::assertSame(UserRole::Editor, $editor->role);
        self::assertSame('Редактор', $editor->roleLabel());
        self::assertSame(UserRole::Editor, $this->userRepository->findById((int) $editor->id)?->role);

        try {
            $this->users->update($this->admin, 'Администратор', 'admin@example.com', null, UserRole::Editor);
            self::fail('Ожидалось DomainException при понижении последнего администратора.');
        } catch (DomainException $exception) {
            self::assertSame('Нельзя понизить последнего администратора.', $exception->getMessage());
        }

        self::assertTrue($this->userRepository->findById((int) $this->admin->id)?->isAdmin());

        $secondAdmin = $this->users->create('Второй администратор', 'second@example.com', 'St9#rTz2mQx7', UserRole::Admin);
        $this->users->update($this->admin, 'Первый редактор', 'first@example.com', null, UserRole::Editor);

        self::assertFalse($this->userRepository->findById((int) $this->admin->id)?->isAdmin());

        try {
            $this->users->delete((int) $editor->id, $secondAdmin);
            self::fail('Ожидалось DomainException при удалении последнего администратора.');
        } catch (DomainException $exception) {
            self::assertSame('Нельзя удалить последнего администратора.', $exception->getMessage());
        }

        self::assertNotNull($this->userRepository->findById((int) $secondAdmin->id));

        $rows = $this->users->authorsForAdmin((int) $this->admin->id);
        $labels = [];

        foreach ($rows as $row) {
            $labels[(int) $row['user']->id] = $row['role_label'];
        }

        self::assertSame('Редактор', $labels[(int) $this->admin->id]);
        self::assertSame('Администратор', $labels[(int) $secondAdmin->id]);

        $this->users->update($editor, 'Редактор', 'editor@example.com', null, UserRole::Admin);
        $this->users->delete((int) $editor->id, $secondAdmin);

        self::assertNull($this->userRepository->findById((int) $secondAdmin->id));
    }
}
