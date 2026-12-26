<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\SystemStatusService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;

final class SystemController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly SystemStatusService $systemStatusService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(): ResponseInterface
    {
        return $this->adminView('pages/admin/system.html.twig', [
            'active_nav' => 'system',
            'page_title' => 'Система',
            'page_subtitle' => 'PHP, база данных, файлы и обслуживание',
            'system' => $this->systemStatusService->overview(),
        ]);
    }

    public function clearTwigCache(): ResponseInterface
    {
        $deleted = $this->systemStatusService->clearTwigCache();
        $this->logAction(
            AdminActionService::ACTION_SYSTEM_CLEAR_CACHE,
            'system',
            null,
            sprintf('Удалено файлов: %d', $deleted),
        );
        $this->flash->add('success', sprintf('Кэш Twig очищен. Удалено файлов: %d.', $deleted));

        return $this->redirect('/admin/system');
    }
}
