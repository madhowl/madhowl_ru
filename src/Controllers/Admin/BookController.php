<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Filters\BookListFilter;
use App\Models\Book;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\ViewTarget;
use App\Repositories\BookRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Security\RedirectValidator;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\BookCoverService;
use App\Services\BookService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
use App\Services\MediaReferenceService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class BookController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly BookRepository $bookRepository,
        private readonly BookService $bookService,
        private readonly BookCoverService $bookCoverService,
        private readonly MediaManagerService $mediaManagerService,
        private readonly MediaReferenceService $mediaReferenceService,
        private readonly PaginationPresenter $paginationPresenter,
        private readonly ViewService $viewService,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly UserRepository $userRepository,
        private readonly SeoService $seoService,
        private readonly RedirectValidator $redirectValidator,
        private readonly ContentRevisionService $revisions,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
        private readonly ?MediaLibrarySummaryService $mediaLibrarySummaryService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $filter = BookListFilter::fromQuery($request->getQueryParams());
        $page = $this->bookRepository->paginateForAdmin($filter);

        $viewCounts = $this->viewService->totalsFor(
            ViewTarget::Book,
            $page->items->map(static fn(Book $book): int => (int) $book->id)->all(),
        );

        $books = $page->items->map(function (Book $book) use ($viewCounts): array {
            $status = $book->status;
            $statusValue = $status instanceof BookStatus ? $status->value : (string) $status;
            $type = $book->type instanceof BookType ? $book->type : BookType::Book;
            $scheduled = $book->isScheduled();
            $isTrashed = $book->trashed();

            return [
                'id' => (int) $book->id,
                'title' => (string) $book->title,
                'slug' => (string) $book->slug,
                'type' => $type->value,
                'type_label' => $type->label(),
                'status' => $scheduled ? 'scheduled' : $statusValue,
                'date' => $isTrashed
                    ? ($book->deleted_at?->format('d.m.Y H:i') ?? '')
                    : ($scheduled
                        ? ($book->published_at?->format('d.m.Y H:i') ?? '')
                        : ($book->created_at?->format('d.m.Y') ?? '')),
                'chapters_count' => (int) ($book->chapters_count ?? 0),
                'views' => $viewCounts[(int) $book->id] ?? 0,
                'author' => (string) ($book->author->name ?? ''),
                'edit_url' => '/admin/books/' . $book->id . '/edit',
                'chapters_url' => '/admin/books/' . $book->id . '/chapters',
                'preview_url' => '/admin/books/' . $book->id . '/preview',
                'view_url' => '/books/' . $book->slug,
                'is_live' => $book->isLive() && !$isTrashed,
                'is_trashed' => $isTrashed,
                'can_publish' => !$isTrashed && !$book->isLive() && $statusValue !== BookStatus::Published->value,
                'can_unpublish' => !$isTrashed && $statusValue === BookStatus::Published->value,
                'can_manage' => $this->canManageContent((int) $book->author_id),
            ];
        })->all();

        $filters = $filter->toQuery();
        $currentQuery = $filters;

        if ($page->currentPage > 1) {
            $currentQuery['page'] = $page->currentPage;
        }

        $query = http_build_query($currentQuery);
        $currentUrl = '/admin/books' . ($query !== '' ? '?' . $query : '');
        $trashed = $filter->trashed;

        return $this->adminView('pages/admin/books/index.html.twig', [
            'active_nav' => 'books',
            'page_title' => $trashed ? 'Корзина книг' : 'Книги и учебники',
            'page_subtitle' => 'Управление книгами, учебниками и главами',
            'books' => $books,
            'filters' => $filters,
            'current_sort' => $filter->sort,
            'current_dir' => $filter->dir,
            'per_page' => $filter->perPage,
            'trashed' => $trashed,
            'author_options' => $this->userRepository->findAll(),
            'pagination' => $this->paginationPresenter->present($page, '/admin/books', $filters),
            'current_url' => $currentUrl,
        ]);
    }

    public function create(): ResponseInterface
    {
        return $this->formView(null, [], []);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, null);

        if ($errors !== []) {
            return $this->formView(null, $errors, $form);
        }

        $user = $this->authService->user();
        $book = new Book();
        $book->author_id = (int) $user?->id;
        $this->fill($book, $form);

        try {
            $cover = $this->resolveCoverPath($request, (string) $form['cover_path']);

            if ($cover !== null) {
                $book->cover_path = $cover;
            }

            $this->bookRepository->save($book);
        } catch (DomainException $exception) {
            return $this->formView(null, [$exception->getMessage()], $form);
        }

        $this->revisions->record(ContentRevisionService::TYPE_BOOK, $book);
        $this->logAction(AdminActionService::ACTION_BOOK_CREATE, 'book', (int) $book->id, (string) $book->title);
        $this->flash->add('success', 'Книга создана. Добавьте главы.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/chapters');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['id'] ?? 0));

        return $this->formView($book, [], $this->bookToForm($book));
    }

    public function preview(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBookWithChapters((int) ($args['id'] ?? 0));
        $chapters = $book->chapters;

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => (string) $book->title],
        ];

        $html = $this->frontView->bookPage([
            'page_meta' => $this->seoService->forBook($request, $book, $breadcrumbs),
            'breadcrumbs' => $breadcrumbs,
            'book' => $book,
            'chapters' => $chapters,
            'first_chapter' => $chapters->first(),
            'active_nav' => 'books',
            'preview' => true,
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['id'] ?? 0));
        $body = $this->body($request);
        $form = $this->formInput($body);
        $errors = $this->validate($form, (int) $book->id);

        if ($errors !== []) {
            return $this->formView($book, $errors, $form);
        }

        $oldCover = (string) ($book->cover_path ?? '');
        $removeCover = !empty($body['remove_cover']);

        $this->fill($book, $form);

        try {
            $newCover = $removeCover ? null : $this->resolveCoverPath($request, (string) $form['cover_path']);

            if ($removeCover) {
                $book->cover_path = null;
            } elseif ($newCover !== null) {
                $book->cover_path = $newCover;
            }

            $this->bookRepository->save($book);
        } catch (DomainException $exception) {
            return $this->formView($book, [$exception->getMessage()], $form);
        }

        $this->revisions->record(ContentRevisionService::TYPE_BOOK, $book);
        $this->deleteReplacedCover($oldCover, (string) ($book->cover_path ?? ''));
        $this->logAction(AdminActionService::ACTION_BOOK_UPDATE, 'book', (int) $book->id, (string) $book->title);
        $this->flash->add('success', 'Книга обновлена.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books/' . $book->id . '/edit');
    }

    public function publish(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['id'] ?? 0));

        try {
            $this->bookService->publish($book);
            $this->logAction(AdminActionService::ACTION_BOOK_PUBLISH, 'book', (int) $book->id, (string) $book->title);
            $this->flash->add('success', 'Книга опубликована.');
        } catch (DomainException $exception) {
            $this->flash->add('error', $exception->getMessage());
        }

        $body = $this->body($request);

        return $this->redirect($this->redirectValidator->validate(
            $body['redirect'] ?? null,
            '/admin/books/' . $book->id . '/edit',
        ));
    }

    public function unpublish(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['id'] ?? 0));
        $this->bookService->unpublish($book);
        $this->logAction(AdminActionService::ACTION_BOOK_UNPUBLISH, 'book', (int) $book->id, (string) $book->title);
        $this->flash->add('success', 'Книга снята с публикации.');

        return $this->redirect('/admin/books/' . $book->id . '/edit');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBook((int) ($args['id'] ?? 0));
        $bookId = (int) $book->id;
        $bookTitle = (string) $book->title;
        $this->bookRepository->delete($book);
        $this->logAction(AdminActionService::ACTION_BOOK_TRASH, 'book', $bookId, $bookTitle);
        $this->flash->add('success', 'Книга перемещена в корзину.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books');
    }

    public function restore(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBookWithTrashed((int) ($args['id'] ?? 0));

        if (!$book->trashed()) {
            throw new NotFoundException('Книга не найдена в корзине.');
        }

        $slugChanged = $this->restoreFromTrash($book);
        $this->logAction(AdminActionService::ACTION_BOOK_RESTORE, 'book', (int) $book->id, (string) $book->title);

        $this->flash->add(
            'success',
            $slugChanged
                ? 'Книга восстановлена. Новый slug: ' . $book->slug . '.'
                : 'Книга восстановлена.'
        );
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books');
    }

    public function forceDelete(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $book = $this->findBookWithTrashed((int) ($args['id'] ?? 0));

        if (!$book->trashed()) {
            throw new NotFoundException('Книга не найдена в корзине.');
        }

        $bookId = (int) $book->id;
        $bookTitle = (string) $book->title;
        $cover = (string) ($book->cover_path ?? '');
        $this->viewService->forgetBook($bookId);
        $this->revisions->deleteForBook($book);
        $this->bookRepository->forceDelete($book);
        $this->deleteReplacedCover($cover, '');
        $this->logAction(AdminActionService::ACTION_BOOK_FORCE_DELETE, 'book', $bookId, $bookTitle);
        $this->flash->add('success', 'Книга удалена окончательно.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/books?trashed=1');
    }

    public function bulk(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $redirect = $this->redirectValidator->validate($body['redirect'] ?? null, '/admin/books');
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        $ids = $this->parseIds($body['ids'] ?? null);

        if (!in_array($action, ['publish', 'unpublish', 'trash', 'restore', 'force_delete'], true)) {
            $this->flash->add('error', 'Неизвестное массовое действие.');

            return $this->redirect($redirect);
        }

        if ($ids === []) {
            $this->flash->add('error', 'Выберите книги для массового действия.');

            return $this->redirect($redirect);
        }

        $done = 0;
        $errors = [];

        foreach ($ids as $id) {
            $book = $this->bookRepository->findByIdWithTrashed($id);

            if ($book === null) {
                $errors[] = sprintf('Книга #%d не найдена.', $id);

                continue;
            }

            $title = (string) $book->title;

            if (!$this->canManageContent((int) $book->author_id)) {
                $errors[] = sprintf('«%s»: недостаточно прав для работы с чужим материалом.', $title);

                continue;
            }

            try {
                switch ($action) {
                    case 'publish':
                        if ($book->trashed()) {
                            $errors[] = sprintf('«%s» находится в корзине.', $title);

                            continue 2;
                        }

                        if ($book->isLive()) {
                            $errors[] = sprintf('«%s» уже опубликована.', $title);

                            continue 2;
                        }

                        $this->bookService->publish($book);
                        ++$done;
                        break;

                    case 'unpublish':
                        if ($book->trashed()) {
                            $errors[] = sprintf('«%s» находится в корзине.', $title);

                            continue 2;
                        }

                        if ($book->status !== BookStatus::Published) {
                            $errors[] = sprintf('«%s» не опубликована.', $title);

                            continue 2;
                        }

                        $this->bookService->unpublish($book);
                        ++$done;
                        break;

                    case 'trash':
                        if ($book->trashed()) {
                            $errors[] = sprintf('«%s» уже в корзине.', $title);

                            continue 2;
                        }

                        $this->bookRepository->delete($book);
                        ++$done;
                        break;

                    case 'restore':
                        if (!$book->trashed()) {
                            $errors[] = sprintf('«%s» не находится в корзине.', $title);

                            continue 2;
                        }

                        $this->restoreFromTrash($book);
                        ++$done;
                        break;

                    case 'force_delete':
                        if (!$book->trashed()) {
                            $errors[] = sprintf('«%s» не находится в корзине.', $title);

                            continue 2;
                        }

                        $cover = (string) ($book->cover_path ?? '');
                        $this->viewService->forgetBook((int) $book->id);
                        $this->revisions->deleteForBook($book);
                        $this->bookRepository->forceDelete($book);
                        $this->deleteReplacedCover($cover, '');
                        ++$done;
                        break;
                }
            } catch (DomainException $exception) {
                $errors[] = sprintf('«%s»: %s', $title, $exception->getMessage());
            }
        }

        $label = match ($action) {
            'publish' => ['Опубликовано', 'книга', 'книги', 'книг'],
            'unpublish' => ['Снято с публикации', 'книга', 'книги', 'книг'],
            'trash' => ['Перемещено в корзину', 'книга', 'книги', 'книг'],
            'restore' => ['Восстановлено', 'книга', 'книги', 'книг'],
            default => ['Удалено окончательно', 'книга', 'книги', 'книг'],
        };

        $this->flashBulkResult($done, $errors, $label[0], $label[1], $label[2], $label[3]);

        if ($done > 0) {
            $this->logAction(
                AdminActionService::ACTION_BOOK_BULK,
                'book',
                null,
                sprintf('%s: %d', $action, $done),
            );
            $this->invalidateMediaSummary();
        }

        return $this->redirect($redirect);
    }

    private function invalidateMediaSummary(): void
    {
        $this->mediaLibrarySummaryService?->clearCache();
    }

    private function restoreFromTrash(Book $book): bool
    {
        $slugChanged = false;

        if ($this->bookRepository->slugExists((string) $book->slug, (int) $book->id)) {
            $book->slug = $this->uniqueSlug((string) $book->slug, (int) $book->id);
            $book->save();
            $slugChanged = true;
        }

        $this->bookRepository->restore($book);

        return $slugChanged;
    }

    private function findBook(int $id): Book
    {
        $book = $this->bookRepository->findById($id);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        $this->requireContentAccess((int) $book->author_id);

        return $book;
    }

    private function findBookWithChapters(int $id): Book
    {
        $book = $this->bookRepository->findByIdWithChapters($id);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        $this->requireContentAccess((int) $book->author_id);

        return $book;
    }

    private function findBookWithTrashed(int $id): Book
    {
        $book = $this->bookRepository->findByIdWithTrashed($id);

        if ($book === null) {
            throw new NotFoundException('Книга не найдена.');
        }

        $this->requireContentAccess((int) $book->author_id);

        return $book;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function formInput(array $body): array
    {
        $sortOrder = is_string($body['sort_order'] ?? null) ? trim($body['sort_order']) : '';

        return [
            'type' => is_string($body['type'] ?? null) ? trim($body['type']) : BookType::Book->value,
            'title' => is_string($body['title'] ?? null) ? trim($body['title']) : '',
            'slug' => is_string($body['slug'] ?? null) ? trim($body['slug']) : '',
            'subtitle' => is_string($body['subtitle'] ?? null) ? trim($body['subtitle']) : '',
            'annotation' => is_string($body['annotation'] ?? null) ? trim($body['annotation']) : '',
            'meta_description' => is_string($body['meta_description'] ?? null) ? trim($body['meta_description']) : '',
            'cover_path' => is_string($body['cover_path'] ?? null) ? trim($body['cover_path']) : '',
            'status' => is_string($body['status'] ?? null) ? $body['status'] : BookStatus::Draft->value,
            'published_at' => is_string($body['published_at'] ?? null) ? trim($body['published_at']) : '',
            'sort_order' => $sortOrder === '' ? '0' : $sortOrder,
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(array &$form, ?int $bookId): array
    {
        $errors = [];

        if ((string) $form['title'] === '') {
            $errors[] = 'Укажите заголовок книги.';
        } elseif (mb_strlen((string) $form['title']) > 255) {
            $errors[] = 'Заголовок не должен превышать 255 символов.';
        }

        if (BookType::tryFrom((string) $form['type']) === null) {
            $errors[] = 'Выберите корректный тип книги.';
        }

        $status = BookStatus::tryFrom((string) $form['status']);

        if ($status === null) {
            $errors[] = 'Выберите корректный статус книги.';
        }

        if (mb_strlen((string) $form['subtitle']) > 255) {
            $errors[] = 'Подзаголовок не должен превышать 255 символов.';
        }

        if (mb_strlen((string) $form['meta_description']) > 512) {
            $errors[] = 'Meta description не должен превышать 512 символов.';
        }

        if (preg_match('/^-?\d+$/', (string) $form['sort_order']) !== 1) {
            $errors[] = 'Порядок должен быть целым числом.';
        }

        if ((string) $form['published_at'] !== '') {
            try {
                Carbon::createFromFormat('Y-m-d\TH:i', (string) $form['published_at']);
            } catch (\Throwable) {
                $errors[] = 'Укажите корректную дату публикации.';
            }
        }

        if ($status === BookStatus::Published && !$this->bookService->canPublish($bookId !== null ? $this->bookRepository->findById($bookId) : null)) {
            $errors[] = 'Нельзя опубликовать книгу без глав.';
        }

        $slugSource = (string) ($form['slug'] !== '' ? $form['slug'] : $form['title']);
        $slug = Str::slug($slugSource);

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug книги.';
            $form['slug'] = '';
        } else {
            $form['slug'] = $this->uniqueSlug($slug, $bookId);
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(Book $book, array $form): void
    {
        $type = BookType::tryFrom((string) $form['type']) ?? BookType::Book;
        $status = BookStatus::tryFrom((string) $form['status']) ?? BookStatus::Draft;
        $publishedAt = (string) $form['published_at'];
        $subtitle = (string) $form['subtitle'];
        $annotation = (string) $form['annotation'];
        $metaDescription = (string) $form['meta_description'];

        $book->type = $type;
        $book->title = (string) $form['title'];
        $book->slug = (string) $form['slug'];
        $book->subtitle = $subtitle !== '' ? $subtitle : null;
        $book->annotation = $annotation !== '' ? $annotation : null;
        $book->meta_description = $metaDescription !== '' ? $metaDescription : null;
        $book->status = $status;
        $book->sort_order = (int) $form['sort_order'];

        if ($publishedAt !== '') {
            $book->published_at = Carbon::createFromFormat('Y-m-d\TH:i', $publishedAt);
        } elseif ($status === BookStatus::Published) {
            $book->published_at = Carbon::now();
        } else {
            $book->published_at = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function bookToForm(Book $book): array
    {
        $type = $book->type;
        $status = $book->status;

        return [
            'type' => $type instanceof BookType ? $type->value : BookType::Book->value,
            'title' => (string) $book->title,
            'slug' => (string) $book->slug,
            'subtitle' => (string) ($book->subtitle ?? ''),
            'annotation' => (string) ($book->annotation ?? ''),
            'meta_description' => (string) ($book->meta_description ?? ''),
            'cover_path' => (string) ($book->cover_path ?? ''),
            'status' => $status instanceof BookStatus ? $status->value : BookStatus::Draft->value,
            'published_at' => $book->published_at?->format('Y-m-d\TH:i') ?? '',
            'sort_order' => (string) $book->sort_order,
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?Book $book, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $book !== null ? $this->bookToForm($book) : [
                'type' => BookType::Book->value,
                'title' => '',
                'slug' => '',
                'subtitle' => '',
                'annotation' => '',
                'meta_description' => '',
                'cover_path' => '',
                'status' => BookStatus::Draft->value,
                'published_at' => '',
                'sort_order' => '0',
            ];
        }

        return $this->adminView('pages/admin/books/form.html.twig', [
            'active_nav' => 'books',
            'page_title' => $book === null ? 'Новая книга' : 'Редактирование книги',
            'page_subtitle' => $book === null ? 'Создание книги или учебника' : (string) $book->title,
            'book' => $book,
            'book_live' => $book !== null && $book->isLive(),
            'form' => $form,
            'errors' => $errors,
            'can_publish' => $book !== null && !$book->isLive(),
            'can_unpublish' => $book !== null && $book->status === BookStatus::Published,
        ]);
    }

    private function uniqueSlug(string $slug, ?int $bookId): string
    {
        $base = $slug !== '' ? $slug : 'book';
        $candidate = $base;
        $suffix = 2;

        while ($this->bookRepository->slugExists($candidate, $bookId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function coverFile(ServerRequestInterface $request): ?UploadedFileInterface
    {
        $file = $this->uploadedFile($request, 'cover');

        return $file;
    }

    /**
     * @throws DomainException
     */
    private function resolveCoverPath(ServerRequestInterface $request, string $selectedPath): ?string
    {
        $uploaded = $this->bookCoverService->store($this->coverFile($request));

        if ($uploaded !== null) {
            return $uploaded;
        }

        if ($selectedPath === '') {
            return null;
        }

        $normalized = $this->mediaManagerService->normalizeCoverPath($selectedPath);

        if ($normalized === null) {
            throw new DomainException('Выбранная обложка не найдена в медиатеке.');
        }

        return $normalized;
    }

    private function deleteReplacedCover(string $oldCover, string $newCover): void
    {
        if ($oldCover === '' || $oldCover === $newCover) {
            return;
        }

        if (preg_match('#^images/posts/books/[a-f0-9]{24}\.jpg$#', $oldCover) !== 1) {
            return;
        }

        if ($this->mediaReferenceService->countUsages('covers', $oldCover) === 0) {
            $this->bookCoverService->delete($oldCover);
        }
    }
}
