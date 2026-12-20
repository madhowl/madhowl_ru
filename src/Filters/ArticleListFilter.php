<?php

declare(strict_types=1);

namespace App\Filters;

use App\Models\ArticleStatus;
use Illuminate\Support\Carbon;

/**
 * Типизированные фильтры списка статей в админке.
 */
final readonly class ArticleListFilter
{
    public const array PER_PAGE_OPTIONS = [10, 20, 50];
    public const array SORTABLE = ['created_at', 'updated_at', 'published_at', 'title', 'deleted_at'];

    private function __construct(
        public string $query,
        public ?ArticleStatus $status,
        public bool $scheduled,
        public ?int $categoryId,
        public ?int $tagId,
        public ?int $authorId,
        public ?Carbon $dateFrom,
        public ?Carbon $dateTo,
        public bool $trashed,
        public string $sort,
        public string $dir,
        public int $perPage,
        public int $page,
    ) {}

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $search = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        $scheduled = ($query['status'] ?? null) === 'scheduled';
        $status = !$scheduled && is_string($query['status'] ?? null)
            ? ArticleStatus::tryFrom($query['status'])
            : null;
        $trashed = ($query['trashed'] ?? null) === '1';

        $dateFrom = self::parseDate($query['date_from'] ?? null);
        $dateTo = self::parseDate($query['date_to'] ?? null);

        if ($dateFrom !== null && $dateTo !== null && $dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $sortRaw = is_string($query['sort'] ?? null) ? trim($query['sort']) : '';
        $defaultSort = $trashed ? 'deleted_at' : 'created_at';
        $sort = in_array($sortRaw, self::SORTABLE, true) ? $sortRaw : $defaultSort;
        $dir = ($query['dir'] ?? null) === 'asc' ? 'asc' : 'desc';

        $perPageRaw = self::positiveInt($query['per_page'] ?? null);
        $perPage = in_array($perPageRaw, self::PER_PAGE_OPTIONS, true) ? $perPageRaw : 20;
        $page = self::positiveInt($query['page'] ?? null) ?? 1;

        return new self(
            $search,
            $status,
            $scheduled,
            self::positiveInt($query['category'] ?? null),
            self::positiveInt($query['tag'] ?? null),
            self::positiveInt($query['author'] ?? null),
            $dateFrom,
            $dateTo,
            $trashed,
            $sort,
            $dir,
            $perPage,
            $page,
        );
    }

    /**
     * Параметры фильтров для URL, пагинации и формы.
     *
     * @return array<string, string|int>
     */
    public function toQuery(bool $includePage = false): array
    {
        $params = [];

        if ($this->query !== '') {
            $params['q'] = $this->query;
        }

        if ($this->scheduled) {
            $params['status'] = 'scheduled';
        } elseif ($this->status !== null) {
            $params['status'] = $this->status->value;
        }

        if ($this->categoryId !== null) {
            $params['category'] = $this->categoryId;
        }

        if ($this->tagId !== null) {
            $params['tag'] = $this->tagId;
        }

        if ($this->authorId !== null) {
            $params['author'] = $this->authorId;
        }

        if ($this->dateFrom !== null) {
            $params['date_from'] = $this->dateFrom->format('Y-m-d');
        }

        if ($this->dateTo !== null) {
            $params['date_to'] = $this->dateTo->format('Y-m-d');
        }

        if ($this->trashed) {
            $params['trashed'] = '1';
        }

        if ($this->sort !== $this->defaultSort()) {
            $params['sort'] = $this->sort;
        }

        if ($this->dir !== 'desc') {
            $params['dir'] = $this->dir;
        }

        if ($this->perPage !== 20) {
            $params['per_page'] = $this->perPage;
        }

        if ($includePage && $this->page > 1) {
            $params['page'] = $this->page;
        }

        return $params;
    }

    public function defaultSort(): string
    {
        return $this->trashed ? 'deleted_at' : 'created_at';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && $value !== '' && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);

            return $parsed > 0 ? $parsed : null;
        }

        return null;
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
