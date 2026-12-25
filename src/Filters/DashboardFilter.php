<?php

declare(strict_types=1);

namespace App\Filters;

use App\Models\ViewTarget;

/**
 * Типизированные параметры дашборда: период, область и тип материалов в топе.
 */
final readonly class DashboardFilter
{
    public const array RANGE_OPTIONS = [7, 14, 30, 90];
    public const int DEFAULT_RANGE = 30;
    public const string DEFAULT_TYPE = 'all';
    public const array TOP_TYPE_OPTIONS = ['all', 'article', 'book', 'chapter'];
    public const string SCOPE_ALL = 'all';
    public const string SCOPE_MINE = 'mine';

    private function __construct(
        public int $range,
        public string $scope,
        public string $type,
        public bool $isAdmin,
    ) {}

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query, bool $isAdmin): self
    {
        $range = self::parseRange($query['range'] ?? null);
        $scope = $isAdmin
            ? (($query['scope'] ?? null) === self::SCOPE_MINE ? self::SCOPE_MINE : self::SCOPE_ALL)
            : self::SCOPE_MINE;
        $type = self::parseType($query['type'] ?? null);

        return new self($range, $scope, $type, $isAdmin);
    }

    public function authorId(int $currentUserId): ?int
    {
        return $this->scope === self::SCOPE_MINE
            ? ($currentUserId > 0 ? $currentUserId : 0)
            : null;
    }

    public function viewTarget(): ?ViewTarget
    {
        return $this->type === self::DEFAULT_TYPE ? null : ViewTarget::from($this->type);
    }

    /**
     * Параметры URL с учётом переопределений; значения по умолчанию опускаются.
     *
     * @param array{range?: int, scope?: string, type?: string} $overrides
     * @return array<string, string|int>
     */
    public function toQuery(array $overrides = []): array
    {
        $range = $overrides['range'] ?? $this->range;
        $scope = $overrides['scope'] ?? $this->scope;
        $type = $overrides['type'] ?? $this->type;

        if ($scope !== self::SCOPE_ALL && $scope !== self::SCOPE_MINE) {
            $scope = $this->scope;
        }

        if (!in_array($range, self::RANGE_OPTIONS, true)) {
            $range = $this->range;
        }

        if (!in_array($type, self::TOP_TYPE_OPTIONS, true)) {
            $type = $this->type;
        }

        $params = [];

        if ($range !== self::DEFAULT_RANGE) {
            $params['range'] = $range;
        }

        if ($this->isAdmin && $scope === self::SCOPE_MINE) {
            $params['scope'] = self::SCOPE_MINE;
        }

        if ($type !== self::DEFAULT_TYPE) {
            $params['type'] = $type;
        }

        return $params;
    }

    private static function parseRange(mixed $value): int
    {
        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_string($value) && $value !== '' && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);
        } else {
            return self::DEFAULT_RANGE;
        }

        return in_array($parsed, self::RANGE_OPTIONS, true) ? $parsed : self::DEFAULT_RANGE;
    }

    private static function parseType(mixed $value): string
    {
        if (!is_string($value)) {
            return self::DEFAULT_TYPE;
        }

        $value = trim($value);

        return in_array($value, self::TOP_TYPE_OPTIONS, true) ? $value : self::DEFAULT_TYPE;
    }
}
