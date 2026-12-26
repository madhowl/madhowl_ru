<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\Category;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Views\FrontView;
use DomainException;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CategoryController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly CategoryService $categoryService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(): ResponseInterface
    {
        return $this->adminView('pages/admin/categories/index.html.twig', [
            'active_nav' => 'categories',
            'page_title' => 'Категории',
            'page_subtitle' => 'Иерархия разделов блога',
            'categories' => $this->categoryService->getFlatOptionsWithArticleCounts(),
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

        $category = new Category();
        $this->fill($category, $form);

        try {
            $this->categoryService->save($category);
        } catch (DomainException $exception) {
            return $this->formView(null, [$exception->getMessage()], $form);
        }

        $this->logAction(
            AdminActionService::ACTION_CATEGORY_CREATE,
            'category',
            (int) $category->id,
            (string) $category->name,
        );
        $this->flash->add('success', 'Категория создана.');

        return $this->redirect('/admin/categories');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $category = $this->findCategory((int) ($args['id'] ?? 0));

        return $this->formView($category, [], $this->categoryToForm($category));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $category = $this->findCategory((int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, (int) $category->id);

        if ($errors !== []) {
            return $this->formView($category, $errors, $form);
        }

        $this->fill($category, $form);

        try {
            $this->categoryService->save($category);
        } catch (DomainException $exception) {
            return $this->formView($category, [$exception->getMessage()], $form);
        }

        $this->logAction(
            AdminActionService::ACTION_CATEGORY_UPDATE,
            'category',
            (int) $category->id,
            (string) $category->name,
        );
        $this->flash->add('success', 'Категория обновлена.');

        return $this->redirect('/admin/categories');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $category = $this->findCategory((int) ($args['id'] ?? 0));
        $articleCount = $this->categoryService->countLinkedArticles($category);

        if ($articleCount > 0 && ($this->body($request)['confirm_detach'] ?? null) !== '1') {
            $this->flash->add('warning', sprintf(
                'Будет отвязано %d %s. Подтвердите удаление категории «%s».',
                $articleCount,
                $this->pluralize($articleCount, 'статья', 'статьи', 'статей'),
                (string) $category->name,
            ));

            return $this->redirect('/admin/categories');
        }

        $categoryId = (int) $category->id;
        $categoryName = (string) $category->name;
        $this->categoryService->delete($category);
        $this->logAction(AdminActionService::ACTION_CATEGORY_DELETE, 'category', $categoryId, $categoryName);
        $this->flash->add(
            'success',
            $articleCount > 0
                ? sprintf(
                    'Категория удалена. Отвязано статей: %d. Дочерние категории стали корневыми.',
                    $articleCount,
                )
                : 'Категория удалена. Дочерние категории стали корневыми.',
        );

        return $this->redirect('/admin/categories');
    }

    private function findCategory(int $id): Category
    {
        $category = $this->categoryService->getById($id);

        if ($category === null) {
            throw new NotFoundException('Категория не найдена.');
        }

        return $category;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function formInput(array $body): array
    {
        return [
            'name' => is_string($body['name'] ?? null) ? trim($body['name']) : '',
            'slug' => is_string($body['slug'] ?? null) ? trim($body['slug']) : '',
            'parent_id' => is_string($body['parent_id'] ?? null) ? trim($body['parent_id']) : '',
            'sort_order' => is_string($body['sort_order'] ?? null) ? (int) $body['sort_order'] : 0,
            'description' => is_string($body['description'] ?? null) ? trim($body['description']) : '',
            'meta_title' => is_string($body['meta_title'] ?? null) ? trim($body['meta_title']) : '',
            'meta_description' => is_string($body['meta_description'] ?? null) ? trim($body['meta_description']) : '',
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(array &$form, ?int $categoryId): array
    {
        $errors = [];

        if ((string) $form['name'] === '') {
            $errors[] = 'Укажите название категории.';
        }

        $baseSlug = Str::slug((string) ($form['slug'] !== '' ? $form['slug'] : $form['name']));
        $slug = $this->uniqueSlug($baseSlug, $categoryId);
        $form['slug'] = $slug;

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug категории.';
        }

        $allowedParents = array_column($this->categoryService->getFlatOptions($categoryId), 'id');
        $parentId = (string) $form['parent_id'];

        if ($parentId !== '') {
            if (!ctype_digit($parentId) || !in_array((int) $parentId, $allowedParents, true)) {
                $errors[] = 'Выберите корректную родительскую категорию.';
            } else {
                $form['parent_id'] = (int) $parentId;
            }
        } else {
            $form['parent_id'] = null;
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(Category $category, array $form): void
    {
        $category->name = (string) $form['name'];
        $category->slug = (string) $form['slug'];
        $category->parent_id = $form['parent_id'];
        $category->sort_order = (int) $form['sort_order'];
        $category->description = (string) $form['description'] !== '' ? (string) $form['description'] : null;
        $category->meta_title = (string) $form['meta_title'] !== '' ? (string) $form['meta_title'] : null;
        $category->meta_description = (string) $form['meta_description'] !== '' ? (string) $form['meta_description'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryToForm(Category $category): array
    {
        return [
            'name' => (string) $category->name,
            'slug' => (string) $category->slug,
            'parent_id' => $category->parent_id === null ? '' : (string) $category->parent_id,
            'sort_order' => (int) $category->sort_order,
            'description' => (string) ($category->description ?? ''),
            'meta_title' => (string) ($category->meta_title ?? ''),
            'meta_description' => (string) ($category->meta_description ?? ''),
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?Category $category, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $category !== null ? $this->categoryToForm($category) : [
                'name' => '',
                'slug' => '',
                'parent_id' => '',
                'sort_order' => 0,
                'description' => '',
                'meta_title' => '',
                'meta_description' => '',
            ];
        }

        return $this->adminView('pages/admin/categories/form.html.twig', [
            'active_nav' => 'categories',
            'page_title' => $category === null ? 'Новая категория' : 'Редактирование категории',
            'page_subtitle' => $category === null ? 'Создание раздела' : (string) $category->name,
            'category' => $category,
            'form' => $form,
            'errors' => $errors,
            'parent_options' => $this->categoryService->getFlatOptions($category?->id),
        ]);
    }

    private function uniqueSlug(string $slug, ?int $categoryId): string
    {
        $base = $slug !== '' ? $slug : 'category';
        $candidate = $base;
        $suffix = 2;

        while ($this->categoryService->slugExists($candidate, $categoryId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }
}
