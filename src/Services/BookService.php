<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use DomainException;
use Illuminate\Support\Carbon;

final class BookService
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly BookChapterRepository $chapterRepository,
    ) {}

    public function canPublish(?Book $book): bool
    {
        return $book !== null
            && $book->exists
            && $this->chapterRepository->countActiveByBook((int) $book->id) > 0;
    }

    /**
     * @throws DomainException
     */
    public function publish(Book $book): void
    {
        if (!$this->canPublish($book)) {
            throw new DomainException('Нельзя опубликовать книгу без глав.');
        }

        $book->status = BookStatus::Published;

        if ($book->published_at === null) {
            $book->published_at = Carbon::now();
        }

        $this->bookRepository->save($book);
    }

    public function unpublish(Book $book): void
    {
        $book->status = BookStatus::Draft;
        $this->bookRepository->save($book);
    }

    public function nextSortOrder(int $bookId): int
    {
        return $this->chapterRepository->maxSortOrder($bookId) + 1;
    }

    public function bookUrl(Book $book): string
    {
        return '/books/' . $book->slug;
    }

    public function chapterUrl(Book $book, BookChapter $chapter): string
    {
        return $this->bookUrl($book) . '/chapters/' . $chapter->slug;
    }

    public function description(Book $book): string
    {
        $candidates = [$book->annotation, $book->subtitle, $book->meta_description];

        foreach ($candidates as $candidate) {
            $text = trim(strip_tags((string) ($candidate ?? '')));

            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    public function chapterDescription(BookChapter $chapter): string
    {
        $text = trim(strip_tags((string) ($chapter->content ?? '')));

        return $text === '' ? '' : mb_substr($text, 0, 200);
    }
}
