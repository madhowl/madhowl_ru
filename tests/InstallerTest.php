<?php

declare(strict_types=1);

namespace Tests;

use App\Install\DatabaseConfig;
use App\Install\Installer;
use App\Install\InstallException;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserRole;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-install-' . bin2hex(random_bytes(6));
        mkdir($this->basePath . '/storage', 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->basePath)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($this->basePath);
    }

    public function testInstallCreatesEnvSchemaAdminAndDemoContent(): void
    {
        file_put_contents($this->basePath . '/storage/install.key', 'test-key');
        $installer = new Installer($this->basePath);

        $user = $installer->install($this->options());

        self::assertInstanceOf(User::class, $user);
        self::assertSame('admin@example.com', $user->email);
        self::assertSame(UserRole::Admin, $user->role);
        self::assertTrue($user->isAdmin());
        self::assertTrue($installer->isInstalled());
        self::assertFileExists($this->basePath . '/storage/installed.lock');
        self::assertFileDoesNotExist($this->basePath . '/storage/install.key');

        $lock = $installer->lockData();
        self::assertSame('sqlite', $lock['driver'] ?? null);
        self::assertTrue($lock['demo_content'] ?? false);

        $values = Dotenv::createArrayBacked($this->basePath)->load();
        self::assertSame('sqlite', $values['DB_CONNECTION']);
        self::assertSame('https://example.com', $values['APP_URL']);
        self::assertSame('Мой блог', $values['SITE_NAME']);
        self::assertSame('31536000', $values['HSTS_MAX_AGE']);
        self::assertSame('false', $values['APP_DEBUG']);
        self::assertArrayNotHasKey('ADMIN_PASSWORD', $values);

        self::assertSame(3, Category::query()->count());
        self::assertSame(3, Tag::query()->count());

        $article = Article::query()->where('slug', 'dobro-pozhalovat-v-blog')->first();
        self::assertInstanceOf(Article::class, $article);
        self::assertSame(ArticleStatus::Published, $article->status);
        self::assertNotNull($article->published_at);
        self::assertSame(1, $article->categories()->count());
        self::assertSame(3, $article->tags()->count());
        self::assertStringContainsString('<pre class="language-php">', (string) $article->content);
        self::assertStringNotContainsString('<script', (string) $article->content);
    }

    public function testSecondInstallIsRejected(): void
    {
        $installer = new Installer($this->basePath);
        $installer->install($this->options());

        $this->expectException(InstallException::class);
        $this->expectExceptionMessage('Установка уже завершена');

        $installer->install($this->options());
    }

    public function testExistingTablesAreRejected(): void
    {
        $installer = new Installer($this->basePath);
        $installer->install($this->options());

        @unlink($this->basePath . '/storage/installed.lock');

        $this->expectException(InstallException::class);
        $this->expectExceptionMessage('уже есть таблицы');

        $installer->install($this->options());
    }

    /**
     * @return array{
     *     site_name: string,
     *     site_author: string,
     *     site_description: string,
     *     app_url: string,
     *     assets_base: string,
     *     demo_content: bool,
     *     admin_name: string,
     *     admin_email: string,
     *     admin_password_hash: string,
     *     db: DatabaseConfig
     * }
     */
    private function options(): array
    {
        return [
            'site_name' => 'Мой блог',
            'site_author' => 'Автор',
            'site_description' => 'Тестовый блог',
            'app_url' => 'https://example.com/',
            'assets_base' => '',
            'demo_content' => true,
            'admin_name' => 'Администратор',
            'admin_email' => 'Admin@Example.com',
            'admin_password_hash' => password_hash('Vj7#mQ2pLx9a', PASSWORD_DEFAULT),
            'db' => DatabaseConfig::fromArray([
                'driver' => 'sqlite',
                'database' => $this->basePath . '/storage/test.sqlite',
            ]),
        ];
    }
}
