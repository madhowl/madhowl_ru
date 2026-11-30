<?php
declare(strict_types=1);

namespace App\Mappers;

use App\Models\Article;
use App\Models\ArticleStatus;
use PDO;

final class ArticleMapper
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findById(int $id): ?Article
    {
        $stmt = $this->pdo->prepare('SELECT * FROM articles WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row, withRelations: true) : null;
    }

    public function findPublishedBySlug(string $slug): ?Article
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM articles 
             WHERE slug = :slug AND status = :status AND (published_at IS NULL OR published_at <= NOW()) 
             LIMIT 1'
        );
        $stmt->execute([
            'slug' => $slug,
            'status' => ArticleStatus::Published->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row, withRelations: true) : null;
    }

    /** @return Article[] */
    public function findPublishedPaginated(int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM articles 
             WHERE status = :status AND (published_at IS NULL OR published_at <= NOW()) 
             ORDER BY published_at DESC, id DESC 
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':status', ArticleStatus::Published->value, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->hydrate($row, withRelations: false), $rows);
    }

    public function countPublished(): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM articles 
             WHERE status = :status AND (published_at IS NULL OR published_at <= NOW())'
        );
        $stmt->execute(['status' => ArticleStatus::Published->value]);

        return (int)$stmt->fetchColumn();
    }

    public function save(Article $article): void
    {
        $this->pdo->beginTransaction();

        try {
            if ($article->id === null) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO articles (author_id, title, slug, excerpt, content, cover_path, status, published_at, created_at, updated_at) 
                     VALUES (:author_id, :title, :slug, :excerpt, :content, :cover_path, :status, :published_at, :created_at, :updated_at)'
                );
                $stmt->execute([
                    'author_id' => $article->authorId,
                    'title' => $article->title,
                    'slug' => $article->slug,
                    'excerpt' => $article->excerpt,
                    'content' => $article->content,
                    'cover_path' => $article->coverPath,
                    'status' => $article->status->value,
                    'published_at' => $article->publishedAt?->format(self::DATE_FORMAT),
                    'created_at' => $article->createdAt->format(self::DATE_FORMAT),
                    'updated_at' => $article->updatedAt->format(self::DATE_FORMAT),
                ]);
                $article->id = (int)$this->pdo->lastInsertId();
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE articles 
                     SET author_id = :author_id, title = :title, slug = :slug, excerpt = :excerpt, 
                         content = :content, cover_path = :cover_path, status = :status, 
                         published_at = :published_at, updated_at = :updated_at 
                     WHERE id = :id'
                );
                $stmt->execute([
                    'id' => $article->id,
                    'author_id' => $article->authorId,
                    'title' => $article->title,
                    'slug' => $article->slug,
                    'excerpt' => $article->excerpt,
                    'content' => $article->content,
                    'cover_path' => $article->coverPath,
                    'status' => $article->status->value,
                    'published_at' => $article->publishedAt?->format(self::DATE_FORMAT),
                    'updated_at' => $article->updatedAt->format(self::DATE_FORMAT),
                ]);
            }

            $this->syncPivot($article->id, 'article_category', 'category_id', $article->categoryIds);
            $this->syncPivot($article->id, 'article_tag', 'tag_id', $article->tagIds);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(Article $article): void
    {
        if ($article->id === null) {
            return;
        }

        // Связи из article_tag и article_category удалятся автоматически по ON DELETE CASCADE
        $stmt = $this->pdo->prepare('DELETE FROM articles WHERE id = :id');
        $stmt->execute(['id' => $article->id]);
    }

    /** @param int[] $relatedIds */
    private function syncPivot(int $articleId, string $table, string $foreignKey, array $relatedIds): void
    {
        $deleteStmt = $this->pdo->prepare("DELETE FROM {$table} WHERE article_id = :article_id");
        $deleteStmt->execute(['article_id' => $articleId]);

        $uniqueIds = array_unique(array_map('intval', $relatedIds));
        if ($uniqueIds === []) {
            return;
        }

        $insertStmt = $this->pdo->prepare("INSERT INTO {$table} (article_id, {$foreignKey}) VALUES (:article_id, :related_id)");
        foreach ($uniqueIds as $relatedId) {
            $insertStmt->execute([
                'article_id' => $articleId,
                'related_id' => $relatedId,
            ]);
        }
    }

    /** @return int[] */
    private function fetchRelationIds(int $articleId, string $table, string $foreignKey): array
    {
        $stmt = $this->pdo->prepare("SELECT {$foreignKey} FROM {$table} WHERE article_id = :article_id");
        $stmt->execute(['article_id' => $articleId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row, bool $withRelations = false): Article
    {
        $id = (int)$row['id'];

        return new Article(
            id: $id,
            authorId: (int)$row['author_id'],
            title: (string)$row['title'],
            slug: (string)$row['slug'],
            excerpt: $row['excerpt'] !== null ? (string)$row['excerpt'] : null,
            content: $row['content'] !== null ? (string)$row['content'] : null,
            coverPath: $row['cover_path'] !== null ? (string)$row['cover_path'] : null,
            status: ArticleStatus::from((string)$row['status']),
            publishedAt: $row['published_at'] ? new \DateTimeImmutable((string)$row['published_at']) : null,
            createdAt: new \DateTimeImmutable((string)$row['created_at']),
            updatedAt: new \DateTimeImmutable((string)$row['updated_at']),
            categoryIds: $withRelations ? $this->fetchRelationIds($id, 'article_category', 'category_id') : [],
            tagIds: $withRelations ? $this->fetchRelationIds($id, 'article_tag', 'tag_id') : [],
        );
    }
}
