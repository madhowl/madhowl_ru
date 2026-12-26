<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Page;
use App\Repositories\PageRepository;
use App\Repositories\SettingsRepository;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Настройки сайта с фолбэком на config/site.php.
 *
 * Если таблица settings ещё не создана (например, до bin/db-init.php),
 * сервис возвращает значения из конфигурации и не роняет страницу.
 */
final class SettingsService
{
    public const string KEY_SITE_NAME = 'site_name';
    public const string KEY_SITE_AUTHOR = 'site_author';
    public const string KEY_SITE_DESCRIPTION = 'site_description';
    public const string KEY_CONTACT_EMAIL = 'contact_email';
    public const string KEY_CONTACT_TEXT = 'contact_text';
    public const string KEY_SOCIALS = 'socials';
    public const string KEY_BACKUP_MAX_AGE_DAYS = 'observability_backup_max_age_days';
    public const string KEY_DISK_USED_PERCENT = 'observability_disk_used_percent';

    public const int DEFAULT_BACKUP_MAX_AGE_DAYS = 2;
    public const int DEFAULT_DISK_USED_PERCENT = 90;
    private const int MAX_BACKUP_MAX_AGE_DAYS = 365;

    /** @var array<string, string>|null */
    private ?array $values = null;

    /** @var array<int, Page>|null */
    private ?array $footerPages = null;

    /**
     * @param array<string, mixed> $siteConfig
     */
    public function __construct(
        private readonly SettingsRepository $settingsRepository,
        private readonly PageRepository $pageRepository,
        private readonly array $siteConfig,
    ) {}

    /**
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return [
            self::KEY_SITE_NAME => (string) ($this->siteConfig['name'] ?? ''),
            self::KEY_SITE_AUTHOR => (string) ($this->siteConfig['author'] ?? ''),
            self::KEY_SITE_DESCRIPTION => (string) ($this->siteConfig['description'] ?? ''),
            self::KEY_CONTACT_EMAIL => '',
            self::KEY_CONTACT_TEXT => '',
            self::KEY_SOCIALS => $this->encodeSocials($this->configSocials()),
            self::KEY_BACKUP_MAX_AGE_DAYS => (string) $this->configInt(
                'backup_max_age_days',
                self::DEFAULT_BACKUP_MAX_AGE_DAYS,
                1,
                self::MAX_BACKUP_MAX_AGE_DAYS,
            ),
            self::KEY_DISK_USED_PERCENT => (string) $this->configInt(
                'disk_used_percent',
                self::DEFAULT_DISK_USED_PERCENT,
                1,
                100,
            ),
        ];
    }

    /**
     * Пороги уведомлений наблюдаемости из настроек с фолбэком на config/site.php.
     *
     * @return array{backup_max_age_days: int, disk_used_percent: int}
     */
    public function observabilityThresholds(): array
    {
        $values = $this->all();

        return [
            'backup_max_age_days' => $this->parseIntOption(
                $values[self::KEY_BACKUP_MAX_AGE_DAYS] ?? null,
                $this->configInt(
                    'backup_max_age_days',
                    self::DEFAULT_BACKUP_MAX_AGE_DAYS,
                    1,
                    self::MAX_BACKUP_MAX_AGE_DAYS,
                ),
                1,
                self::MAX_BACKUP_MAX_AGE_DAYS,
            ),
            'disk_used_percent' => $this->parseIntOption(
                $values[self::KEY_DISK_USED_PERCENT] ?? null,
                $this->configInt('disk_used_percent', self::DEFAULT_DISK_USED_PERCENT, 1, 100),
                1,
                100,
            ),
        ];
    }

    public function backupMaxAgeDays(): int
    {
        return $this->observabilityThresholds()['backup_max_age_days'];
    }

    public function diskUsedPercent(): int
    {
        return $this->observabilityThresholds()['disk_used_percent'];
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        $defaults = $this->defaults();

        try {
            $stored = $this->settingsRepository->all();
        } catch (Throwable) {
            $stored = [];
        }

        $values = $defaults;

        foreach (array_keys($defaults) as $key) {
            if (isset($stored[$key]) && trim($stored[$key]) !== '') {
                $values[$key] = $stored[$key];
            }
        }

        return $this->values = $values;
    }

    /**
     * @return array{name: string, author: string, description: string, url: string, assets_base: string}
     */
    public function site(): array
    {
        $values = $this->all();

        return [
            'name' => $values[self::KEY_SITE_NAME],
            'author' => $values[self::KEY_SITE_AUTHOR],
            'description' => $values[self::KEY_SITE_DESCRIPTION],
            'url' => rtrim((string) ($this->siteConfig['url'] ?? ''), '/'),
            'assets_base' => rtrim((string) ($this->siteConfig['assets_base'] ?? ''), '/'),
        ];
    }

