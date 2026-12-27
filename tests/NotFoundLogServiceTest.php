<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Logger;
use App\Core\Schema;
use App\Models\NotFoundLog;
use App\Repositories\NotFoundLogRepository;
use App\Services\NotFoundLogService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;

final class NotFoundLogServiceTest extends TestCase
{
    private NotFoundLogService $service;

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

        $this->service = new NotFoundLogService(new NotFoundLogRepository());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testRecordsOnlyGetAndHeadForNonStaticPathsAndAggregatesHits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00 UTC'));

        $first = $this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/missing-page?secret=token'));
        self::assertNotNull($first);
        self::assertSame('/missing-page', $first->path);
        self::assertSame(1, $first->hits);
        self::assertSame('2026-12-21 10:00:00', $first->last_seen_at?->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:05:00 UTC'));

        $head = $this->service->recordRequest(new ServerRequest(method: 'HEAD', uri: '/missing-page/'));
        self::assertNotNull($head);
        self::assertSame('/missing-page', $head->path);
        self::assertSame(2, $head->hits);
        self::assertSame('2026-12-21 10:05:00', $head->last_seen_at?->format('Y-m-d H:i:s'));

        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'POST', uri: '/missing-page')));
        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/assets/app.css')));
        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/favicon.ico')));
        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/uploads/image.png')));
        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/missing.pdf')));
        self::assertNull($this->service->recordRequest(new ServerRequest(method: 'GET', uri: '/' . str_repeat('a', 256))));

        self::assertSame(1, NotFoundLog::query()->count());
        self::assertSame(2, (int) NotFoundLog::query()->first()?->hits);
    }

    public function testOrdersLogsAndDeletesOrClearsEntries(): void
    {
        $this->service->record('/first', Carbon::parse('2026-12-21 10:00:00 UTC'));
        $this->service->record('/second', Carbon::parse('2026-12-21 11:00:00 UTC'));
        $this->service->record('/first', Carbon::parse('2026-12-21 11:00:00 UTC'));
        $this->service->record('/third', Carbon::parse('2026-12-21 12:00:00 UTC'));

        self::assertSame(
            ['/third', '/first', '/second'],
            $this->service->all()->map(static fn(NotFoundLog $log): string => (string) $log->path)->all()
        );

        $second = NotFoundLog::query()->where('path', '/second')->first();
        self::assertNotNull($second);
        self::assertSame((int) $second->id, $this->service->find((int) $second->id)?->id);

        $this->service->delete($second);
        self::assertNull($this->service->find((int) $second->id));
        self::assertSame(2, $this->service->clear());
        self::assertCount(0, $this->service->all());
    }

    public function testWriteFailureIsSwallowedAndLogged(): void
    {
        $basePath = sys_get_temp_dir() . '/mvc-not-found-log-' . bin2hex(random_bytes(6));
        mkdir($basePath, 0o775, true);

        try {
            $service = new NotFoundLogService(
                new NotFoundLogRepository(),
                new Logger($basePath),
            );

            Schema::create($this->capsule(), true);
            $this->dropNotFoundLogsTable();

            self::assertNull($service->record('/broken-path'));

            $files = glob($basePath . '/storage/logs/app-*.log') ?: [];
            self::assertCount(1, $files);
            $contents = (string) file_get_contents($files[0]);
            self::assertStringContainsString('Не удалось записать ошибку 404 в журнал', $contents);
        } finally {
            $this->removeDirectory($basePath);
        }
    }

    private function capsule(): Capsule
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

        return $capsule;
    }

    private function dropNotFoundLogsTable(): void
    {
        $connection = NotFoundLog::query()->getConnection();
        $connection->getSchemaBuilder()->dropIfExists('not_found_logs');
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
