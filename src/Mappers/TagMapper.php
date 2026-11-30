<?php
declare(strict_types=1);

namespace App\Mappers;

use App\Models\Tag;
use PDO;

final class TagMapper
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findById(int $id): ?Tag
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function findBySlug(string $slug): ?Tag
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /** @return Tag[] */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM tags ORDER BY name ASC');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->hydrate($row), $rows);
    }

    /** @return Tag[] */
    public function findByArticleId(int $articleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.* FROM tags t
             INNER JOIN article_tag at ON at.tag_id = t.id
             WHERE at.article_id = :article_id
             ORDER BY t.name ASC'
        );
        $stmt->execute(['article_id' => $articleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->hydrate($row), $rows);
    }

    public function save(Tag $tag): void
    {
        if ($tag->id === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO tags (name, slug, description, meta_title, meta_description, created_at, updated_at) 
                 VALUES (:name, :slug, :description, :meta_title, :meta_description, :created_at, :updated_at)'
            );
            $stmt->execute([
                'name' => $tag->name,
                'slug' => $tag->slug,
                'description' => $tag->description,
                'meta_title' => $tag->metaTitle,
                'meta_description' => $tag->metaDescription,
                'created_at' => $tag->createdAt->format(self::DATE_FORMAT),
                'updated_at' => $tag->updatedAt->format(self::DATE_FORMAT),
            ]);
            $tag->id = (int)$this->pdo->lastInsertId();
            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE tags 
             SET name = :name, slug = :slug, description = :description, 
                 meta_title = :meta_title, meta_description = :meta_description, updated_at = :updated_at 
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $tag->id,
            'name' => $tag->name,
            'slug' => $tag->slug,
            'description' => $tag->description,
            'meta_title' => $tag->metaTitle,
            'meta_description' => $tag->metaDescription,
            'updated_at' => $tag->updatedAt->format(self::DATE_FORMAT),
        ]);
    }

    public function delete(Tag $tag): void
    {
        if ($tag->id === null) {
            return;
        }

        $stmt = $this->pdo->prepare('DELETE FROM tags WHERE id = :id');
        $stmt->execute(['id' => $tag->id]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Tag
    {
        return new Tag(
            id: (int)$row['id'],
            name: (string)$row['name'],
            slug: (string)$row['slug'],
            description: $row['description'] !== null ? (string)$row['description'] : null,
            metaTitle: $row['meta_title'] !== null ? (string)$row['meta_title'] : null,
            metaDescription: $row['meta_description'] !== null ? (string)$row['meta_description'] : null,
            createdAt: new \DateTimeImmutable((string)$row['created_at']),
            updatedAt: new \DateTimeImmutable((string)$row['updated_at']),
        );
    }
}
