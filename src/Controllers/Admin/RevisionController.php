<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\ContentRevision;
use App\Models\Page;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\ContentRevisionService;
use App\Services\MediaLibrarySummaryService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RevisionController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly ContentRevisionService $revisionService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
        private readonly ?MediaLibrarySummaryService $mediaLibrarySummaryService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $type = (string) ($args['type'] ?? '');
        $id = (int) ($args['id'] ?? 0);
        $subject = $this->requireSubject($type, $id);
        $context = $this->subjectContext($type, $subject);
        $revisions = $this->revisionService->revisions($type, $id)->values();
        $latestId = $revisions->first()?->id;

        $rows = $revisions->map(static function (ContentRevision $revision) use ($type, $id, $latestId): array {
            $snapshot = is_array($revision->snapshot) ? $revision->snapshot : [];
            $title = isset($snapshot['title']) && is_scalar($snapshot['title']) ? (string) $snapshot['title'] : '';
            $slug = isset($snapshot['slug']) && is_scalar($snapshot['slug']) ? (string) $snapshot['slug'] : '';

            return [
                'id' => (int) $revision->id,
                'number' => (int) $revision->revision_number,
                'title' => $title,
                'slug' => $slug,
                'created_at' => $revision->created_at?->format('d.m.Y H:i') ?? '',
                'is_latest' => $revision->id === $latestId,
                'view_url' => '/admin/revisions/' . $type . '/' . $id . '/' . $revision->id,
                'restore_url' => '/admin/revisions/' . $type . '/' . $id . '/' . $revision->id . '/restore',
            ];
        })->all();

        return $this->adminView('pages/admin/revisions/index.html.twig', [
            'active_nav' => $context['active_nav'],
            'page_title' => 'История версий',
            'page_subtitle' => $context['label'] . ': ' . $context['title'],
            'type' => $type,
            'subject_id' => $id,
            'subject_title' => $context['title'],
            'subject_label' => $context['label'],
            'back_url' => $context['edit_url'],
            'preview_url' => $context['preview_url'],
            'revisions' => $rows,
        ]);
    }

    public function show(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $type = (string) ($args['type'] ?? '');
        $id = (int) ($args['id'] ?? 0);
        $revisionId = (int) ($args['revisionId'] ?? 0);
        $subject = $this->requireSubject($type, $id);
        $context = $this->subjectContext($type, $subject);
        $revision = $this->revisionService->findRevision($type, $id, $revisionId);

        if ($revision === null) {
            throw new NotFoundException('Версия не найдена.');
        }

        $snapshot = is_array($revision->snapshot) ? $revision->snapshot : [];
        $fields = [];
        $contentField = ContentRevisionService::contentField($type);

        foreach (ContentRevisionService::fields($type) as $key => $label) {
            if (!array_key_exists($key, $snapshot)) {
                continue;
            }

            $raw = $snapshot[$key];
            $value = is_scalar($raw) ? (string) $raw : '';
            $fields[] = [
                'key' => $key,
                'label' => $label,
                'value' => $value,
                'is_content' => $key === $contentField,
                'is_cover' => $key === 'cover_path',
                'is_empty' => $value === '',
            ];
        }

        return $this->adminView('pages/admin/revisions/show.html.twig', [
            'active_nav' => $context['active_nav'],
            'page_title' => 'Версия #' . $revision->revision_number,
            'page_subtitle' => $context['label'] . ': ' . $context['title'],
            'type' => $type,
            'subject_id' => $id,
            'subject_title' => $context['title'],
            'subject_label' => $context['label'],
            'revision' => [
                'id' => (int) $revision->id,
                'number' => (int) $revision->revision_number,
                'created_at' => $revision->created_at?->format('d.m.Y H:i') ?? '',
            ],
            'fields' => $fields,
            'history_url' => '/admin/revisions/' . $type . '/' . $id,
            'edit_url' => $context['edit_url'],
            'restore_url' => '/admin/revisions/' . $type . '/' . $id . '/' . $revision->id . '/restore',
        ]);
    }

    public function restore(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $type = (string) ($args['type'] ?? '');
        $id = (int) ($args['id'] ?? 0);
        $revisionId = (int) ($args['revisionId'] ?? 0);
        $this->requireSubject($type, $id);
        $result = $this->revisionService->restore($type, $id, $revisionId);

        if ($result === null) {
            throw new NotFoundException('Версия не найдена.');
        }

        $newRevision = $result['revision'];
        $this->logAction(
            AdminActionService::ACTION_REVISION_RESTORE,
            'revision',
            $revisionId,
            sprintf('%s #%d%s', $type, $id, $newRevision !== null ? ' → версия #' . $newRevision->revision_number : ''),
        );
        $this->flash->add(
            'success',
            $newRevision !== null
                ? 'Версия восстановлена и сохранена как новая версия #' . $newRevision->revision_number . '.'
                : 'Версия восстановлена.'
        );

        if ($result['cover_missing']) {
            $this->flash->add(
                'warning',
                'Файл обложки из версии не найден — поле обложки оставлено без изменений.'
            );
        }

        $this->invalidateMediaSummary();

        return $this->redirect('/admin/revisions/' . $type . '/' . $id);
    }

    private function invalidateMediaSummary(): void
    {
        $this->mediaLibrarySummaryService?->clearCache();
    }

    private function requireSubject(string $type, int $id): Article|Book|BookChapter|Page
    {
        if (!$this->revisionService->supports($type)) {
            throw new NotFoundException('Тип материала не найден.');
        }

        $subject = $this->revisionService->findSubject($type, $id);

        if ($subject === null) {
            throw new NotFoundException('Материал не найден.');
        }

        if ($subject instanceof Article || $subject instanceof Book) {
            $this->requireContentAccess((int) $subject->author_id);
        } elseif ($subject instanceof BookChapter) {
            $this->requireContentAccess((int) $subject->book->author_id);
        }

        return $subject;
    }

    /**
     * @return array{label: string, title: string, edit_url: string, preview_url: string|null, active_nav: string}
     */
    private function subjectContext(string $type, Article|Book|BookChapter|Page $subject): array
    {
        $id = (int) $subject->id;

        if ($subject instanceof Article) {
            return [
                'label' => 'Статья',
                'title' => (string) $subject->title,
                'edit_url' => '/admin/articles/' . $id . '/edit',
                'preview_url' => '/admin/articles/' . $id . '/preview',
                'active_nav' => 'articles',
            ];
        }

        if ($subject instanceof Book) {
            return [
                'label' => 'Книга',
                'title' => (string) $subject->title,
                'edit_url' => '/admin/books/' . $id . '/edit',
                'preview_url' => '/admin/books/' . $id . '/preview',
                'active_nav' => 'books',
            ];
        }

        if ($subject instanceof BookChapter) {
            $bookId = (int) $subject->book_id;

            return [
                'label' => 'Глава книги',
                'title' => (string) $subject->title,
                'edit_url' => '/admin/books/' . $bookId . '/chapters/' . $id . '/edit',
                'preview_url' => '/admin/books/' . $bookId . '/chapters/' . $id . '/preview',
                'active_nav' => 'books',
            ];
        }

        return [
            'label' => 'Страница',
            'title' => (string) $subject->title,
            'edit_url' => '/admin/pages/' . $id . '/edit',
            'preview_url' => null,
            'active_nav' => 'pages',
        ];
    }
}
