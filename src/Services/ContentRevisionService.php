<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\ContentRevision;
use App\Models\Page;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\ContentRevisionRepository;
use App\Repositories\PageRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class ContentRevisionService
{
    public const string TYPE_ARTICLE = 'article';
    public const string TYPE_BOOK = 'book';
    public const string TYPE_CHAPTER = 'chapter';
    public const string TYPE_PAGE = 'page';

    public function __construct(
        private readonly ContentRevisionRepository $revisionRepository,
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly BookChapterRepository $chapterRepository,
        private readonly PageRepository $pageRepository,
        private readonly ContentSanitizer $contentSanitizer,
        private readonly string $projectDir,
    ) {}

    public function supports(string $type): bool
    {
        return in_array($type, [
            self::TYPE_ARTICLE,
            self::TYPE_BOOK,
            self::TYPE_CHAPTER,
            self::TYPE_PAGE,
        ], true);
    }

    /**
     * Подписи текстовых полей снимка в порядке отображения.
     *
     * @return array<string, string>
     */
    public static function fields(string $type): array
    {
        return match ($type) {
            self::TYPE_ARTICLE => [
                'title' => 'Заголовок',
                'slug' => 'Slug',
                'excerpt' => 'Краткое описание',
                'content' => 'Контент',
                'cover_path' => 'Обложка',
            ],
            self::TYPE_BOOK => [
                'title' => 'Заголовок',
                'slug' => 'Slug',
                'subtitle' => 'Подзаголовок',
                'annotation' => 'Аннотация',
                'meta_description' => 'Meta description',
                'cover_path' => 'Обложка',
            ],
            self::TYPE_CHAPTER => [
                'title' => 'Заголовок',
                'slug' => 'Slug',
                'content' => 'Контент',
            ],
            self::TYPE_PAGE => [
                'title' => 'Заголовок',
                'slug' => 'Slug',
                'content' => 'Контент',
                'meta_description' => 'Meta description',
            ],
            default => [],
        };
    }

    public static function contentField(string $type): ?string
    {
        return in_array($type, [self::TYPE_ARTICLE, self::TYPE_CHAPTER, self::TYPE_PAGE], true)
            ? 'content'
            : null;
    }

    public function findSubject(string $type, int $id): Article|Book|BookChapter|Page|null
    {
        return match ($type) {
            self::TYPE_ARTICLE => $this->articleRepository->findByIdWithRelations($id, true),
            self::TYPE_BOOK => $this->bookRepository->findByIdWithTrashed($id),
            self::TYPE_CHAPTER => $this->chapterRepository->findByIdAny($id, true),
            self::TYPE_PAGE => $this->pageRepository->findByIdWithTrashed($id),
            default => null,
        };
    }

    /**
     * @return Collection<int, ContentRevision>
     */
    public function revisions(string $type, int $id): Collection
    {
        return $this->revisionRepository->findAllFor($type, $id);
    }

    public function findRevision(string $type, int $id, int $revisionId): ?ContentRevision
    {
        return $this->revisionRepository->findFor($type, $id, $revisionId);
    }

    public function record(string $type, Model $subject, bool $force = false): ?ContentRevision
    {
        if (!$this->supports($type)) {
            return null;
        }

        $snapshot = $this->snapshot($type, $subject);
        $subjectId = (int) $subject->getKey();

        if ($subjectId <= 0) {
            return null;
        }

        if (!$force) {
            $latest = $this->revisionRepository->findLatest($type, $subjectId);

            if ($latest !== null && $latest->snapshot === $snapshot) {
                return null;
            }
        }

        return $this->revisionRepository->createRevision($type, $subjectId, $snapshot);
    }

    /**
     * Восстанавливает поля из снимка и создаёт новую версию.
     *
     * @return array{revision: ContentRevision|null, cover_missing: bool}|null
     */
    public function restore(string $type, int $id, int $revisionId): ?array
    {
        if (!$this->supports($type)) {
            return null;
        }

        $subject = $this->findSubject($type, $id);
        $revision = $this->revisionRepository->findFor($type, $id, $revisionId);

        if ($subject === null || $revision === null || !is_array($revision->snapshot)) {
            return null;
        }

        $snapshot = $revision->snapshot;
        $coverMissing = false;

        switch ($type) {
            case self::TYPE_ARTICLE:
                if (!$subject instanceof Article) {
                    return null;
                }

                $subject->title = $this->stringValue($snapshot, 'title', (string) $subject->title);
                $slug = trim($this->stringValue($snapshot, 'slug', ''));

                if ($slug !== '') {
                    $subject->slug = $this->uniqueSlug($type, $slug, (int) $subject->id);
                }

                $subject->excerpt = $this->nullableStringValue($snapshot, 'excerpt', $subject->excerpt);
                $subject->content = $this->contentSanitizer->sanitize(
                    $this->stringValue($snapshot, 'content', (string) ($subject->content ?? ''))
                );
                $coverMissing = $this->applyCover($snapshot, $subject);
                $this->articleRepository->save($subject);
                break;

            case self::TYPE_BOOK:
                if (!$subject instanceof Book) {
                    return null;
                }

                $subject->title = $this->stringValue($snapshot, 'title', (string) $subject->title);
                $slug = trim($this->stringValue($snapshot, 'slug', ''));

                if ($slug !== '') {
                    $subject->slug = $this->uniqueSlug($type, $slug, (int) $subject->id);
                }

                $subject->subtitle = $this->nullableStringValue($snapshot, 'subtitle', $subject->subtitle);
                $subject->annotation = $this->nullableStringValue($snapshot, 'annotation', $subject->annotation);
                $subject->meta_description = $this->nullableStringValue(
                    $snapshot,
                    'meta_description',
                    $subject->meta_description
                );
                $coverMissing = $this->applyCover($snapshot, $subject);
                $this->bookRepository->save($subject);
                break;

            case self::TYPE_CHAPTER:
                if (!$subject instanceof BookChapter) {
                    return null;
                }

                $subject->title = $this->stringValue($snapshot, 'title', (string) $subject->title);
                $slug = trim($this->stringValue($snapshot, 'slug', ''));

                if ($slug !== '') {
                    $subject->slug = $this->uniqueSlug(
                        $type,
                        $slug,
                        (int) $subject->id,
                        (int) $subject->book_id
                    );
                }

                $subject->content = $this->contentSanitizer->sanitize(
                    $this->stringValue($snapshot, 'content', (string) ($subject->content ?? ''))
                );
                $this->chapterRepository->save($subject);
                break;

            case self::TYPE_PAGE:
                if (!$subject instanceof Page) {
                    return null;
                }

                $subject->title = $this->stringValue($snapshot, 'title', (string) $subject->title);
                $slug = trim($this->stringValue($snapshot, 'slug', ''));

                if ($slug !== '') {
                    $subject->slug = $this->uniqueSlug($type, $slug, (int) $subject->id);
                }

                $content = $this->contentSanitizer->sanitize(
                    $this->stringValue($snapshot, 'content', (string) ($subject->content ?? ''))
                );
                $subject->content = $content !== '' ? $content : null;
                $subject->meta_description = $this->nullableStringValue(
                    $snapshot,
                    'meta_description',
                    $subject->meta_description
                );
                $this->pageRepository->save($subject);
                break;
        }

        $newRevision = $this->record($type, $subject, true);

        return ['revision' => $newRevision, 'cover_missing' => $coverMissing];
    }

    public function deleteFor(string $type, int $id): void
    {
        if ($this->supports($type)) {
            $this->revisionRepository->deleteFor($type, $id);
        }
    }

    public function deleteForBook(Book $book): void
    {
        $bookId = (int) $book->id;
        $this->revisionRepository->deleteFor(self::TYPE_BOOK, $bookId);

        foreach ($this->chapterRepository->findIdsByBook($bookId) as $chapterId) {
            $this->revisionRepository->deleteFor(self::TYPE_CHAPTER, $chapterId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(string $type, Model $subject): array
    {
        return match ($type) {
            self::TYPE_ARTICLE => $subject instanceof Article ? [
                'title' => (string) $subject->title,
                'slug' => (string) $subject->slug,
                'excerpt' => $subject->excerpt !== null && $subject->excerpt !== '' ? (string) $subject->excerpt : null,
                'content' => (string) ($subject->content ?? ''),
                'cover_path' => $subject->cover_path !== null && $subject->cover_path !== ''
                    ? (string) $subject->cover_path
                    : null,
            ] : [],
            self::TYPE_BOOK => $subject instanceof Book ? [
                'title' => (string) $subject->title,
                'slug' => (string) $subject->slug,
                'subtitle' => $subject->subtitle !== null && $subject->subtitle !== ''
                    ? (string) $subject->subtitle
                    : null,
                'annotation' => $subject->annotation !== null && $subject->annotation !== ''
                    ? (string) $subject->annotation
                    : null,
                'meta_description' => $subject->meta_description !== null && $subject->meta_description !== ''
                    ? (string) $subject->meta_description
                    : null,
                'cover_path' => $subject->cover_path !== null && $subject->cover_path !== ''
                    ? (string) $subject->cover_path
                    : null,
            ] : [],
            self::TYPE_CHAPTER => $subject instanceof BookChapter ? [
                'title' => (string) $subject->title,
                'slug' => (string) $subject->slug,
                'content' => (string) ($subject->content ?? ''),
            ] : [],
            self::TYPE_PAGE => $subject instanceof Page ? [
                'title' => (string) $subject->title,
                'slug' => (string) $subject->slug,
                'content' => (string) ($subject->content ?? ''),
                'meta_description' => $subject->meta_description !== null && $subject->meta_description !== ''
                    ? (string) $subject->meta_description
                    : null,
            ] : [],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function stringValue(array $snapshot, string $key, string $default): string
    {
        if (!array_key_exists($key, $snapshot)) {
            return $default;
        }

        $value = $snapshot[$key];

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function nullableStringValue(array $snapshot, string $key, ?string $default): ?string
    {
        if (!array_key_exists($key, $snapshot)) {
            return $default;
        }

        $value = $snapshot[$key];

        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return $default;
        }

        $string = (string) $value;

        return $string !== '' ? $string : null;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function applyCover(array $snapshot, Article|Book $subject): bool
    {
        if (!array_key_exists('cover_path', $snapshot)) {
            return false;
        }

        $path = is_string($snapshot['cover_path']) ? trim($snapshot['cover_path']) : '';

        if ($path === '') {
            $subject->cover_path = null;

            return false;
        }

        if (!$this->coverExists($path)) {
            return true;
        }

        $subject->cover_path = $path;

        return false;
    }

    private function coverExists(string $path): bool
    {
        $normalized = ltrim(str_replace('\\', '/', $path), '/');

        if ($normalized === '' || str_contains($normalized, '..')) {
            return false;
        }

        return is_file($this->projectDir . '/public/' . $normalized);
    }

    private function uniqueSlug(string $type, string $slug, int $id, int $bookId = 0): string
    {
        $base = Str::slug($slug);

        if ($base === '') {
            $base = 'item';
        }

        $candidate = $base;
        $suffix = 2;

        while ($this->slugExists($type, $candidate, $id, $bookId)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function slugExists(string $type, string $slug, int $id, int $bookId): bool
    {
        return match ($type) {
            self::TYPE_ARTICLE => $this->articleRepository->slugExists($slug, $id),
            self::TYPE_BOOK => $this->bookRepository->slugExists($slug, $id),
            self::TYPE_CHAPTER => $this->chapterRepository->slugExists($bookId, $slug, $id),
            self::TYPE_PAGE => $this->pageRepository->slugExists($slug, $id),
            default => false,
        };
    }
}
