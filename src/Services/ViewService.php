<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\ViewTarget;
use App\Repositories\ViewRepository;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ServerRequestInterface;

final class ViewService
{
    private const string SESSION_KEY = 'viewed_content';
    private const string BOT_PATTERN = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|mediapartners|python-requests|curl\/|wget\/|go-http-client|ahrefs|semrush|mj12bot|dotbot|petalbot|yandexbot|googlebot/i';

    public function __construct(
        private readonly ViewRepository $viewRepository,
        private readonly ?Logger $logger = null,
    ) {}

    public function track(ServerRequestInterface $request, ViewTarget $target, int $targetId): void
    {
        if ($targetId <= 0 || !$this->shouldTrack($request)) {
            return;
        }

        $key = $target->value . ':' . $targetId;
        $viewed = $_SESSION[self::SESSION_KEY] ?? [];

        if (!is_array($viewed)) {
            $viewed = [];
        }

        if (isset($viewed[$key])) {
            return;
        }

        try {
            $this->viewRepository->increment($target, $targetId, Carbon::now());
            $viewed[$key] = true;
            $_SESSION[self::SESSION_KEY] = $viewed;
        } catch (\Throwable $exception) {
            $this->logger?->exception($exception, 'Не удалось учесть просмотр');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboardStats(
        int $periodDays = 30,
        int $chartDays = 14,
        int $topLimit = 10,
        ?int $authorId = null,
        ?ViewTarget $topTarget = null,
    ): array {
        $periodDays = max(1, $periodDays);
        $chartDays = max(1, $chartDays);
        $now = Carbon::now();
        $periodStart = $now->copy()->subDays($periodDays - 1)->startOfDay();
        $previousStart = $periodStart->copy()->subDays($periodDays);
        $previousEnd = $periodStart->copy()->subDay();
        $chartStart = $now->copy()->subDays($chartDays - 1)->startOfDay();

        $dailyTotals = $this->viewRepository->dailyTotals($chartStart, $now, $authorId);
        $totalsByTarget = $this->viewRepository->totalsByTarget(null, null, $authorId);
        $daily = [];

        for ($i = 0; $i < $chartDays; ++$i) {
            $date = $chartStart->copy()->addDays($i);
            $key = $date->toDateString();
            $daily[] = [
                'date' => $key,
                'label' => $date->format('d.m'),
                'count' => $dailyTotals[$key] ?? 0,
            ];
        }

        $period = $this->viewRepository->total($periodStart, $now, $authorId);
        $previousPeriod = $this->viewRepository->total($previousStart, $previousEnd, $authorId);

        return [
            'total' => $this->viewRepository->total(null, null, $authorId),
            'period' => $period,
            'previous_period' => $previousPeriod,
            'delta' => $this->deltaPercent($period, $previousPeriod),
            'today' => $this->viewRepository->total($now->copy()->startOfDay(), $now, $authorId),
            'by_target' => $totalsByTarget,
            'period_days' => $periodDays,
            'daily' => $daily,
            'daily_max' => max(1, max(array_column($daily, 'count'))),
            'top' => $this->resolveTop(
                $this->viewRepository->topTargets($periodStart, $now, $topLimit, $authorId, $topTarget)
            ),
        ];
    }

    /**
     * Процент изменения к предыдущему периоду; null при нулевой базе.
     */
    public static function deltaPercent(int $current, int $previous): ?int
    {
        if ($previous <= 0) {
            return null;
        }

        return (int) round((($current - $previous) / $previous) * 100);
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function totalsFor(ViewTarget $target, array $ids): array
    {
        return $this->viewRepository->totalsFor($target, $ids);
    }

    public function forget(ViewTarget $target, int $targetId): void
    {
        $this->viewRepository->deleteFor($target, $targetId);
    }

    public function forgetBook(int $bookId): void
    {
        $this->viewRepository->deleteForBook($bookId);
    }

    private function shouldTrack(ServerRequestInterface $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return false;
        }

        $userAgent = trim($request->getHeaderLine('User-Agent'));

        if ($userAgent === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1) {
            return false;
        }

        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'] as $header) {
            $value = strtolower(trim($request->getHeaderLine($header)));

            if ($value !== '' && str_contains($value, 'prefetch')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{target: ViewTarget, id: int, views: int}> $targets
     * @return list<array{type: string, type_label: string, title: string, subtitle: string, url: string, views: int}>
     */
    private function resolveTop(array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $ids = [
            ViewTarget::Article->value => [],
            ViewTarget::Book->value => [],
            ViewTarget::Chapter->value => [],
        ];

        foreach ($targets as $entry) {
            $ids[$entry['target']->value][] = $entry['id'];
        }

        $articleIds = $ids[ViewTarget::Article->value] ?? [];
        $bookIds = $ids[ViewTarget::Book->value] ?? [];
        $chapterIds = $ids[ViewTarget::Chapter->value] ?? [];

        $articles = [];

        if ($articleIds !== []) {
            foreach (Article::query()->whereIn('id', $articleIds)->get() as $article) {
                $articles[(int) $article->id] = $article;
            }
        }

        $books = [];

        if ($bookIds !== []) {
            foreach (Book::query()->whereIn('id', $bookIds)->get() as $book) {
                $books[(int) $book->id] = $book;
            }
        }

        $chapters = [];

        if ($chapterIds !== []) {
            foreach (BookChapter::query()->with('book')->whereIn('id', $chapterIds)->get() as $chapter) {
                $chapters[(int) $chapter->id] = $chapter;
            }
        }

        $resolved = [];

        foreach ($targets as $entry) {
            $id = $entry['id'];

            if ($entry['target'] === ViewTarget::Article) {
                $article = $articles[$id] ?? null;

                if ($article === null) {
                    continue;
                }

                $resolved[] = [
                    'type' => ViewTarget::Article->value,
                    'type_label' => ViewTarget::Article->label(),
                    'title' => (string) $article->title,
                    'subtitle' => (string) $article->slug,
                    'url' => '/admin/articles/' . $id . '/edit',
                    'views' => $entry['views'],
                ];

                continue;
            }

            if ($entry['target'] === ViewTarget::Book) {
                $book = $books[$id] ?? null;

                if ($book === null) {
                    continue;
                }

                $resolved[] = [
                    'type' => ViewTarget::Book->value,
                    'type_label' => ViewTarget::Book->label(),
                    'title' => (string) $book->title,
                    'subtitle' => (string) $book->slug,
                    'url' => '/admin/books/' . $id . '/edit',
                    'views' => $entry['views'],
                ];

                continue;
            }

            $chapter = $chapters[$id] ?? null;
            $book = $chapter?->book;

            if ($chapter === null || $book === null) {
                continue;
            }

            $resolved[] = [
                'type' => ViewTarget::Chapter->value,
                'type_label' => ViewTarget::Chapter->label(),
                'title' => (string) $chapter->title,
                'subtitle' => (string) $book->title,
                'url' => '/admin/books/' . $book->id . '/chapters/' . $id . '/edit',
                'views' => $entry['views'],
            ];
        }

        return $resolved;
    }
}
