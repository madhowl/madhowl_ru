<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PDO;
use PHPUnit\Framework\TestCase;

final class BackupServiceTest extends TestCase
{
    private string $basePath;
    private string $databasePath;
    private Capsule $capsule;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-backup-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);
        $this->databasePath = $this->basePath . '/storage/database.sqlite';

        if (!is_dir(dirname($this->databasePath))) {
            mkdir(dirname($this->databasePath), 0o775, true);
        }

        touch($this->databasePath);

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        Schema::create($this->capsule, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testCreateSqliteBackupIncludesDatabaseFilesAndManifest(): void
    {
        $this->seedData();
        $this->createProjectFiles();

        $service = new BackupService($this->basePath, $this->capsule->getConnection());
        $result = $service->create('storage/backups', 7, true);

        self::assertFileExists($result['path']);
        self::assertMatchesRegularExpression('/^backup-\d{8}-\d{6}\.zip$/', $result['filename']);
        self::assertSame(BackupService::FORMAT_VERSION, $result['format_version']);
        self::assertSame('sqlite', $result['driver']);
        self::assertSame('database.sqlite', $result['database']);
        self::assertFalse($result['db_only']);
        self::assertSame(count(Schema::tables()), $result['tables']);
        self::assertSame(2, $result['rows']);
        self::assertSame(3, $result['files']);
        self::assertSame([], $result['deleted']);
        self::assertSame($this->basePath . '/storage/backups', dirname($result['path']));
        self::assertSame([], glob($this->basePath . '/storage/backups/.backup-*') ?: []);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($result['path']));
        $names = [];

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = (string) $zip->getNameIndex($i);
        }

        sort($names, SORT_STRING);

        self::assertSame([
            'database.sqlite',
            'files/public/images/cover.jpg',
            'files/public/uploads/editor/note.txt',
            'files/storage/media-meta/cover.json',
            'manifest.json',
        ], $names);

        foreach (['storage/cache/cache.txt', 'storage/logs/app.log', 'public/other.txt', '.env'] as $excluded) {
            self::assertFalse($zip->locateName($excluded) !== false, $excluded);
        }

        $manifestJson = $zip->getFromName('manifest.json');
        self::assertIsString($manifestJson);
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $manifest['format_version']);
        self::assertSame('sqlite', $manifest['driver']);
        self::assertSame('database.sqlite', $manifest['database']);
        self::assertFalse($manifest['db_only']);
        self::assertSame(count(Schema::tables()), $manifest['tables']);
        self::assertSame(2, $manifest['rows']);
        self::assertSame(3, $manifest['files']);
        self::assertIsString($manifest['created_at']);
        self::assertNotSame('', $manifest['created_at']);

        $extractedDb = $this->basePath . '/extracted.sqlite';
        self::assertIsString($zip->getFromName('database.sqlite'));
        file_put_contents($extractedDb, (string) $zip->getFromName('database.sqlite'));
        $zip->close();

        $pdo = new PDO('sqlite:' . $extractedDb);
        self::assertSame('author@example.com', $pdo->query('SELECT email FROM users LIMIT 1')->fetchColumn());
        self::assertSame('Первый пост', $pdo->query('SELECT title FROM articles LIMIT 1')->fetchColumn());
    }

    public function testDbOnlyBackupSkipsFilesAndMarksManifest(): void
    {
        $this->seedData();
        $this->createProjectFiles();

        $outputDir = $this->basePath . '/custom-output';
        $service = new BackupService($this->basePath, $this->capsule->getConnection());
        $result = $service->create($outputDir, null, false);

        self::assertFileExists($result['path']);
        self::assertTrue($result['db_only']);
        self::assertSame(0, $result['files']);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($result['path']));
        self::assertSame(2, $zip->numFiles);
        self::assertNotFalse($zip->locateName('database.sqlite'));
        self::assertNotFalse($zip->locateName('manifest.json'));
        self::assertFalse($zip->locateName('files/public/images/cover.jpg'));

        $manifestJson = $zip->getFromName('manifest.json');
        self::assertIsString($manifestJson);
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($manifest['db_only']);
        self::assertSame(0, $manifest['files']);
        $zip->close();
    }

    public function testRotationKeepsNewestArchivesAndIgnoresOtherFiles(): void
    {
        $this->seedData();
        $outputDir = $this->basePath . '/storage/backups';
        mkdir($outputDir, 0o775, true);

        foreach ([
            'backup-20250101-000000.zip',
            'backup-20250102-000000.zip',
            'backup-20250103-000000.zip',
        ] as $name) {
            file_put_contents($outputDir . '/' . $name, 'old');
        }

        file_put_contents($outputDir . '/other.zip', 'other');
        file_put_contents($outputDir . '/backup-20250104-000000.zip.part', 'partial');

        $service = new BackupService($this->basePath, $this->capsule->getConnection());
        $result = $service->create($outputDir, 2, false);

        self::assertSame([
            'backup-20250101-000000.zip',
            'backup-20250102-000000.zip',
        ], $result['deleted']);

        $remaining = array_map('basename', glob($outputDir . '/backup-*.zip') ?: []);
        sort($remaining, SORT_STRING);

        self::assertSame([
            'backup-20250103-000000.zip',
            $result['filename'],
        ], $remaining);
        self::assertFileExists($outputDir . '/other.zip');
        self::assertFileExists($outputDir . '/backup-20250104-000000.zip.part');
    }

    public function testCreateRejectsNonPositiveKeep(): void
    {
        $service = new BackupService($this->basePath, $this->capsule->getConnection());

        $this->expectException(\InvalidArgumentException::class);

        $service->create('storage/backups', 0, false);
    }

    private function seedData(): void
    {
        $author = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        Article::query()->create([
            'author_id' => $author->id,
            'title' => 'Первый пост',
            'slug' => 'first-post',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
    }

    private function createProjectFiles(): void
    {
        foreach ([
            'public/images',
            'public/uploads/editor',
            'storage/media-meta',
            'storage/cache',
            'storage/logs',
        ] as $directory) {
            mkdir($this->basePath . '/' . $directory, 0o775, true);
        }

        file_put_contents($this->basePath . '/public/images/cover.jpg', 'image-content');
        file_put_contents($this->basePath . '/public/uploads/editor/note.txt', 'upload-content');
        file_put_contents($this->basePath . '/storage/media-meta/cover.json', '{"alt":"Обложка"}');
        file_put_contents($this->basePath . '/storage/cache/cache.txt', 'cache');
        file_put_contents($this->basePath . '/storage/logs/app.log', 'log');
        file_put_contents($this->basePath . '/public/other.txt', 'other');
        file_put_contents($this->basePath . '/.env', 'DB_PASSWORD=secret');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
