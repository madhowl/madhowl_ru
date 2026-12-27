<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\Page;
use App\Repositories\PageRepository;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Views\FrontView;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PageController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly PageRepository $pageRepository,
        private readonly ContentSanitizer $contentSanitizer,
        private readonly ContentRevisionService $revisions,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $trashed = ($query['trashed'] ?? null) === '1';

        return $this->adminView('pages/admin/pages/index.html.twig', [
            'active_nav' => 'pages',
            'page_title' => $trashed ? 'Корзина страниц' : 'Страницы',
            'page_subtitle' => 'Статические страницы сайта',
            'pages' => $trashed ? $this->pageRepository->findAllInTrash() : $this->pageRepository->findAll(),
            'trashed' => $trashed,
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

        $page = new Page();
        $this->fill($page, $form);
        $this->pageRepository->save($page);
        $this->revisions->record(ContentRevisionService::TYPE_PAGE, $page);

        $this->logAction(AdminActionService::ACTION_PAGE_CREATE, 'page', (int) $page->id, (string) $page->title);
        $this->flash->add('success', 'Страница создана.');

        return $this->redirect('/admin/pages');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $page = $this->findPage((int) ($args['id'] ?? 0));

        return $this->formView($page, [], $this->pageToForm($page));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $page = $this->findPage((int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, (int) $page->id);

        if ($errors !== []) {
            return $this->formView($page, $errors, $form);
        }

        $this->fill($page, $form);
        $this->pageRepository->save($page);
        $this->revisions->record(ContentRevisionService::TYPE_PAGE, $page);

        $this->logAction(AdminActionService::ACTION_PAGE_UPDATE, 'page', (int) $page->id, (string) $page->title);
        $this->flash->add('success', 'Страница обновлена.');

        return $this->redirect('/admin/pages');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $page = $this->findPage((int) ($args['id'] ?? 0));
        $pageId = (int) $page->id;
        $pageTitle = (string) $page->title;
        $this->pageRepository->delete($page);
        $this->logAction(AdminActionService::ACTION_PAGE_TRASH, 'page', $pageId, $pageTitle);
        $this->flash->add('success', 'Страница перемещена в корзину.');

        return $this->redirect('/admin/pages');
    }

    public function restore(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $page = $this->findPage((int) ($args['id'] ?? 0), true);

        if (!$page->trashed()) {
            throw new NotFoundException('Страница не найдена в корзине.');
        }

        $this->pageRepository->restore($page);
        $this->logAction(AdminActionService::ACTION_PAGE_RESTORE, 'page', (int) $page->id, (string) $page->title);
        $this->flash->add('success', 'Страница восстановлена.');

        return $this->redirect('/admin/pages');
    }

    public function forceDelete(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $page = $this->findPage((int) ($args['id'] ?? 0), true);

        if (!$page->trashed()) {
            throw new NotFoundException('Страница не найдена в корзине.');
        }

        $pageId = (int) $page->id;
        $pageTitle = (string) $page->title;
        $this->revisions->deleteFor(ContentRevisionService::TYPE_PAGE, $pageId);
        $this->pageRepository->forceDelete($page);
        $this->logAction(AdminActionService::ACTION_PAGE_FORCE_DELETE, 'page', $pageId, $pageTitle);
        $this->flash->add('success', 'Страница удалена окончательно.');

        return $this->redirect('/admin/pages?trashed=1');
    }

    private function findPage(int $id, bool $withTrashed = false): Page
    {
        $page = $withTrashed
            ? $this->pageRepository->findByIdWithTrashed($id)
            : $this->pageRepository->findById($id);

        if ($page === null) {
            throw new NotFoundException('Страница не найдена.');
        }

        return $page;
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
            'meta_description' => is_string($body['meta_description'] ?? null) ? trim($body['meta_description']) : '',
            'show_in_footer' => ($body['show_in_footer'] ?? null) === '1',
            'sort_order' => $sortOrder === '' ? '0' : $sortOrder,
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(array &$form, ?int $pageId): array
    {
        $errors = [];

        if ((string) $form['title'] === '') {
            $errors[] = 'Укажите заголовок страницы.';
        } elseif (mb_strlen((string) $form['title']) > 255) {
            $errors[] = 'Заголовок не должен превышать 255 символов.';
        }

        $baseSlug = Str::slug((string) ($form['slug'] !== '' ? $form['slug'] : $form['title']));
        $slug = $this->uniqueSlug($baseSlug, $pageId);
        $form['slug'] = $slug;

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug страницы.';
        }

        if (mb_strlen((string) $form['meta_description']) > 512) {
            $errors[] = 'Meta description не должен превышать 512 символов.';
        }

        if (preg_match('/^-?\d+$/', (string) $form['sort_order']) !== 1) {
            $errors[] = 'Порядок должен быть целым числом.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(Page $page, array $form): void
    {
        $content = $this->contentSanitizer->sanitize((string) $form['content']);

        $page->title = (string) $form['title'];
        $page->slug = (string) $form['slug'];
        $page->content = $content !== '' ? $content : null;
        $page->meta_description = (string) $form['meta_description'] !== ''
            ? (string) $form['meta_description']
            : null;
        $page->show_in_footer = (bool) $form['show_in_footer'];
        $page->sort_order = (int) $form['sort_order'];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageToForm(Page $page): array
    {
        return [
            'title' => (string) $page->title,
            'slug' => (string) $page->slug,
            'content' => (string) ($page->content ?? ''),
            'meta_description' => (string) ($page->meta_description ?? ''),
            'show_in_footer' => (bool) $page->show_in_footer,
            'sort_order' => (string) $page->sort_order,
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?Page $page, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $page !== null ? $this->pageToForm($page) : [
                'title' => '',
                'slug' => '',
                'content' => '',
                'meta_description' => '',
                'show_in_footer' => false,
                'sort_order' => '0',
            ];
        }

        return $this->adminView('pages/admin/pages/form.html.twig', [
            'active_nav' => 'pages',
            'page_title' => $page === null ? 'Новая страница' : 'Редактирование страницы',
            'page_subtitle' => $page === null ? 'Создание статической страницы' : (string) $page->title,
            'page' => $page,
            'form' => $form,
            'errors' => $errors,
        ]);
    }

    private function uniqueSlug(string $slug, ?int $pageId): string
    {
        $base = $slug !== '' ? $slug : 'page';
        $candidate = $base;
        $suffix = 2;

        while ($this->pageRepository->slugExists($candidate, $pageId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }
}
