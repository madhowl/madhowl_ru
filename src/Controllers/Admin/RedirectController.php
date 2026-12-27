<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\RedirectRule;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\NotFoundLogService;
use App\Services\RedirectService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RedirectController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly RedirectService $redirectService,
        private readonly NotFoundLogService $notFoundLogService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $tab = ($query['tab'] ?? null) === '404' ? '404' : 'rules';
        $rules = [];
        $logs = [];
        $totalNotFoundHits = 0;

        if ($tab === 'rules') {
            foreach ($this->redirectService->all() as $rule) {
                $rules[] = [
                    'id' => (int) $rule->id,
                    'source_path' => (string) $rule->source_path,
                    'target_url' => (string) $rule->target_url,
                    'status_code' => (int) $rule->status_code,
                    'is_active' => (bool) $rule->is_active,
                    'hits' => (int) $rule->hits,
                    'updated_at' => $rule->updated_at?->format('d.m.Y H:i') ?? '',
                    'edit_url' => '/admin/redirects/' . $rule->id . '/edit',
                    'delete_url' => '/admin/redirects/' . $rule->id . '/delete',
                ];
            }
        } else {
            foreach ($this->notFoundLogService->all() as $log) {
                $hits = (int) $log->hits;
                $totalNotFoundHits += $hits;
                $logs[] = [
                    'id' => (int) $log->id,
                    'path' => (string) $log->path,
                    'hits' => $hits,
                    'last_seen_at' => $log->last_seen_at?->format('d.m.Y H:i') ?? '',
                    'create_url' => '/admin/redirects/create?source_path=' . rawurlencode((string) $log->path),
                    'delete_url' => '/admin/redirects/not-found/' . $log->id . '/delete',
                ];
            }
        }

        return $this->adminView('pages/admin/redirects/index.html.twig', [
            'active_nav' => 'redirects',
            'page_title' => 'Редиректы и 404',
            'page_subtitle' => 'Управление перенаправлениями и журнал ненайденных страниц',
            'tab' => $tab,
            'rules' => $rules,
            'logs' => $logs,
            'total_not_found_hits' => $totalNotFoundHits,
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $prefill = is_string($query['source_path'] ?? null) ? trim($query['source_path']) : '';

        return $this->formView(null, [], [
            'source_path' => $prefill,
            'target_url' => '',
            'status_code' => 301,
            'is_active' => true,
        ]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $form = $this->formInput($this->body($request));
        $validation = $this->redirectService->validate($form);

        if ($validation['errors'] !== []) {
            return $this->formView(null, $validation['errors'], $validation['form']);
        }

        $rule = $this->redirectService->create($validation['form']);
        $this->logAction(
            AdminActionService::ACTION_REDIRECT_CREATE,
            'redirect',
            (int) $rule->id,
            (string) $rule->source_path,
        );
        $this->flash->add('success', 'Редирект создан.');

        return $this->redirect('/admin/redirects');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $rule = $this->findRule((int) ($args['id'] ?? 0));

        return $this->formView($rule, [], $this->ruleToForm($rule));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $rule = $this->findRule((int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $validation = $this->redirectService->validate($form, (int) $rule->id);

        if ($validation['errors'] !== []) {
            return $this->formView($rule, $validation['errors'], $validation['form']);
        }

        $this->redirectService->update($rule, $validation['form']);
        $this->logAction(
            AdminActionService::ACTION_REDIRECT_UPDATE,
            'redirect',
            (int) $rule->id,
            (string) $rule->source_path,
        );
        $this->flash->add('success', 'Редирект обновлён.');

        return $this->redirect('/admin/redirects');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $rule = $this->findRule((int) ($args['id'] ?? 0));
        $ruleId = (int) $rule->id;
        $sourcePath = (string) $rule->source_path;
        $this->redirectService->delete($rule);
        $this->logAction(AdminActionService::ACTION_REDIRECT_DELETE, 'redirect', $ruleId, $sourcePath);
        $this->flash->add('success', 'Редирект удалён.');

        return $this->redirect('/admin/redirects');
    }

    public function destroyNotFound(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $log = $this->notFoundLogService->find((int) ($args['id'] ?? 0));

        if ($log === null) {
            throw new NotFoundException('Запись журнала 404 не найдена.');
        }

        $logId = (int) $log->id;
        $path = (string) $log->path;
        $this->notFoundLogService->delete($log);
        $this->logAction(AdminActionService::ACTION_NOT_FOUND_DELETE, 'not_found', $logId, $path);
        $this->flash->add('success', 'Запись журнала 404 удалена.');

        return $this->redirect('/admin/redirects?tab=404');
    }

    public function clearNotFound(ServerRequestInterface $request): ResponseInterface
    {
        $deleted = $this->notFoundLogService->clear();
        $this->logAction(
            AdminActionService::ACTION_NOT_FOUND_CLEAR,
            'not_found',
            null,
            sprintf('Удалено записей: %d', $deleted),
        );
        $this->flash->add('success', sprintf('Журнал 404 очищен. Удалено записей: %d.', $deleted));

        return $this->redirect('/admin/redirects?tab=404');
    }

    private function findRule(int $id): RedirectRule
    {
        $rule = $this->redirectService->find($id);

        if ($rule === null) {
            throw new NotFoundException('Редирект не найден.');
        }

        return $rule;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function formInput(array $body): array
    {
        $statusCode = $body['status_code'] ?? '301';

        return [
            'source_path' => is_string($body['source_path'] ?? null) ? trim($body['source_path']) : '',
            'target_url' => is_string($body['target_url'] ?? null) ? trim($body['target_url']) : '',
            'status_code' => is_string($statusCode) ? trim($statusCode) : (is_int($statusCode) ? $statusCode : ''),
            'is_active' => ($body['is_active'] ?? null) === '1' || ($body['is_active'] ?? null) === true,
        ];
    }

    /**
     * @return array{source_path: string, target_url: string, status_code: int, is_active: bool}
     */
    private function ruleToForm(RedirectRule $rule): array
    {
        return [
            'source_path' => (string) $rule->source_path,
            'target_url' => (string) $rule->target_url,
            'status_code' => (int) $rule->status_code,
            'is_active' => (bool) $rule->is_active,
        ];
    }

    /**
     * @param array<int, string> $errors
     * @param array<string, mixed> $form
     */
    private function formView(?RedirectRule $rule, array $errors, array $form): ResponseInterface
    {
        if ($form === []) {
            $form = $rule !== null ? $this->ruleToForm($rule) : [
                'source_path' => '',
                'target_url' => '',
                'status_code' => 301,
                'is_active' => true,
            ];
        }

        return $this->adminView('pages/admin/redirects/form.html.twig', [
            'active_nav' => 'redirects',
            'page_title' => $rule === null ? 'Новый редирект' : 'Редактирование редиректа',
            'page_subtitle' => $rule === null ? 'Правило перенаправления' : (string) $rule->source_path,
            'rule' => $rule,
            'form' => $form,
            'errors' => $errors,
        ]);
    }
}
