<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\UserRepository;
use App\Security\PasswordPolicy;
use DomainException;

final class UserService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly PasswordPolicy $passwordPolicy,
    ) {}

    public function findById(int $id): ?User
    {
        return $this->userRepository->findById($id);
    }

    /**
     * @return list<array{
     *     user: User,
     *     articles_count: int,
     *     books_count: int,
     *     can_delete: bool,
     *     delete_reason: string|null
     * }>
     */
    public function authorsForAdmin(int $currentUserId): array
    {
        $totalUsers = $this->userRepository->countAll();
        $authors = [];

        foreach ($this->userRepository->findAllWithContentCounts() as $user) {
            $articlesCount = (int) ($user->articles_count ?? 0);
            $booksCount = (int) ($user->books_count ?? 0);
            $deleteReason = $this->deleteRestriction(
                $currentUserId,
                $user,
                $articlesCount,
                $booksCount,
                $totalUsers,
            );

            $authors[] = [
                'user' => $user,
                'articles_count' => $articlesCount,
                'books_count' => $booksCount,
                'can_delete' => $deleteReason === null,
                'delete_reason' => $deleteReason,
            ];
        }

        return $authors;
    }

    /**
     * @return array{articles: int, books: int}
     */
    public function contentCounts(User $user): array
    {
        return [
            'articles' => $this->articleRepository->countByAuthor((int) $user->id),
            'books' => $this->bookRepository->countByAuthor((int) $user->id),
        ];
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return $this->userRepository->emailExists($email, $exceptId);
    }

    /**
     * @return list<string>
     */
    public function passwordErrors(string $password, string $email = '', string $name = ''): array
    {
        return $this->passwordPolicy->validate($password, $email, $name);
    }

    public function verifyPassword(User $user, string $password): bool
    {
        return password_verify($password, $user->password_hash);
    }

    public function create(string $name, string $email, string $password): User
    {
        $user = new User();
        $user->name = trim($name);
        $user->email = $this->normalizeEmail($email);
        $user->password_hash = password_hash($password, PASSWORD_DEFAULT);
        $this->userRepository->save($user);

        return $user;
    }

    public function update(User $user, string $name, string $email, ?string $newPassword = null): void
    {
        $user->name = trim($name);
        $user->email = $this->normalizeEmail($email);

        if ($newPassword !== null && $newPassword !== '') {
            $user->password_hash = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        $this->userRepository->save($user);
    }

    /**
     * @throws DomainException
     */
    public function updateProfile(
        User $user,
        string $name,
        string $email,
        string $currentPassword,
        ?string $newPassword = null,
    ): bool {
        $passwordChanged = $newPassword !== null && $newPassword !== '';

        if ($passwordChanged && !$this->verifyPassword($user, $currentPassword)) {
            throw new DomainException('Текущий пароль указан неверно.');
        }

        $user->name = trim($name);
        $user->email = $this->normalizeEmail($email);

        if ($passwordChanged) {
            $user->password_hash = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        $this->userRepository->save($user);

        return $passwordChanged;
    }

    /**
     * @throws DomainException
     */
    public function delete(int $currentUserId, User $user): void
    {
        $reason = $this->deleteRestriction(
            $currentUserId,
            $user,
            $this->articleRepository->countByAuthor((int) $user->id),
            $this->bookRepository->countByAuthor((int) $user->id),
            $this->userRepository->countAll(),
        );

        if ($reason !== null) {
            throw new DomainException($reason);
        }

        $this->userRepository->delete($user);
    }

    public function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function deleteRestriction(
        int $currentUserId,
        User $user,
        int $articlesCount,
        int $booksCount,
        int $totalUsers,
    ): ?string {
        if ((int) $user->id === $currentUserId) {
            return 'Нельзя удалить собственный аккаунт.';
        }

        if ($totalUsers <= 1) {
            return 'Нельзя удалить последнего пользователя.';
        }

        if ($articlesCount > 0 || $booksCount > 0) {
            return sprintf(
                'Нельзя удалить автора с материалами (статей: %d, книг: %d).',
                $articlesCount,
                $booksCount,
            );
        }

        return null;
    }
}
