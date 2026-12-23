<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Models\AdminAction;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AuditController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly AdminActionService $adminActionService,
        private readonly PaginationPresenter $paginationPresenter,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $pageNumber = is_string($query['page'] ?? null) && ctype_digit($query['page'])
            ? (int) $query['page']
            : 1;
        $actionFilter = is_string($query['action'] ?? null) ? trim($query['action']) : '';
        $page = $this->adminActionService->paginate(
            max(1, $pageNumber),
            30,
            $actionFilter !== '' ? $actionFilter : null,
        );

        $entries = $page->items->map(static function (AdminAction $entry): array {
            return [
                'id' => (int) $entry->id,
                'created_at' => $entry->created_at?->format('d.m.Y H:i:s') ?? '',
                'user_name' => (string) $entry->user_name,
                'user_email' => (string) $entry->user_email,
                'action' => (string) $entry->action,
                'action_label' => AdminActionService::describe((string) $entry->action),
                'entity_type' => $entry->entity_type !== null ? (string) $entry->entity_type : '',
                'entity_label' => AdminActionService::describeEntity($entry->entity_type),
                'entity_id' => $entry->entity_id !== null ? (int) $entry->entity_id : null,
                'label' => $entry->label !== null ? (string) $entry->label : '',
                'ip_address' => $entry->ip_address !== null ? (string) $entry->ip_address : '',
            ];
        })->all();

        $filters = $actionFilter !== '' ? ['action' => $actionFilter] : [];
        $actionOptions = [];

        foreach (AdminActionService::actionKeys() as $key) {
            $actionOptions[$key] = AdminActionService::describe($key);
        }

        return $this->adminView('pages/admin/audit/index.html.twig', [
            'active_nav' => 'audit',
            'page_title' => 'Журнал действий',
            'page_subtitle' => 'Ключевые операции администраторов и редакторов',
            'entries' => $entries,
            'pagination' => $this->paginationPresenter->present($page, '/admin/audit', $filters),
            'has_entries' => $page->total > 0,
            'action_options' => $actionOptions,
            'action_filter' => $actionFilter,
        ]);
    }
}
