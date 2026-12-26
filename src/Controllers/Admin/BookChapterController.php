<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\ViewTarget;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\TagRepository;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\BookService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Services\MediaLibrarySummaryService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BookChapterController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly BookRepository $bookRepository,
        private readonly BookChapterRepository $chapterRepository,
        private readonly BookService $bookService,
        private readonly ContentSanitizer $contentSanitizer,
        private readonly ViewService $viewService,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly SeoService $seoService,
        private readonly ContentRevisionService $revisions,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
        private readonly ?MediaLibrarySummaryService $mediaLibrarySummaryService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $query = $request->getQueryParams();
        $trashed = ($query['trashed'] ?? null) === '1';
        $chapters = $this->chapterRepository->findAllByBook((int) $book->id, $trashed);
        $viewCounts = $this->viewService->totalsFor(
            ViewTarget::Chapter,
            $chapters->map(static fn(BookChapter $chapter): int => (int) $chapter->id)->all(),
        );

        $items = $chapters->map(static function (BookChapter $chapter) use ($book, $trashed, $viewCounts): array {
            return [
                'id' => (int) $chapter->id,
                'title' => (string) $chapter->title,
                'slug' => (string) $chapter->slug,
                'sort_order' => (int) $chapter->sort_order,
                'views' => $viewCounts[(int) $chapter->id] ?? 0,
                'date' => $trashed
                    ? ($chapter->deleted_at?->format('d.m.Y H:i') ?? '')
                    : ($chapter->updated_at?->format('d.m.Y H:i') ?? ''),
                'edit_url' => '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/edit',
                'preview_url' => '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/preview',
                'view_url' => '/books/' . $book->slug . '/chapters/' . $chapter->slug,
                'is_live' => $book->isLive() && !$trashed,
                'is_trashed' => $trashed,
            ];
        })->all();

        return $this->adminView('pages/admin/books/chapters/index.html.twig', [
            'active_nav' => 'books',
            'page_title' => $trashed ? 'Корзина глав' : 'Главы книги',
            'page_subtitle' => (string) $book->title,
            'book' => $book,
            'chapters' => $items,
            'trashed' => $trashed,
        ]);
    }

    public function create(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));

        return $this->formView($book, null, [], [
            'title' => '',
            'slug' => '',
            'content' => '',
            'sort_order' => (string) $this->bookService->nextSortOrder((int) $book->id),
        ]);
    }

    public function store(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($book, $form, null);

        if ($errors !== []) {
            return $this->formView($book, null, $errors, $form);
        }

        $chapter = new BookChapter();
        $chapter->book_id = (int) $book->id;
        $this->fill($chapter, $form);
        $this->chapterRepository->save($chapter);
        $this->revisions->record(ContentRevisionService::TYPE_CHAPTER, $chapter);
        $this->logAction(
            AdminActionService::ACTION_CHAPTER_CREATE,
            'chapter',
            (int) $chapter->id,
            sprintf('%s: %s', (string) $book->title, (string) $chapter->title),
        );

        $this->flash->add('success', 'Глава создана.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapter($book, (int) ($args['id'] ?? 0));

        return $this->formView($book, $chapter, [], $this->chapterToForm($chapter));
    }

    public function preview(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBookWithChapters((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapter($book, (int) ($args['id'] ?? 0));
        $chapters = $book->chapters;
        $previousChapter = $this->chapterRepository->findPrevious($chapter);
        $nextChapter = $this->chapterRepository->findNext($chapter);

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => (string) $book->title],
            ['label' => (string) $chapter->title],
        ];

        $html = $this->frontView->bookChapterPage([
            'page_meta' => $this->seoService->forBookChapter($request, $book, $chapter, $breadcrumbs),
            'breadcrumbs' => $breadcrumbs,
            'book' => $book,
            'chapter' => $chapter,
            'chapters' => $chapters,
            'previous_chapter' => $previousChapter,
            'next_chapter' => $nextChapter,
            'active_nav' => 'books',
            'preview' => true,
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapter($book, (int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($book, $form, (int) $chapter->id);

        if ($errors !== []) {
            return $this->formView($book, $chapter, $errors, $form);
        }

        $this->fill($chapter, $form);
        $this->chapterRepository->save($chapter);
        $this->revisions->record(ContentRevisionService::TYPE_CHAPTER, $chapter);
        $this->logAction(
            AdminActionService::ACTION_CHAPTER_UPDATE,
            'chapter',
            (int) $chapter->id,
            sprintf('%s: %s', (string) $book->title, (string) $chapter->title),
        );
        $this->flash->add('success', 'Глава обновлена.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapter($book, (int) ($args['id'] ?? 0));

        if ($book->status === BookStatus::Published && $this->chapterRepository->countActiveByBook((int) $book->id) <= 1) {
            $this->flash->add('error', 'Нельзя удалить последнюю главу опубликованной книги.');

            return $this->redirect('/admin/books/' . $book->id . '/chapters');
        }

        $chapterId = (int) $chapter->id;
        $chapterTitle = (string) $chapter->title;
        $this->chapterRepository->delete($chapter);
        $this->logAction(
            AdminActionService::ACTION_CHAPTER_TRASH,
            'chapter',
            $chapterId,
            sprintf('%s: %s', (string) $book->title, $chapterTitle),
        );
        $this->flash->add('success', 'Глава перемещена в корзину.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters');
    }

    public function restore(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapterWithTrashed($book, (int) ($args['id'] ?? 0));

        if (!$chapter->trashed()) {
            throw new NotFoundException('Глава не найдена в корзине.');
        }

        $slugChanged = false;

        if ($this->chapterRepository->slugExists((int) $book->id, (string) $chapter->slug, (int) $chapter->id)) {
            $chapter->slug = $this->uniqueSlug($book, (string) $chapter->slug, (int) $chapter->id);
            $chapter->save();
            $slugChanged = true;
        }

        $this->chapterRepository->restore($chapter);
        $this->logAction(
            AdminActionService::ACTION_CHAPTER_RESTORE,
            'chapter',
            (int) $chapter->id,
            sprintf('%s: %s', (string) $book->title, (string) $chapter->title),
        );
        $this->flash->add(
            'success',
            $slugChanged
                ? 'Глава восстановлена. Новый slug: ' . $chapter->slug . '.'
                : 'Глава восстановлена.'
        );
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters');
    }

    public function forceDelete(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['bookId'] ?? 0));
        $chapter = $this->findChapterWithTrashed($book, (int) ($args['id'] ?? 0));

        if (!$chapter->trashed()) {
            throw new NotFoundException('Глава не найдена в корзине.');
        }

        $chapterId = (int) $chapter->id;
        $chapterTitle = (string) $chapter->title;
        $this->revisions->deleteFor(ContentRevisionService::TYPE_CHAPTER, $chapterId);
        $this->chapterRepository->forceDelete($chapter);
        $this->viewService->forget(ViewTarget::Chapter, $chapterId);
        $this->logAction(
            AdminActionService::ACTION_CHAPTER_FORCE_DELETE,
            'chapter',
            $chapterId,
            sprintf('%s: %s', (string) $book->title, $chapterTitle),
        );
        $this->flash->add('success', 'Глава удалена окончательно.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters?trashed=1');
    }

    private function invalidateMediaSummary(): void
    {
        $this->mediaLibrarySummaryService?->clearCache();
    }

    private function findBook(int $bookId): Book
    {
        $book = $this->bookRepository->findById($bookId);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        $this->requireContentAccess((int) $book->author_id);

        return $book;
    }

    private function findBookWithChapters(int $bookId): Book
    {
        $book = $this->bookRepository->findByIdWithChapters($bookId);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        $this->requireContentAccess((int) $book->author_id);

        return $book;
    }

    private function findChapter(Book $book, int $chapterId): BookChapter
    {
        $chapter = $this->chapterRepository->findById((int) $book->id, $chapterId);

        if ($chapter === null) {
            throw new NotFoundException('Глава не найдена.');
        }

        return $chapter;
    }

    private function findChapterWithTrashed(Book $book, int $chapterId): BookChapter
    {
        $chapter = $this->chapterRepository->findByIdWithTrashed((int) $book->id, $chapterId);

        if ($chapter === null) {
            throw new NotFoundException('Глава не найдена.');
        }

        return $chapter;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function formInput(array $body): array
    {
        $sortOrder = is_string($body['sort_order'] ?? null) ? trim($body['sort_order']) : '';

        return [
            'title' => is_string($body['title'] ?? null) ? trim($body['title']) : '',
            'slug' => is_string($body['slug'] ?? null) ? trim($body['slug']) : '',
            'content' => is_string($body['content'] ?? null) ? $body['content'] : '',
            'sort_order' => $sortOrder === '' ? '0' : $sortOrder,
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(Book $book, array &$form, ?int $chapterId): array
    {
        $errors = [];

        if ((string) $form['title'] === '') {
            $errors[] = 'Укажите заголовок главы.';
        } elseif (mb_strlen((string) $form['title']) > 255) {
            $errors[] = 'Заголовок не должен превышать 255 символов.';
        }

        if (preg_match('/^-?\d+$/', (string) $form['sort_order']) !== 1) {
            $errors[] = 'Порядок должен быть целым числом.';
        }

        $slugSource = (string) ($form['slug'] !== '' ? $form['slug'] : $form['title']);
        $slug = Str::slug($slugSource);

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug главы.';
            $form['slug'] = '';
        } else {
            $form['slug'] = $this->uniqueSlug($book, $slug, $chapterId);
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(BookChapter $chapter, array $form): void
    {
        $content = $this->contentSanitizer->sanitize((string) $form['content']);

        $chapter->title = (string) $form['title'];
        $chapter->slug = (string) $form['slug'];
        $chapter->content = $content !== '' ? $content : null;
        $chapter->sort_order = (int) $form['sort_order'];
    }

    /**
     * @return array<string, mixed>
     */
    private function chapterToForm(BookChapter $chapter): array
    {
        return [
            'title' => (string) $chapter->title,
            'slug' => (string) $chapter->slug,
            'content' => (string) ($chapter->content ?? ''),
            'sort_order' => (string) $chapter->sort_order,
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(Book $book, ?BookChapter $chapter, array $errors, array $form): ResponseInterface
    {
        return $this->adminView('pages/admin/books/chapters/form.html.twig', [
            'active_nav' => 'books',
            'page_title' => $chapter === null ? 'Новая глава' : 'Редактирование главы',
            'page_subtitle' => (string) $book->title,
            'book' => $book,
            'chapter' => $chapter,
            'form' => $form,
            'errors' => $errors,
        ]);
    }

    private function uniqueSlug(Book $book, string $slug, ?int $chapterId): string
    {
        $base = $slug !== '' ? $slug : 'chapter';
        $candidate = $base;
        $suffix = 2;

        while ($this->chapterRepository->slugExists((int) $book->id, $candidate, $chapterId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }
}
