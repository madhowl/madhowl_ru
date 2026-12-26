<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Repositories\PageRepository;
use App\Repositories\SettingsRepository;
use App\Services\SettingsService;
use App\Services\SystemHealthService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class SystemHealthServiceTest extends TestCase
{
    private SettingsService $settingsService;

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

        $this->settingsService = new SettingsService(
            new SettingsRepository(),
            new PageRepository(),
            [
                'name' => 'Тест',
                'author' => 'Автор',
                'description' => 'Описание',
                'observability' => [
                    'backup_max_age_days' => 2,
                    'disk_used_percent' => 90,
                ],
            ],
        );
    }

    public function testHealthyOverviewProducesNoNotifications(): void
    {
        $now = Carbon::parse('2026-12-27 12:00:00 UTC');
        $health = $this->healthService()->evaluate($this->overview($now), $now);

        self::assertSame(SystemHealthService::LEVEL_OK, $health['level']);
        self::assertSame('Всё в порядке', $health['level_label']);
        self::assertSame(0, $health['count']);
        self::assertSame(0, $health['critical_count']);
        self::assertSame(0, $health['warning_count']);
        self::assertSame([], $health['items']);
        self::assertSame([
            'backup_max_age_days' => 2,
            'disk_used_percent' => 90,
        ], $health['thresholds']);
    }

    public function testCriticalAndWarningProblemsAreReported(): void
    {
        $now = Carbon::parse('2026-12-27 12:00:00 UTC');
        $overview = $this->overview($now);
        $overview['tasks'][0] = [
            'key' => 'backup',
            'label' => 'Резервное копирование',
            'status' => 'error',
            'message' => 'Сбой архивации',
            'command' => 'php bin/backup.php --quiet',
        ];
        $overview['tasks'][1]['status'] = 'never';
        $overview['backups']['latest']['modified_at_iso'] = $now->copy()->subDays(5)->toIso8601String();
        $overview['permissions'] = [
            ['label' => 'storage', 'path' => 'storage', 'ok' => true],
            ['label' => 'Логи', 'path' => 'storage/logs', 'ok' => false],
        ];
        $overview['permission_problems'] = 1;
        $overview['php']['missing_required'] = 1;
        $overview['php']['extensions'] = [
            ['name' => 'ZIP', 'extension' => 'zip', 'loaded' => false, 'required' => true],
            ['name' => 'EXIF', 'extension' => 'exif', 'loaded' => false, 'required' => false],
        ];
        $overview['disk']['used_percent'] = 90;
        $overview['disk']['free'] = '10 ГБ';
        $overview['disk']['total'] = '100 ГБ';

        $health = $this->healthService()->evaluate($overview, $now);

        self::assertSame(SystemHealthService::LEVEL_CRITICAL, $health['level']);
        self::assertSame(4, $health['critical_count']);
        self::assertSame(2, $health['warning_count']);
        self::assertSame(6, $health['count']);
        self::assertSame([
            'cron-error-backup',
            'permissions',
            'php-extensions',
            'disk',
            'cron-never-cleanup-media-trash',
            'backup-stale',
        ], array_column($health['items'], 'key'));

        $messages = implode("\n", array_column($health['items'], 'message'));
        self::assertStringContainsString('Сбой архивации', $messages);
        self::assertStringContainsString('Проблемных путей: 1: Логи (storage/logs)', $messages);
        self::assertStringContainsString('ZIP (zip)', $messages);
        self::assertStringNotContainsString('EXIF', $messages);
        self::assertStringContainsString('Занято 90% при пороге 90%', $messages);
        self::assertStringContainsString('Последнему архиву 5 дн. при пороге 2 дн.', $messages);
        self::assertSame('critical', $health['items'][0]['level']);
        self::assertSame('warning', $health['items'][4]['level']);
        self::assertSame('/admin/system', $health['items'][0]['url']);
    }

    public function testThresholdsComeFromSettingsAndBackupMissingIsWarning(): void
    {
        $now = Carbon::parse('2026-12-27 12:00:00 UTC');
        $this->settingsService->save([
            SettingsService::KEY_BACKUP_MAX_AGE_DAYS => '5',
            SettingsService::KEY_DISK_USED_PERCENT => '95',
        ]);

        $overview = $this->overview($now);
        $overview['backups']['latest']['modified_at_iso'] = $now->copy()->subDays(4)->toIso8601String();
        $overview['disk']['used_percent'] = 94;
        $health = $this->healthService()->evaluate($overview, $now);
        self::assertSame(SystemHealthService::LEVEL_OK, $health['level']);
        self::assertSame(0, $health['count']);
        self::assertSame(5, $health['thresholds']['backup_max_age_days']);
        self::assertSame(95, $health['thresholds']['disk_used_percent']);

        $overview['backups']['latest']['modified_at_iso'] = $now->copy()->subDays(6)->toIso8601String();
        $stale = $this->healthService()->evaluate($overview, $now);
        self::assertSame(SystemHealthService::LEVEL_WARNING, $stale['level']);
        self::assertSame(['backup-stale'], array_column($stale['items'], 'key'));
        self::assertStringContainsString('6 дн. при пороге 5 дн.', $stale['items'][0]['message']);

        $overview = $this->overview($now);
        $overview['disk']['used_percent'] = 95;
        $disk = $this->healthService()->evaluate($overview, $now);
        self::assertSame(SystemHealthService::LEVEL_CRITICAL, $disk['level']);
        self::assertSame(['disk'], array_column($disk['items'], 'key'));
        self::assertStringContainsString('при пороге 95%', $disk['items'][0]['message']);

        $overview = $this->overview($now);
        $overview['backups']['latest'] = null;
        $missing = $this->healthService()->evaluate($overview, $now);
        self::assertSame(SystemHealthService::LEVEL_WARNING, $missing['level']);
        self::assertSame(['backup-none'], array_column($missing['items'], 'key'));
        self::assertStringContainsString('php bin/backup.php --quiet', $missing['items'][0]['message']);
    }

    private function healthService(): SystemHealthService
    {
        return new SystemHealthService($this->settingsService);
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(Carbon $now): array
    {
        return [
            'php' => [
                'missing_required' => 0,
                'extensions' => [
                    ['name' => 'ZIP', 'extension' => 'zip', 'loaded' => true, 'required' => true],
                ],
            ],
            'disk' => [
                'available' => true,
                'used_percent' => 50,
                'free' => '50 ГБ',
                'total' => '100 ГБ',
            ],
            'backups' => [
                'latest' => [
                    'modified_at_iso' => $now->copy()->subDay()->toIso8601String(),
                ],
            ],
            'tasks' => [
                [
                    'key' => 'backup',
                    'label' => 'Резервное копирование',
                    'status' => 'success',
                    'message' => 'Архив создан',
                    'command' => 'php bin/backup.php --quiet',
                ],
                [
                    'key' => 'cleanup-media-trash',
                    'label' => 'Очистка корзины медиатеки',
                    'status' => 'success',
                    'message' => 'Готово',
                    'command' => 'php bin/cleanup-media-trash.php',
                ],
                [
                    'key' => 'cleanup-admin-actions',
                    'label' => 'Очистка журнала действий',
                    'status' => 'success',
                    'message' => 'Готово',
                    'command' => 'php bin/cleanup-admin-actions.php',
                ],
            ],
            'permissions' => [
                ['label' => 'storage', 'path' => 'storage', 'ok' => true],
            ],
            'permission_problems' => 0,
        ];
    }
}
