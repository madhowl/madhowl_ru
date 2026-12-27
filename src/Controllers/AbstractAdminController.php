<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Filters\DashboardFilter;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Views\FrontView;
use League\Route\Http\Exception\ForbiddenException;
use Psr\Http\Message\ResponseInterface;

abstract class AbstractAdminController extends AbstractController
{
    public function __construct(
        protected readonly AuthService $authService,
        protected readonly Flash $flash,
        protected readonly FrontView $frontView,
        protected readonly ?AdminActionService $adminActions = null,
        protected readonly ?AdminAttentionService $attentionService = null,
    ) {}

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function adminContext(array $context = []): array
    {
        $user = $this->authService->user();

        return $context + [
            'admin_user' => [
                'name' => $user->name ?? 'Администратор',
                'role' => $user?->roleLabel() ?? 'Администратор',
                'avatar' => 'assets/images/avatar-admin.png',
            ],
            'attention_count' => $this->attentionCount(),
        ];
    }

    protected function attentionCount(): int
    {
        if ($this->attentionService === null) {
            return 0;
        }

        $user = $this->authService->user();

        if ($user === null) {
            return 0;
        }

        $filter = DashboardFilter::fromQuery([], $user->isAdmin());

        return $this->attentionService->totalCount(
            $filter->authorId((int) $user->id),
            $filter->scope,
        );
    }

    protected function logAction(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $label = null,
    ): void {
        $user = $this->authService->user();

        if ($user === null) {
            return;
        }

        $this->adminActions?->record($user, $action, $entityType, $entityId, $label);
    }

    /**
     * Администратор управляет любыми материалами, редактор — только своими.
     */
    protected function canManageContent(int $authorId): bool
    {
        $user = $this->authService->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || (int) $user->id === $authorId;
    }

    protected function requireContentAccess(int $authorId): void
    {
        if (!$this->canManageContent($authorId)) {
            throw new ForbiddenException('Недостаточно прав для работы с чужим материалом.');
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function adminView(string $template, array $context = [], int $status = 200): ResponseInterface
    {
        return $this->responseWrapper(
            $this->frontView->render($template, $this->adminContext($context)),
            $status
        );
    }

    protected function pluralize(int $count, string $one, string $few, string $many): string
    {
        $mod10 = abs($count) % 10;
        $mod100 = abs($count) % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return $one;
        }

        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return $few;
        }

        return $many;
    }

    /**
     * Разбирает выбранные в массовой форме идентификаторы.
     *
     * @return array<int, int>
     */
    protected function parseIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];

        foreach ($raw as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && ctype_digit(trim($value))) {
                $id = (int) trim($value);
            } else {
                continue;
            }

            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Выводит flash-сообщения о результате массового действия.
     *
     * @param array<int, string> $errors
     */
    protected function flashBulkResult(int $done, array $errors, string $verb, string $one, string $few, string $many): void
    {
        foreach ($errors as $error) {
            $this->flash->add('error', $error);
        }

        if ($done > 0) {
            $this->flash->add(
                'success',
                sprintf('%s %d %s.', $verb, $done, $this->pluralize($done, $one, $few, $many)),
            );
        }
    }
}
