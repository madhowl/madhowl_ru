<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Filters\ArticleListFilter;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Security\RedirectValidator;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Services\CoverImageService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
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

final class ArticleController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly UserRepository $userRepository,
        private readonly CoverImageService $coverImageService,
        private readonly MediaManagerService $mediaManagerService,
        private readonly PaginationPresenter $paginationPresenter,
        private readonly ContentSanitizer $contentSanitizer,
        private readonly SeoService $seoService,
        private readonly RedirectValidator $redirectValidator,
        private readonly ViewService $viewService,
        private readonly ContentRevisionService $revisions,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
        private readonly ?MediaLibrarySummaryService $mediaLibrarySummaryService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $filter = ArticleListFilter::fromQuery($request->getQueryParams());
        $page = $this->articleRepository->paginateForAdmin($filter);

        $viewCounts = $this->viewService->totalsFor(
            ViewTarget::Article,
            $page->items->map(static fn(Article $article): int => (int) $article->id)->all(),
        );

        $posts = $page->items->map(function (Article $article) use ($viewCounts): array {
            $status = $article->status;
            $statusValue = $status instanceof ArticleStatus ? $status->value : (string) $status;
            $scheduled = $article->isScheduled();
            $category = $article->categories->first();
            $live = $article->isLive();
            $isTrashed = $article->trashed();

            return [
                'id' => (int) $article->id,
                'title' => (string) $article->title,
                'slug' => (string) $article->slug,
                'views' => $viewCounts[(int) $article->id] ?? 0,
                'status' => $scheduled ? 'scheduled' : $statusValue,
                'date' => $isTrashed
                    ? ($article->deleted_at?->format('d.m.Y H:i') ?? '')
                    : ($scheduled
                        ? ($article->published_at?->format('d.m.Y') ?? '')
                        : ($article->created_at?->format('d.m.Y') ?? '')),
                'category' => $category->name ?? 'Без категории',
                'author' => (string) ($article->author->name ?? ''),
                'edit_url' => '/admin/articles/' . $article->id . '/edit',
                'preview_url' => '/admin/articles/' . $article->id . '/preview',
                'view_url' => '/post/' . $article->slug,
                'is_live' => $live && !$isTrashed,
                'is_trashed' => $isTrashed,
                'can_publish' => !$isTrashed && !$live,
                'can_unpublish' => !$isTrashed && $statusValue === ArticleStatus::Published->value,
                'can_manage' => $this->canManageContent((int) $article->author_id),
            ];
        })->all();

        $filters = $filter->toQuery();
        $currentQuery = $filters;

        if ($page->currentPage > 1) {
            $currentQuery['page'] = $page->currentPage;
        }

        $query = http_build_query($currentQuery);
        $currentUrl = '/admin/articles' . ($query !== '' ? '?' . $query : '');
        $trashed = $filter->trashed;

        return $this->adminView('pages/admin/articles/index.html.twig', [
            'active_nav' => 'articles',
            'page_title' => $trashed ? 'Корзина статей' : 'Статьи',
            'page_subtitle' => 'Управление публикациями блога',
            'posts' => $posts,
            'filters' => $filters,
            'current_sort' => $filter->sort,
            'current_dir' => $filter->dir,
            'per_page' => $filter->perPage,
            'trashed' => $trashed,
            'category_options' => $this->categoryService->getFlatOptions(),
            'tag_options' => $this->tagRepository->findAll(),
            'author_options' => $this->userRepository->findAll(),
            'pagination' => $this->paginationPresenter->present($page, '/admin/articles', $filters),
            'current_url' => $currentUrl,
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
            $cover = $this->resolveCoverPath($request, (string) $form['cover_path']);

            if ($cover !== null) {
                $article->cover_path = $cover;
            }

            $this->articleRepository->save($article, $form['category_ids'], $form['tag_ids']);
        } catch (DomainException $exception) {
            return $this->formView(null, [$exception->getMessage()], $form);
        }

        $this->revisions->record(ContentRevisionService::TYPE_ARTICLE, $article);
        $this->logAction(
            AdminActionService::ACTION_ARTICLE_CREATE,
            'article',
            (int) $article->id,
            (string) $article->title,
        );
        $this->flash->add('success', 'Статья создана.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/articles/' . $article->id . '/edit');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));

        return $this->formView($article, [], $this->articleToForm($article));
    }

    public function preview(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $this->categoryService->attachCategoryDataToArticles([$article]);

        $categoryIds = $article->categories
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();

        $relatedPosts = $this->articleRepository->findRelatedPublished((int) $article->id, $categoryIds, 3);
        $this->categoryService->attachCategoryDataToArticles($relatedPosts);

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Статьи', 'url' => '/admin/articles'],
            ['label' => (string) $article->title],
        ];

        $description = trim((string) ($article->excerpt ?? ''));

        if ($description === '') {
            $description = mb_substr(trim(strip_tags((string) $article->content)), 0, 200);
        }

        $html = $this->frontView->postPage([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title((string) $article->title),
                $description,
                null,
                'article',
                $breadcrumbs,
            ),
            'post' => $article,
            'preview' => true,
            'related_posts' => $relatedPosts,
            'previous_post' => null,
            'next_post' => null,
            'share_url' => '',
            'breadcrumbs' => $breadcrumbs,
            'active_nav' => 'blog',
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }

    public function publish(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $this->articleRepository->publishNow($article);
        $this->logAction(
            AdminActionService::ACTION_ARTICLE_PUBLISH,
            'article',
            (int) $article->id,
            (string) $article->title,
        );
        $this->flash->add('success', 'Статья опубликована.');
        $body = $this->body($request);

        return $this->redirect($this->redirectValidator->validate(
            $body['redirect'] ?? null,
            '/admin/articles'
        ));
    }

    public function unpublish(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $this->articleRepository->unpublish($article);
        $this->logAction(
            AdminActionService::ACTION_ARTICLE_UNPUBLISH,
            'article',
            (int) $article->id,
            (string) $article->title,
        );
        $this->flash->add('success', 'Статья снята с публикации.');
        $body = $this->body($request);

        return $this->redirect($this->redirectValidator->validate(
            $body['redirect'] ?? null,
            '/admin/articles'
        ));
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
        $removeCover = !empty($body['remove_cover']);

        $this->fill($article, $form);

        try {
            $newCover = $removeCover ? null : $this->resolveCoverPath($request, (string) $form['cover_path']);

            if ($removeCover) {
                $article->cover_path = null;
            } elseif ($newCover !== null) {
                $article->cover_path = $newCover;
            }

            $this->articleRepository->save($article, $form['category_ids'], $form['tag_ids']);
        } catch (DomainException $exception) {
            return $this->formView($article, [$exception->getMessage()], $form);
        }

        $this->revisions->record(ContentRevisionService::TYPE_ARTICLE, $article);
        $this->deleteReplacedCover($oldCover, (string) ($article->cover_path ?? ''));
        $this->logAction(
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            (int) $article->id,
            (string) $article->title,
        );

        $this->flash->add('success', 'Статья обновлена.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/articles/' . $article->id . '/edit');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0));
        $articleId = (int) $article->id;
        $articleTitle = (string) $article->title;
        $this->articleRepository->delete($article);
        $this->logAction(AdminActionService::ACTION_ARTICLE_TRASH, 'article', $articleId, $articleTitle);

        $this->flash->add('success', 'Статья перемещена в корзину.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/articles');
    }

    public function restore(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0), true);

        if (!$article->trashed()) {
            throw new NotFoundException('Статья не найдена в корзине.');
        }

        $this->articleRepository->restore($article);
        $this->logAction(
            AdminActionService::ACTION_ARTICLE_RESTORE,
            'article',
            (int) $article->id,
            (string) $article->title,
        );
        $this->flash->add('success', 'Статья восстановлена.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/articles');
    }

    public function forceDelete(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $article = $this->findArticle((int) ($args['id'] ?? 0), true);

        if (!$article->trashed()) {
            throw new NotFoundException('Статья не найдена в корзине.');
        }

        $articleId = (int) $article->id;
        $articleTitle = (string) $article->title;
        $cover = (string) ($article->cover_path ?? '');
        $this->revisions->deleteFor(ContentRevisionService::TYPE_ARTICLE, $articleId);
        $this->articleRepository->forceDelete($article);
        $this->viewService->forget(ViewTarget::Article, $articleId);
        $this->deleteReplacedCover($cover, '');
        $this->logAction(AdminActionService::ACTION_ARTICLE_FORCE_DELETE, 'article', $articleId, $articleTitle);

        $this->flash->add('success', 'Статья удалена окончательно.');
        $this->invalidateMediaSummary();

        return $this->redirect('/admin/articles?trashed=1');
    }

    public function bulk(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $body = $this->body($request);
        $redirect = $this->redirectValidator->validate($body['redirect'] ?? null, '/admin/articles');
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        $ids = $this->parseIds($body['ids'] ?? null);

        if (!in_array($action, [
            'publish',
            'unpublish',
            'trash',
            'restore',
            'force_delete',
            'replace_categories',
        ], true)) {
            $this->flash->add('error', 'Неизвестное массовое действие.');

            return $this->redirect($redirect);
        }

        if ($ids === []) {
            $this->flash->add('error', 'Выберите статьи для массового действия.');

            return $this->redirect($redirect);
        }

        if ($action === 'replace_categories') {
            $validCategoryIds = array_map(
                static fn(array $option): int => (int) $option['id'],
                $this->categoryService->getFlatOptions(),
            );
            $rawCategoryIds = $this->parseIds($body['category_ids'] ?? null);
            $categoryIds = array_values(array_intersect($rawCategoryIds, $validCategoryIds));

            if ($rawCategoryIds !== [] && $categoryIds === [] && array_diff($rawCategoryIds, $validCategoryIds) !== []) {
                $this->flash->add('error', 'Выбрана несуществующая категория.');

                return $this->redirect($redirect);
            }

            $done = 0;
            $errors = [];

            foreach ($ids as $id) {
                $article = $this->articleRepository->findByIdWithRelations($id, true);

                if ($article === null) {
                    $errors[] = sprintf('Статья #%d не найдена.', $id);

                    continue;
                }

                if ($article->trashed()) {
                    $errors[] = sprintf('«%s» находится в корзине.', (string) $article->title);

                    continue;
                }

                if (!$this->canManageContent((int) $article->author_id)) {
                    $errors[] = sprintf(
                        '«%s»: недостаточно прав для работы с чужим материалом.',
                        (string) $article->title
                    );

                    continue;
                }

                $this->articleRepository->replaceCategories($article, $categoryIds);
                ++$done;
            }

            $this->flashBulkResult($done, $errors, 'Категории заменены у', 'статья', 'статьи', 'статей');

            if ($done > 0) {
                $this->logAction(
                    AdminActionService::ACTION_ARTICLE_REPLACE_CATEGORIES,
                    'article',
                    null,
                    sprintf('Изменено статей: %d', $done),
                );
                $this->invalidateMediaSummary();
            }

            return $this->redirect($redirect);
        }

        $done = 0;
        $errors = [];

        foreach ($ids as $id) {
            $article = $this->articleRepository->findByIdWithRelations($id, true);

            if ($article === null) {
                $errors[] = sprintf('Статья #%d не найдена.', $id);

                continue;
            }

            $title = (string) $article->title;

            if (!$this->canManageContent((int) $article->author_id)) {
                $errors[] = sprintf('«%s»: недостаточно прав для работы с чужим материалом.', $title);

                continue;
            }

            try {
                switch ($action) {
                    case 'publish':
                        if ($article->trashed()) {
                            $errors[] = sprintf('«%s» находится в корзине.', $title);

                            continue 2;
                        }

                        if ($article->isLive()) {
                            $errors[] = sprintf('«%s» уже опубликована.', $title);

                            continue 2;
                        }

                        $this->articleRepository->publishNow($article);
                        ++$done;
                        break;

                    case 'unpublish':
                        if ($article->trashed()) {
                            $errors[] = sprintf('«%s» находится в корзине.', $title);

                            continue 2;
                        }

                        if ($article->status !== ArticleStatus::Published) {
                            $errors[] = sprintf('«%s» не опубликована.', $title);

                            continue 2;
                        }

                        $this->articleRepository->unpublish($article);
                        ++$done;
                        break;

                    case 'trash':
                        if ($article->trashed()) {
                            $errors[] = sprintf('«%s» уже в корзине.', $title);

                            continue 2;
                        }

                        $this->articleRepository->delete($article);
                        ++$done;
                        break;

                    case 'restore':
                        if (!$article->trashed()) {
                            $errors[] = sprintf('«%s» не находится в корзине.', $title);

                            continue 2;
                        }

                        $this->articleRepository->restore($article);
                        ++$done;
                        break;

                    case 'force_delete':
                        if (!$article->trashed()) {
                            $errors[] = sprintf('«%s» не находится в корзине.', $title);

                            continue 2;
                        }

                        $cover = (string) ($article->cover_path ?? '');
                        $this->revisions->deleteFor(ContentRevisionService::TYPE_ARTICLE, (int) $article->id);
                        $this->articleRepository->forceDelete($article);
                        $this->viewService->forget(ViewTarget::Article, (int) $article->id);
                        $this->deleteReplacedCover($cover, '');
                        ++$done;
                        break;
                }
            } catch (DomainException $exception) {
                $errors[] = sprintf('«%s»: %s', $title, $exception->getMessage());
            }
        }

        $label = match ($action) {
            'publish' => ['Опубликовано', 'статья', 'статьи', 'статей'],
            'unpublish' => ['Снято с публикации', 'статья', 'статьи', 'статей'],
            'trash' => ['Перемещено в корзину', 'статья', 'статьи', 'статей'],
            'restore' => ['Восстановлено', 'статья', 'статьи', 'статей'],
            default => ['Удалено окончательно', 'статья', 'статьи', 'статей'],
        };

        $this->flashBulkResult($done, $errors, $label[0], $label[1], $label[2], $label[3]);

        if ($done > 0) {
            $this->logAction(
                AdminActionService::ACTION_ARTICLE_BULK,
                'article',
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

    private function findArticle(int $id, bool $withTrashed = false): Article
    {
        $article = $this->articleRepository->findByIdWithRelations($id, $withTrashed);

        if ($article === null) {
            throw new NotFoundException('Статья не найдена.');
        }

        $this->requireContentAccess((int) $article->author_id);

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
            'cover_path' => is_string($body['cover_path'] ?? null) ? trim($body['cover_path']) : '',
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
        $article->content = $this->contentSanitizer->sanitize((string) $form['content']);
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
            'cover_path' => (string) ($article->cover_path ?? ''),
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
                'cover_path' => '',
                'status' => ArticleStatus::Draft->value,
                'published_at' => '',
                'category_ids' => [],
                'tag_ids' => [],
            ];
        }

        $currentUrl = $article === null ? '/admin/articles/create' : '/admin/articles/' . $article->id . '/edit';
        $canUnpublish = $article !== null && $article->status === ArticleStatus::Published;

        return $this->adminView('pages/admin/articles/form.html.twig', [
            'active_nav' => 'articles',
            'page_title' => $article === null ? 'Новая статья' : 'Редактирование статьи',
            'page_subtitle' => $article === null ? 'Создание публикации' : (string) $article->title,
            'article' => $article,
            'form' => $form,
            'errors' => $errors,
            'category_options' => $this->categoryService->getFlatOptions(),
            'tags' => $this->tagRepository->findAll(),
            'current_url' => $currentUrl,
            'can_publish' => $article !== null && !$article->isLive(),
            'can_unpublish' => $canUnpublish,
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
     * @throws DomainException
     */
    private function resolveCoverPath(ServerRequestInterface $request, string $selectedPath): ?string
    {
        $uploaded = $this->coverImageService->store($this->coverFile($request));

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

        // Файлы из медиатеки не удаляем автоматически: их могут использовать другие статьи.
        if (preg_match('#^images/posts/(?:[A-Za-z0-9][A-Za-z0-9_-]*/)*[a-f0-9]{24}\.jpg$#', $oldCover) !== 1) {
            return;
        }

        if ($this->articleRepository->countByCoverPath($oldCover) === 0) {
            $this->coverImageService->delete($oldCover);
        }
    }
}
