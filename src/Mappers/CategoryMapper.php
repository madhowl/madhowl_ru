<?php
declare(strict_types=1);

namespace App\Mappers;

use App\Models\Category;
use PDO;

final class CategoryMapper
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findById(int $id): ?Category
    {
        $stmt = $this->pdo->prepare('SELECT * FROM categories WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function findBySlug(string $slug): ?Category
    {
        $stmt = $this->pdo->prepare('SELECT * FROM categories WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /** @return Category[] */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM categories ORDER BY name ASC');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->hydrate($row), $rows);
    }

    /** @return Category[] */
    public function findByArticleId(int $articleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.* FROM categories c
             INNER JOIN article_category ac ON ac.category_id = c.id
             WHERE ac.article_id = :article_id
             ORDER BY c.name ASC'
        );
        $stmt->execute(['article_id' => $articleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->hydrate($row), $rows);
    }

    public function save(Category $category): void
    {
        if ($category->id === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO categories (name, slug, description, meta_title, meta_description, created_at, updated_at) 
                 VALUES (:name, :slug, :description, :meta_title, :meta_description, :created_at, :updated_at)'
            );
            $stmt->execute([
                'name' => $category->name,
                'slug' => $category->slug,
                'description' => $category->description,
                'meta_title' => $category->metaTitle,
                'meta_description' => $category->metaDescription,
                'created_at' => $category->createdAt->format(self::DATE_FORMAT),
                'updated_at' => $category->updatedAt->format(self::DATE_FORMAT),
            ]);
            $category->id = (int)$this->pdo->lastInsertId();
            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE categories 
             SET name = :name, slug = :slug, description = :description, 
                 meta_title = :meta_title, meta_description = :meta_description, updated_at = :updated_at 
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'meta_title' => $category->metaTitle,
            'meta_description' => $category->metaDescription,
            'updated_at' => $category->updatedAt->format(self::DATE_FORMAT),
        ]);
    }

    public function delete(Category $category): void
    {
        if ($category->id === null) {
            return;
        }

        $stmt = $this->pdo->prepare('DELETE FROM categories WHERE id = :id');
        $stmt->execute(['id' => $category->id]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Category
    {
        return new Category(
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
