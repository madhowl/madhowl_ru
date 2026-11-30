<?php
declare(strict_types=1);

namespace App\Mappers;

use App\Models\User;
use PDO;

final class UserMapper
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findById(int $id): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function findByEmail(string $email): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function save(User $user): void
    {
        if ($user->id === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash, created_at, updated_at) 
                 VALUES (:name, :email, :password_hash, :created_at, :updated_at)'
            );
            $stmt->execute([
                'name' => $user->name,
                'email' => $user->email,
                'password_hash' => $user->passwordHash,
                'created_at' => $user->createdAt->format(self::DATE_FORMAT),
                'updated_at' => $user->updatedAt->format(self::DATE_FORMAT),
            ]);
            $user->id = (int)$this->pdo->lastInsertId();
            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE users 
             SET name = :name, email = :email, password_hash = :password_hash, updated_at = :updated_at 
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'password_hash' => $user->passwordHash,
            'updated_at' => $user->updatedAt->format(self::DATE_FORMAT),
        ]);
    }

    public function delete(User $user): void
    {
        if ($user->id === null) {
            return;
        }

        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $user->id]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): User
    {
        return new User(
            id: (int)$row['id'],
            name: (string)$row['name'],
            email: (string)$row['email'],
            passwordHash: (string)$row['password_hash'],
            createdAt: new \DateTimeImmutable((string)$row['created_at']),
            updatedAt: new \DateTimeImmutable((string)$row['updated_at']),
        );
    }
}
