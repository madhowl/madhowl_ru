<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Services\CoverImageService;
use App\Views\FrontView;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class ArticleController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly CoverImageService $coverImageService,
        private readonly PaginationPresenter $paginationPresenter,
    ) {
        parent::__construct($authService, $flash, $frontView);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $search = is_string($queryParams['q'] ?? null) ? trim($queryParams['q']) : '';
        $status = is_string($queryParams['status'] ?? null) ? ArticleStatus::tryFrom($queryParams['status']) : null;
        $categoryId = isset($queryParams['category']) && is_numeric($queryParams['category'])
            ? (int) $queryParams['category']
            : null;

        $page = $this->articleRepository->paginateForAdmin(
            $this->currentPage($request),
            20,
            $search,
            $status,
            $categoryId
        );

        $posts = $page->items->map(static function (Article $article): array {
            $status = $article->status;
            $category = $article->categories->first();

            return [
                'id' => (int) $article->id,
                'title' => (string) $article->title,
                'slug' => (string) $article->slug,
                'status' => $status instanceof ArticleStatus ? $status->value : (string) $status,
                'date' => $article->created_at?->format('d.m.Y') ?? '',
                'category' => $category->name ?? 'Без категории',
                'edit_url' => '/admin/articles/' . $article->id . '/edit',
                'view_url' => '/post/' . $article->slug,
            ];
        })->all();

        $filters = array_filter([
            'q' => $search !== '' ? $search : null,
            'status' => $status?->value,
            'category' => $categoryId,
        ], static fn(mixed $value): bool => $value !== null);

        return $this->adminView('pages/admin/articles/index.html.twig', [
            'active_nav' => 'articles',
            'page_title' => 'Статьи',
            'page_subtitle' => 'Управление публикациями блога',
            'posts' => $posts,
            'filters' => $filters,
            'category_options' => $this->categoryService->getFlatOptions(),
            'pagination' => $this->paginationPresenter->present($page, '/admin/articles', $filters),
        ]);
    }

    public function create(): ResponseInterface
    {
        return $this->formView(null, [], []);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $form = $this->formInput($body);
        $errors = $this->validate($form);

        if ($errors !== []) {
            return $this->formView(null, $errors, $form);
        }

        $user = $this->authService->user();
        $article = new Article();
        $article->author_id = (int) $user?->id;
        $this->fill($article, $form);

        try {
            $cover = $this->coverImageService->store($this->coverFile($request));

            if ($cover !== null) {
                $article->cover_path = $cover;
            }

            $this->articleRepository->save($article, $form['category_ids'], $form['tag_ids']);
        } catch (DomainException $exception) {
            return $this->formView(null, [$exception->getMessage()], $form);
        }

        $this->flash->add('success', 'Статья создана.');

        return $this->redirect('/admin/articles/' . $article->id . '/edit');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));

        return $this->formView($article, [], $this->articleToForm($article));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $body = $this->body($request);
        $form = $this->formInput($body);
        $errors = $this->validate($form, (int) $article->id);

        if ($errors !== []) {
            return $this->formView($article, $errors, $form);
        }

        $oldCover = (string) ($article->cover_path ?? '');
        $newCover = null;
        $removeCover = !empty($body['remove_cover']);

        $this->fill($article, $form);

        try {
            $newCover = $this->coverImageService->store($this->coverFile($request));

            if ($newCover !== null) {
                $article->cover_path = $newCover;
            } elseif ($removeCover) {
                $article->cover_path = null;
            }

            $this->articleRepository->save($article, $form['category_ids'], $form['tag_ids']);
        } catch (DomainException $exception) {
            return $this->formView($article, [$exception->getMessage()], $form);
        }

        if ($oldCover !== '' && ($newCover !== null || $removeCover)) {
            $this->coverImageService->delete($oldCover);
        }

        $this->flash->add('success', 'Статья обновлена.');

        return $this->redirect('/admin/articles/' . $article->id . '/edit');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $cover = $article->cover_path;
        $this->articleRepository->delete($article);
        $this->coverImageService->delete($cover);

        $this->flash->add('success', 'Статья удалена.');

        return $this->redirect('/admin/articles');
    }

    private function findArticle(int $id): Article
    {
        $article = $this->articleRepository->findByIdWithRelations($id);

        if ($article === null) {
            throw new NotFoundException('Статья не найдена.');
        }

        return $article;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function formInput(array $body): array
    {
        $categoryIds = $body['category_ids'] ?? [];
        $tagIds = $body['tag_ids'] ?? [];

        return [
            'title' => is_string($body['title'] ?? null) ? trim($body['title']) : '',
            'slug' => is_string($body['slug'] ?? null) ? trim($body['slug']) : '',
            'excerpt' => is_string($body['excerpt'] ?? null) ? trim($body['excerpt']) : '',
            'content' => is_string($body['content'] ?? null) ? $body['content'] : '',
            'status' => is_string($body['status'] ?? null) ? $body['status'] : ArticleStatus::Draft->value,
            'published_at' => is_string($body['published_at'] ?? null) ? trim($body['published_at']) : '',
            'category_ids' => is_array($categoryIds) ? array_values(array_map('intval', $categoryIds)) : [],
            'tag_ids' => is_array($tagIds) ? array_values(array_map('intval', $tagIds)) : [],
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(array &$form, ?int $articleId = null): array
    {
        $errors = [];

        if ((string) $form['title'] === '') {
            $errors[] = 'Укажите заголовок статьи.';
        }

        $slugSource = (string) ($form['slug'] !== '' ? $form['slug'] : $form['title']);
        $slug = Str::slug($slugSource);

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug. Укажите его вручную.';
        }

        if (ArticleStatus::tryFrom((string) $form['status']) === null) {
            $errors[] = 'Выберите корректный статус статьи.';
        }

        if ((string) $form['published_at'] !== '') {
            try {
                Carbon::createFromFormat('Y-m-d\TH:i', (string) $form['published_at']);
            } catch (\Throwable) {
                $errors[] = 'Укажите корректную дату публикации.';
            }
        }

        $form['slug'] = $this->uniqueSlug($slug, $articleId);
        $form['category_ids'] = $this->validCategoryIds($form['category_ids']);
        $form['tag_ids'] = $this->validTagIds($form['tag_ids']);

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(Article $article, array $form): void
    {
        $status = ArticleStatus::tryFrom((string) $form['status']) ?? ArticleStatus::Draft;
        $publishedAt = (string) $form['published_at'];

        $article->title = (string) $form['title'];
        $article->slug = (string) $form['slug'];
        $article->excerpt = (string) $form['excerpt'] !== '' ? (string) $form['excerpt'] : null;
        $article->content = (string) $form['content'];
        $article->status = $status;

        if ($publishedAt !== '') {
            $article->published_at = Carbon::createFromFormat('Y-m-d\TH:i', $publishedAt);
        } elseif ($status === ArticleStatus::Published) {
            $article->published_at = Carbon::now();
        } else {
            $article->published_at = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function articleToForm(Article $article): array
    {
        $status = $article->status;

        return [
            'title' => (string) $article->title,
            'slug' => (string) $article->slug,
            'excerpt' => (string) ($article->excerpt ?? ''),
            'content' => (string) ($article->content ?? ''),
            'status' => $status instanceof ArticleStatus ? $status->value : (string) $status,
            'published_at' => $article->published_at?->format('Y-m-d\TH:i') ?? '',
            'category_ids' => $article->categories->pluck('id')->map(static fn(mixed $id): int => (int) $id)->all(),
            'tag_ids' => $article->tags->pluck('id')->map(static fn(mixed $id): int => (int) $id)->all(),
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?Article $article, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $article !== null ? $this->articleToForm($article) : [
                'title' => '',
                'slug' => '',
                'excerpt' => '',
                'content' => '',
                'status' => ArticleStatus::Draft->value,
                'published_at' => '',
                'category_ids' => [],
                'tag_ids' => [],
            ];
        }

        return $this->adminView('pages/admin/articles/form.html.twig', [
            'active_nav' => 'articles',
            'page_title' => $article === null ? 'Новая статья' : 'Редактирование статьи',
            'page_subtitle' => $article === null ? 'Создание публикации' : (string) $article->title,
            'article' => $article,
            'form' => $form,
            'errors' => $errors,
            'category_options' => $this->categoryService->getFlatOptions(),
            'tags' => $this->tagRepository->findAll(),
        ]);
    }

    private function uniqueSlug(string $slug, ?int $articleId): string
    {
        $base = $slug !== '' ? $slug : 'article';
        $candidate = $base;
        $suffix = 2;

        while ($this->articleRepository->slugExists($candidate, $articleId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    private function validCategoryIds(array $ids): array
    {
        $allowed = array_column($this->categoryService->getFlatOptions(), 'id');

        return array_values(array_intersect($ids, $allowed));
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    private function validTagIds(array $ids): array
    {
        $allowed = $this->tagRepository->findAll()->pluck('id')->map(static fn(mixed $id): int => (int) $id)->all();

        return array_values(array_intersect($ids, $allowed));
    }

    private function coverFile(ServerRequestInterface $request): ?UploadedFileInterface
    {
        $files = $request->getUploadedFiles();
        $file = $files['cover'] ?? null;

        return $file instanceof UploadedFileInterface ? $file : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }
}