    /**
     * @return array{email: string, text: string}
     */
    public function contacts(): array
    {
        $values = $this->all();

        return [
            'email' => $values[self::KEY_CONTACT_EMAIL],
            'text' => $values[self::KEY_CONTACT_TEXT],
        ];
    }

    /**
     * @return array<int, array{label: string, url: string, icon: string}>
     */
    public function socials(): array
    {
        $values = $this->all();
        $decoded = json_decode($values[self::KEY_SOCIALS], true);

        if (!is_array($decoded)) {
            return $this->configSocials();
        }

        return $this->parseSocialItems($decoded, false);
    }

    public function socialsJson(): string
    {
        return $this->encodeSocials($this->socials(), true);
    }

    /**
     * @return array<int, Page>
     */
    public function footerPages(): array
    {
        if ($this->footerPages !== null) {
            return $this->footerPages;
        }

        try {
            $pages = $this->pageRepository->findForFooter()->all();
        } catch (Throwable) {
            $pages = [];
        }

        return $this->footerPages = $pages;
    }

    /**
     * @return array<string, string>
     */
    public function formValues(): array
    {
        $values = $this->all();
        $values[self::KEY_SOCIALS] = $this->socialsJson();

        return $values;
    }

    /**
     * @param array<string, string> $values
     */
    public function save(array $values): void
    {
        $allowed = array_keys($this->defaults());
        $filtered = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $values)) {
                $filtered[$key] = $values[$key];
            }
        }

        $this->settingsRepository->saveMany($filtered);
        $this->values = null;
        $this->footerPages = null;
    }

    /**
     * Разбирает JSON-список соцсетей из админской формы.
     *
     * @return array<int, array{label: string, url: string, icon: string}>
     * @throws InvalidArgumentException
     */
    public function decodeSocials(string $json): array
    {
        $json = trim($json);

        if ($json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Соцсети должны быть корректным JSON-массивом.', 0, $exception);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new InvalidArgumentException('Соцсети должны быть JSON-массивом объектов.');
        }

        return $this->parseSocialItems($decoded, true);
    }

    /**
     * @return array<int, array{label: string, url: string, icon: string}>
     */
    private function configSocials(): array
    {
        $socials = $this->siteConfig['socials'] ?? [];

        return is_array($socials) ? $this->parseSocialItems($socials, false) : [];
    }

    /**
     * @param array<mixed> $items
     * @return array<int, array{label: string, url: string, icon: string}>
     * @throws InvalidArgumentException
     */
    private function parseSocialItems(array $items, bool $strict): array
    {
        $result = [];

        foreach ($items as $index => $item) {
            $position = is_int($index) ? $index + 1 : count($result) + 1;

            if (!is_array($item)) {
                if ($strict) {
                    throw new InvalidArgumentException("Соцсеть №{$position}: ожидается объект.");
                }

                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            $icon = trim((string) ($item['icon'] ?? ''));

            if ($label === '' || $url === '') {
                if ($strict) {
                    throw new InvalidArgumentException("Соцсеть №{$position}: заполните label и url.");
                }

                continue;
            }

            if (mb_strlen($label) > 100 || mb_strlen($url) > 512 || mb_strlen($icon) > 64) {
                if ($strict) {
                    throw new InvalidArgumentException("Соцсеть №{$position}: слишком длинное значение.");
                }

                continue;
            }

            if (!$this->isAllowedSocialUrl($url)) {
                if ($strict) {
                    throw new InvalidArgumentException("Соцсеть №{$position}: url должен начинаться с http(s):// или mailto:.");
                }

                continue;
            }

            if ($icon !== '' && preg_match('/^bi-[a-z0-9-]+$/', $icon) !== 1) {
                if ($strict) {
                    throw new InvalidArgumentException("Соцсеть №{$position}: иконка должна быть классом Bootstrap Icons, например bi-telegram.");
                }

                continue;
            }

            $result[] = [
                'label' => $label,
                'url' => $url,
                'icon' => $icon !== '' ? $icon : 'bi-link-45deg',
            ];
        }

        return $result;
    }

    private function configInt(string $key, int $default, int $min, int $max): int
    {
        $observability = $this->siteConfig['observability'] ?? null;

        if (!is_array($observability)) {
            return $default;
        }

        return $this->parseIntOption($observability[$key] ?? null, $default, $min, $max);
    }

    private function parseIntOption(mixed $value, int $default, int $min, int $max): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $int = (int) trim($value);
        } else {
            return $default;
        }

        return $int >= $min && $int <= $max ? $int : $default;
    }

    private function isAllowedSocialUrl(string $url): bool
    {
        return preg_match('~^https?://~i', $url) === 1 || str_starts_with($url, 'mailto:');
    }

    /**
     * @param array<int, array{label: string, url: string, icon: string}> $socials
     */
    private function encodeSocials(array $socials, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($socials, $flags);
    }
}
