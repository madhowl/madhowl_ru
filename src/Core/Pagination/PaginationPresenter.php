<?php

declare(strict_types=1);

namespace App\Core\Pagination;

final class PaginationPresenter
{
    /**
     * @param array<string, mixed> $query
     * @return array{
     *     pages: array<int, array{number: int|null, url: string|null, active: bool, dots: bool}>,
     *     current_page: int,
     *     last_page: int,
     *     total: int,
     *     per_page: int,
     *     from: int,
     *     to: int
     * }
     */
    public function present(Page $page, string $path, array $query = [], int $onEachSide = 2): array
    {
        $currentPage = $page->currentPage;
        $lastPage = $page->lastPage();

        $pages = [];

        foreach ($this->pageNumbers($currentPage, $lastPage, max(0, $onEachSide)) as $number) {
            if ($number === null) {
                $pages[] = [
                    'number' => null,
                    'url' => null,
                    'active' => false,
                    'dots' => true,
                ];

                continue;
            }

            $pages[] = [
                'number' => $number,
                'url' => $this->url($path, $query, $number),
                'active' => $number === $currentPage,
                'dots' => false,
            ];
        }

        return [
            'pages' => $pages,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'total' => $page->total,
            'per_page' => $page->perPage,
            'from' => $page->from(),
            'to' => $page->to(),
        ];
    }

    /** @return array<int, int|null> */
    private function pageNumbers(int $currentPage, int $lastPage, int $onEachSide): array
    {
        if ($lastPage <= 1) {
            return [1];
        }

        $start = max(2, $currentPage - $onEachSide);
        $end = min($lastPage - 1, $currentPage + $onEachSide);

        $numbers = [1];

        if ($start > 2) {
            $numbers[] = null;
        }

        for ($number = $start; $number <= $end; $number++) {
            $numbers[] = $number;
        }

        if ($end < $lastPage - 1) {
            $numbers[] = null;
        }

        $numbers[] = $lastPage;

        return $numbers;
    }

    /** @param array<string, mixed> $query */
    private function url(string $path, array $query, int $page): string
    {
        $params = array_filter(
            array_merge($query, ['page' => $page]),
            static fn(mixed $value): bool => $value !== null
        );

        $queryString = http_build_query($params);

        return $queryString === '' ? $path : $path . '?' . $queryString;
    }
}
