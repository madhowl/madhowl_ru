<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Services\AuthService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;

abstract class AbstractAdminController extends AbstractController
{
    public function __construct(
        protected readonly AuthService $authService,
        protected readonly Flash $flash,
        protected readonly FrontView $frontView,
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
                'role' => 'Администратор',
                'avatar' => 'assets/images/avatar-admin.png',
            ],
        ];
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
}
