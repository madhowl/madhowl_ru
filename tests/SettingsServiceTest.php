<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Page;
use App\Repositories\PageRepository;
use App\Repositories\SettingsRepository;
use App\Services\SettingsService;
use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SettingsServiceTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig = [
        'name' => 'MADHOWL',
        'author' => 'madhowl.ru',
        'description' => 'Блог о разработке',
        'url' => 'https://example.com',
        'socials' => [
            ['label' => 'Telegram', 'url' => 'https://t.me/example', 'icon' => 'bi-telegram'],
        ],
    ];

    private SettingsService $service;

    protected function setUp(): void
    {
        $this->bootSchema();
        $this->service = new SettingsService(
            new SettingsRepository(),
            new PageRepository(),
            $this->siteConfig,
        );
    }

    public function testDefaultsComeFromConfigWhenDatabaseIsEmpty(): void
    {
        self::assertSame([
            'name' => 'MADHOWL',
            'author' => 'madhowl.ru',
            'description' => 'Блог о разработке',
            'url' => 'https://example.com',
            'assets_base' => '',
        ], $this->service->site());
        self::assertSame(['email' => '', 'text' => ''], $this->service->contacts());
        self::assertSame(
            [['label' => 'Telegram', 'url' => 'https://t.me/example', 'icon' => 'bi-telegram']],
            $this->service->socials()
        );
    }

    public function testSaveOverridesValuesAndRefreshesCache(): void
    {
        $contactEmail = $this->service->contacts()['email'];
        self::assertSame('', $contactEmail);

        $socials = json_encode([
            ['label' => 'GitHub', 'url' => 'https://github.com/example', 'icon' => 'bi-github'],
            ['label' => 'Почта', 'url' => 'mailto:hello@example.com', 'icon' => ''],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->service->save([
            SettingsService::KEY_SITE_NAME => 'Новое имя',
            SettingsService::KEY_SITE_AUTHOR => 'Новый автор',
            SettingsService::KEY_SITE_DESCRIPTION => 'Новое описание',
            SettingsService::KEY_CONTACT_EMAIL => 'hello@example.com',
            SettingsService::KEY_CONTACT_TEXT => 'Пишите, отвечу.',
            SettingsService::KEY_SOCIALS => $socials,
        ]);

        self::assertSame('Новое имя', $this->service->site()['name']);
        self::assertSame('Новый автор', $this->service->site()['author']);
        self::assertSame('Новое описание', $this->service->site()['description']);
        self::assertSame(
            ['email' => 'hello@example.com', 'text' => 'Пишите, отвечу.'],
            $this->service->contacts()
        );
        self::assertSame([
            ['label' => 'GitHub', 'url' => 'https://github.com/example', 'icon' => 'bi-github'],
            ['label' => 'Почта', 'url' => 'mailto:hello@example.com', 'icon' => 'bi-link-45deg'],
        ], $this->service->socials());

        $fresh = new SettingsService(new SettingsRepository(), new PageRepository(), $this->siteConfig);
        self::assertSame('Новое имя', $fresh->site()['name']);
        self::assertSame('Пишите, отвечу.', $fresh->contacts()['text']);
        self::assertSame('hello@example.com', $fresh->formValues()[SettingsService::KEY_CONTACT_EMAIL]);
    }

    public function testEmptyStoredValueFallsBackToConfig(): void
    {
        (new SettingsRepository())->saveMany([
            SettingsService::KEY_SITE_NAME => '',
            SettingsService::KEY_SITE_DESCRIPTION => '   ',
        ]);

        self::assertSame('MADHOWL', $this->service->site()['name']);
        self::assertSame('Блог о разработке', $this->service->site()['description']);
    }

    public function testFooterPagesOnlyIncludeEnabledPages(): void
    {
        Page::query()->create(['title' => 'О проекте', 'slug' => 'about', 'show_in_footer' => true, 'sort_order' => 1]);
        Page::query()->create(['title' => 'Скрытая', 'slug' => 'hidden', 'show_in_footer' => false, 'sort_order' => 0]);

        $pages = $this->service->footerPages();

        self::assertCount(1, $pages);
        self::assertSame('about', $pages[0]->slug);
    }

    public function testObservabilityThresholdsUseConfigAndSettingsWithFallback(): void
    {
        $config = $this->siteConfig + [
            'observability' => [
                'backup_max_age_days' => 4,
                'disk_used_percent' => 80,
            ],
        ];
        $service = new SettingsService(new SettingsRepository(), new PageRepository(), $config);

        self::assertSame('4', $service->defaults()[SettingsService::KEY_BACKUP_MAX_AGE_DAYS]);
        self::assertSame('80', $service->defaults()[SettingsService::KEY_DISK_USED_PERCENT]);
        self::assertSame([
            'backup_max_age_days' => 4,
            'disk_used_percent' => 80,
        ], $service->observabilityThresholds());

        $service->save([
            SettingsService::KEY_BACKUP_MAX_AGE_DAYS => '7',
            SettingsService::KEY_DISK_USED_PERCENT => '75',
        ]);
        self::assertSame(7, $service->backupMaxAgeDays());
        self::assertSame(75, $service->diskUsedPercent());
        $fresh = new SettingsService(new SettingsRepository(), new PageRepository(), $config);
        self::assertSame('7', $fresh->formValues()[SettingsService::KEY_BACKUP_MAX_AGE_DAYS]);
        self::assertSame('75', $fresh->formValues()[SettingsService::KEY_DISK_USED_PERCENT]);

        $fresh->save([
            SettingsService::KEY_BACKUP_MAX_AGE_DAYS => 'not-int',
            SettingsService::KEY_DISK_USED_PERCENT => '999',
        ]);
        $fallback = new SettingsService(new SettingsRepository(), new PageRepository(), $config);
        self::assertSame([
            'backup_max_age_days' => 4,
            'disk_used_percent' => 80,
        ], $fallback->observabilityThresholds());
    }

    public function testDecodeSocialsValidatesStructureAndUrls(): void
    {
        self::assertSame([], $this->service->decodeSocials(''));
        self::assertSame(
            [['label' => 'Telegram', 'url' => 'https://t.me/example', 'icon' => 'bi-telegram']],
            $this->service->decodeSocials('[{"label":"Telegram","url":"https://t.me/example","icon":"bi-telegram"}]')
        );

        foreach ([
            '{invalid',
            '{"label":"Telegram"}',
            '[{"label":"","url":"https://t.me/example"}]',
            '[{"label":"XSS","url":"javascript:alert(1)"}]',
            '[{"label":"XSS","url":"https://example.com","icon":"bi-x\" onclick=\"alert(1)"}]',
        ] as $invalidJson) {
            try {
                $this->service->decodeSocials($invalidJson);
                self::fail('Ожидалось исключение для: ' . $invalidJson);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testServiceFallsBackWhenSettingsAndPagesTablesAreMissing(): void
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

        $service = new SettingsService(
            new SettingsRepository(),
            new PageRepository(),
            $this->siteConfig,
        );

        self::assertSame('MADHOWL', $service->site()['name']);
        self::assertSame([], $service->footerPages());
        self::assertCount(1, $service->socials());
    }

    private function bootSchema(): void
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
    }
}
