<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Models\Book;
use App\Models\BookType;
use App\Models\ViewTarget;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BookController extends AbstractFrontController
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly BookChapterRepository $chapterRepository,
        private readonly PaginationPresenter $paginationPresenter,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
        private readonly ViewService $viewService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $type = is_string($query['type'] ?? null) ? BookType::tryFrom($query['type']) : null;
        $booksPage = $this->bookRepository->paginatePublished($this->currentPage($request), 9, $type);

        $filters = $type !== null ? ['type' => $type->value] : [];

        $pagination = $this->paginationPresenter->present(
            page: $booksPage,
            path: '/books',
            query: $filters,
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги'],
        ];

        $title = match ($type) {
            BookType::Textbook => 'Учебники',
            BookType::Book => 'Книги',
            null => 'Книги и учебники',
        };

        $description = match ($type) {
            BookType::Textbook => 'Учебники по веб-разработке, программированию и архитектуре.',
            BookType::Book => 'Книги по веб-разработке, программированию и архитектуре.',
            null => 'Книги и учебники по веб-разработке, программированию и архитектуре.',
        };

        $html = $this->frontView->booksPage($this->frontContext([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title($title),
                $description,
                null,
                'website',
                $breadcrumbs,
            ),
            'breadcrumbs' => $breadcrumbs,
            'page_title' => $title,
            'page_description' => $description,
            'books' => $booksPage->items,
            'current_type' => $type?->value,
            'pagination' => $pagination,
            'active_nav' => 'books',
        ]));

        return $this->responseWrapper($html);
    }

    /**
     * @param array{slug?: string} $args
     */
    public function show(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findPublishedBook((string) ($args['slug'] ?? ''));
        $this->viewService->track($request, ViewTarget::Book, (int) $book->id);
        $chapters = $book->chapters;

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => (string) $book->title],
        ];

        $html = $this->frontView->bookPage($this->frontContext([
            'page_meta' => $this->seoService->forBook($request, $book, $breadcrumbs),
            'breadcrumbs' => $breadcrumbs,
            'book' => $book,
            'chapters' => $chapters,
            'first_chapter' => $chapters->first(),
            'active_nav' => 'books',
        ]));

        return $this->responseWrapper($html);
    }

    /**
     * @param array{bookSlug?: string, chapterSlug?: string} $args
     */
    public function chapter(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findPublishedBook((string) ($args['bookSlug'] ?? ''));
        $chapterSlug = trim((string) ($args['chapterSlug'] ?? ''));

        if ($chapterSlug === '') {
            throw new NotFoundException('Глава не указана.');
        }

        $chapter = $this->chapterRepository->findBySlug((int) $book->id, $chapterSlug);

        if ($chapter === null) {
            throw new NotFoundException('Глава не найдена.');
        }

        $this->viewService->track($request, ViewTarget::Chapter, (int) $chapter->id);
        $chapters = $book->chapters;
        $previousChapter = $this->chapterRepository->findPrevious($chapter);
        $nextChapter = $this->chapterRepository->findNext($chapter);

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => (string) $book->title, 'url' => '/books/' . $book->slug],
            ['label' => (string) $chapter->title],
        ];

        $html = $this->frontView->bookChapterPage($this->frontContext([
            'page_meta' => $this->seoService->forBookChapter($request, $book, $chapter, $breadcrumbs),
            'breadcrumbs' => $breadcrumbs,
            'book' => $book,
            'chapter' => $chapter,
            'chapters' => $chapters,
            'previous_chapter' => $previousChapter,
            'next_chapter' => $nextChapter,
            'active_nav' => 'books',
        ]));

        return $this->responseWrapper($html);
    }

    private function findPublishedBook(string $slug): Book
    {
        $slug = trim($slug);

        if ($slug === '') {
            throw new NotFoundException('Книга не указана.');
        }

        $book = $this->bookRepository->findPublishedBySlug($slug);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        return $book;
    }
}
