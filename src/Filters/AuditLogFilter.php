<?php

declare(strict_types=1);

namespace App\Filters;

use Illuminate\Support\Carbon;

/**
 * Типизированные фильтры журнала действий администраторов и редакторов.
 */
final readonly class AuditLogFilter
{
    private function __construct(
        public ?string $action,
        public string $user,
        public ?string $entityType,
        public ?Carbon $dateFrom,
        public ?Carbon $dateTo,
    ) {}

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $action = is_string($query['action'] ?? null) ? trim($query['action']) : '';
        $user = is_string($query['user'] ?? null) ? trim($query['user']) : '';
        $entityType = is_string($query['entity_type'] ?? null) ? trim($query['entity_type']) : '';

        $dateFrom = self::parseDate($query['date_from'] ?? null);
        $dateTo = self::parseDate($query['date_to'] ?? null);

        if ($dateFrom !== null && $dateTo !== null && $dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        return new self(
            $action !== '' ? mb_substr($action, 0, 100) : null,
            mb_substr($user, 0, 255),
            $entityType !== '' ? mb_substr($entityType, 0, 50) : null,
            $dateFrom,
            $dateTo,
        );
    }

    /**
     * Параметры фильтров для URL пагинации, экспорта и ссылки сброса.
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        $params = [];

        if ($this->action !== null) {
            $params['action'] = $this->action;
        }

        if ($this->user !== '') {
            $params['user'] = $this->user;
        }

        if ($this->entityType !== null) {
            $params['entity_type'] = $this->entityType;
        }

        if ($this->dateFrom !== null) {
            $params['date_from'] = $this->dateFrom->format('Y-m-d');
        }

        if ($this->dateTo !== null) {
            $params['date_to'] = $this->dateTo->format('Y-m-d');
        }

        return $params;
    }

    public function hasFilters(): bool
    {
        return $this->toQuery() !== [];
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        return $date instanceof Carbon && $date->format('Y-m-d') === $value ? $date : null;
    }
}
