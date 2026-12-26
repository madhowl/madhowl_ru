<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\Tag;
use App\Repositories\TagRepository;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Illuminate\Support\Str;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class TagController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly TagRepository $tagRepository,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(): ResponseInterface
    {
        return $this->adminView('pages/admin/tags/index.html.twig', [
            'active_nav' => 'tags',
            'page_title' => 'Теги',
            'page_subtitle' => 'Метки публикаций',
            'tags' => $this->tagRepository->findAllWithCounts(),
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

        $tag = new Tag();
        $this->fill($tag, $form);
        $this->tagRepository->save($tag);

        $this->logAction(AdminActionService::ACTION_TAG_CREATE, 'tag', (int) $tag->id, (string) $tag->name);
        $this->flash->add('success', 'Тег создан.');

        return $this->redirect('/admin/tags');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $tag = $this->findTag((int) ($args['id'] ?? 0));

        return $this->formView($tag, [], $this->tagToForm($tag));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $tag = $this->findTag((int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, (int) $tag->id);

        if ($errors !== []) {
            return $this->formView($tag, $errors, $form);
        }

        $this->fill($tag, $form);
        $this->tagRepository->save($tag);

        $this->logAction(AdminActionService::ACTION_TAG_UPDATE, 'tag', (int) $tag->id, (string) $tag->name);
        $this->flash->add('success', 'Тег обновлён.');

        return $this->redirect('/admin/tags');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $tag = $this->findTag((int) ($args['id'] ?? 0));
        $articleCount = $this->tagRepository->countLinkedArticles($tag);

        if ($articleCount > 0 && ($this->body($request)['confirm_detach'] ?? null) !== '1') {
            $this->flash->add('warning', sprintf(
                'Будет отвязано %d %s. Подтвердите удаление тега «%s».',
                $articleCount,
                $this->pluralize($articleCount, 'статья', 'статьи', 'статей'),
                (string) $tag->name,
            ));

            return $this->redirect('/admin/tags');
        }

        $tagId = (int) $tag->id;
        $tagName = (string) $tag->name;
        $this->tagRepository->delete($tag);
        $this->logAction(AdminActionService::ACTION_TAG_DELETE, 'tag', $tagId, $tagName);
        $this->flash->add(
            'success',
            $articleCount > 0
                ? sprintf('Тег удалён. Отвязано статей: %d.', $articleCount)
                : 'Тег удалён.',
        );

        return $this->redirect('/admin/tags');
    }

    private function findTag(int $id): Tag
    {
        $tag = $this->tagRepository->findById($id);

        if ($tag === null) {
            throw new NotFoundException('Тег не найден.');
        }

        return $tag;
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
            'description' => is_string($body['description'] ?? null) ? trim($body['description']) : '',
            'meta_title' => is_string($body['meta_title'] ?? null) ? trim($body['meta_title']) : '',
            'meta_description' => is_string($body['meta_description'] ?? null) ? trim($body['meta_description']) : '',
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<int, string>
     */
    private function validate(array &$form, ?int $tagId): array
    {
        $errors = [];

        if ((string) $form['name'] === '') {
            $errors[] = 'Укажите название тега.';
        }

        $baseSlug = Str::slug((string) ($form['slug'] !== '' ? $form['slug'] : $form['name']));
        $slug = $this->uniqueSlug($baseSlug, $tagId);
        $form['slug'] = $slug;

        if ($slug === '') {
            $errors[] = 'Не удалось сформировать slug тега.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(Tag $tag, array $form): void
    {
        $tag->name = (string) $form['name'];
        $tag->slug = (string) $form['slug'];
        $tag->description = (string) $form['description'] !== '' ? (string) $form['description'] : null;
        $tag->meta_title = (string) $form['meta_title'] !== '' ? (string) $form['meta_title'] : null;
        $tag->meta_description = (string) $form['meta_description'] !== '' ? (string) $form['meta_description'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function tagToForm(Tag $tag): array
    {
        return [
            'name' => (string) $tag->name,
            'slug' => (string) $tag->slug,
            'description' => (string) ($tag->description ?? ''),
            'meta_title' => (string) ($tag->meta_title ?? ''),
            'meta_description' => (string) ($tag->meta_description ?? ''),
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?Tag $tag, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $tag !== null ? $this->tagToForm($tag) : [
                'name' => '',
                'slug' => '',
                'description' => '',
                'meta_title' => '',
                'meta_description' => '',
            ];
        }

        return $this->adminView('pages/admin/tags/form.html.twig', [
            'active_nav' => 'tags',
            'page_title' => $tag === null ? 'Новый тег' : 'Редактирование тега',
            'page_subtitle' => $tag === null ? 'Создание метки' : (string) $tag->name,
            'tag' => $tag,
            'form' => $form,
            'errors' => $errors,
        ]);
    }

    private function uniqueSlug(string $slug, ?int $tagId): string
    {
        $base = $slug !== '' ? $slug : 'tag';
        $candidate = $base;
        $suffix = 2;

        while ($this->tagRepository->slugExists($candidate, $tagId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }
}
