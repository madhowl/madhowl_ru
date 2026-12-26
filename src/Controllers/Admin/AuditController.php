<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Filters\AuditLogFilter;
use App\Models\AdminAction;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class AuditController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly AdminActionService $adminActionService,
        private readonly PaginationPresenter $paginationPresenter,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActionService, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $pageNumber = is_string($query['page'] ?? null) && ctype_digit($query['page'])
            ? (int) $query['page']
            : 1;
        $filter = AuditLogFilter::fromQuery($query);
        $page = $this->adminActionService->paginate(
            max(1, $pageNumber),
            30,
            null,
            $filter,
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

        $filters = $filter->toQuery();
        $queryString = http_build_query($filters);
        $actionOptions = [];

        foreach (AdminActionService::actionKeys() as $key) {
            $actionOptions[$key] = AdminActionService::describe($key);
        }

        $entityOptions = [];

        foreach (AdminActionService::entityKeys() as $key) {
            $entityOptions[$key] = AdminActionService::describeEntity($key);
        }

        return $this->adminView('pages/admin/audit/index.html.twig', [
            'active_nav' => 'audit',
            'page_title' => 'Журнал действий',
            'page_subtitle' => 'Ключевые операции администраторов и редакторов',
            'entries' => $entries,
            'pagination' => $this->paginationPresenter->present($page, '/admin/audit', $filters),
            'has_entries' => $page->total > 0,
            'action_options' => $actionOptions,
            'entity_options' => $entityOptions,
            'action_filter' => $filter->action ?? '',
            'user_filter' => $filter->user,
            'entity_filter' => $filter->entityType ?? '',
            'date_from_filter' => $filter->dateFrom?->format('Y-m-d') ?? '',
            'date_to_filter' => $filter->dateTo?->format('Y-m-d') ?? '',
            'has_filters' => $filter->hasFilters(),
            'export_url' => '/admin/audit/export' . ($queryString !== '' ? '?' . $queryString : ''),
        ]);
    }

    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $filter = AuditLogFilter::fromQuery($request->getQueryParams());
        $rows = $this->adminActionService->export($filter);
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Не удалось подготовить CSV-файл.');
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv(
            $handle,
            [
                'ID',
                'Дата',
                'Пользователь',
                'Email',
                'Действие',
                'Код действия',
                'Объект',
                'Тип объекта',
                'ID объекта',
                'Подпись',
                'IP',
            ],
            ',',
            '"',
            '\\',
            "\r\n",
        );

        foreach ($rows as $entry) {
            fputcsv(
                $handle,
                array_map(
                    fn(?string $value): string => $this->csvCell($value),
                    [
                        (string) $entry->id,
                        $entry->created_at?->format('d.m.Y H:i:s') ?? '',
                        (string) $entry->user_name,
                        (string) $entry->user_email,
                        AdminActionService::describe((string) $entry->action),
                        (string) $entry->action,
                        AdminActionService::describeEntity($entry->entity_type),
                        $entry->entity_type !== null ? (string) $entry->entity_type : '',
                        $entry->entity_id !== null ? (string) $entry->entity_id : '',
                        $entry->label !== null ? (string) $entry->label : '',
                        $entry->ip_address !== null ? (string) $entry->ip_address : '',
                    ],
                ),
                ',',
                '"',
                '\\',
                "\r\n",
            );
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        if ($csv === false) {
            throw new RuntimeException('Не удалось прочитать CSV-файл.');
        }

        $filename = 'audit-' . Carbon::now()->format('Ymd-His') . '.csv';
        $response = new Response();
        $response->getBody()->write($csv);

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store, max-age=0');
    }

    private function csvCell(?string $value): string
    {
        $cell = (string) ($value ?? '');

        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $cell;
        }

        return $cell;
    }
}
