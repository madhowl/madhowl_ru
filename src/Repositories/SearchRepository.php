<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class SearchRepository
{
    /**
     * Поиск по опубликованным статьям, книгам и главам книг.
     *
     * @return Page
     */
    public function paginatePublished(string $term, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);
        $term = $this->normalizeTerm($term);

        if ($term === '') {
            return new Page(new Collection(), 0, $perPage, 1);
        }

        $like = '%' . $term . '%';
        $items = [];

        $articles = Article::published()
            ->where(static function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('excerpt', 'like', $like)
                    ->orWhere('content', 'like', $like);
            })
            ->get(['id', 'slug', 'title', 'excerpt', 'content', 'cover_path', 'published_at', 'created_at']);

        /** @var Article $article */
        foreach ($articles as $article) {
            $text = trim((string) ($article->excerpt ?? ''));

            if ($text === '') {
                $text = (string) $article->content;
            }

            $date = $article->published_at ?? $article->created_at;

            $items[] = [
                'kind' => 'article',
                'badge' => 'Статья',
                'title' => (string) $article->title,
                'url' => '/post/' . $article->slug,
                'text' => $text,
                'context' => '',
                'image' => $article->cover_path ? (string) $article->cover_path : null,
                'date' => $date,
                'rank' => $this->rank((string) $article->title, $term),
                'sort_date' => $date?->getTimestamp() ?? 0,
                'sort_id' => (int) $article->id,
            ];
        }

        $books = Book::published()
            ->where(static function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('subtitle', 'like', $like)
                    ->orWhere('annotation', 'like', $like)
                    ->orWhere('meta_description', 'like', $like);
            })
            ->get(['id', 'type', 'slug', 'title', 'subtitle', 'annotation', 'meta_description', 'cover_path', 'published_at', 'created_at']);

        /** @var Book $book */
        foreach ($books as $book) {
            $text = trim((string) ($book->annotation ?? ''));

            if ($text === '') {
                $text = trim((string) ($book->subtitle ?? ''));
            }

            if ($text === '') {
                $text = trim((string) ($book->meta_description ?? ''));
            }

            $date = $book->published_at ?? $book->created_at;
            $type = $book->type instanceof BookType ? $book->type : BookType::Book;

            $items[] = [
                'kind' => 'book',
                'badge' => $type->label(),
                'title' => (string) $book->title,
                'url' => '/books/' . $book->slug,
                'text' => $text,
                'context' => '',
                'image' => $book->cover_path ? (string) $book->cover_path : null,
                'date' => $date,
                'rank' => $this->rank((string) $book->title, $term),
                'sort_date' => $date?->getTimestamp() ?? 0,
                'sort_id' => (int) $book->id,
            ];
        }

        $chaptersQuery = BookChapter::query();
        $chaptersQuery->whereIn('book_id', Book::published()->select('id'));
        $chaptersQuery->where(static function (Builder $query) use ($like): void {
            $query->where('title', 'like', $like)
                ->orWhere('content', 'like', $like);
        });

        $chapters = $chaptersQuery
            ->with(['book:id,slug,title'])
            ->get(['id', 'book_id', 'slug', 'title', 'content', 'created_at']);

        /** @var BookChapter $chapter */
        foreach ($chapters as $chapter) {
            $book = $chapter->book;

            if ($book === null) {
                continue;
            }

            $items[] = [
                'kind' => 'chapter',
                'badge' => 'Глава',
                'title' => (string) $chapter->title,
                'url' => '/books/' . $book->slug . '/chapters/' . $chapter->slug,
                'text' => (string) ($chapter->content ?? ''),
                'context' => (string) $book->title,
                'image' => null,
                'date' => $chapter->created_at,
                'rank' => $this->rank((string) $chapter->title, $term),
                'sort_date' => $chapter->created_at?->getTimestamp() ?? 0,
                'sort_id' => (int) $chapter->id,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            $comparison = ($left['rank'] <=> $right['rank']);

            if ($comparison !== 0) {
                return $comparison;
            }

            $comparison = ($right['sort_date'] <=> $left['sort_date']);

            if ($comparison !== 0) {
                return $comparison;
            }

            $comparison = strcmp((string) $left['kind'], (string) $right['kind']);

            if ($comparison !== 0) {
                return $comparison;
            }

            return $right['sort_id'] <=> $left['sort_id'];
        });

        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        $slice = array_map(static function (array $item): array {
            unset($item['rank'], $item['sort_date'], $item['sort_id']);

            return $item;
        }, $slice);

        return new Page(new Collection($slice), $total, $perPage, $page);
    }

    private function rank(string $title, string $term): int
    {
        return mb_stripos($title, $term) !== false ? 0 : 1;
    }

    private function normalizeTerm(string $term): string
    {
        $term = (string) preg_replace('/[%_\\\\]+/u', ' ', $term);
        $term = (string) preg_replace('/\s+/u', ' ', $term);

        return trim($term);
    }
}
