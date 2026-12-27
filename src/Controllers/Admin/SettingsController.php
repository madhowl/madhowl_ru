<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\SettingsService;
use App\Views\FrontView;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SettingsController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly SettingsService $settingsService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function edit(): ResponseInterface
    {
        return $this->formView($this->settingsService->formValues(), []);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form);

        try {
            $socials = $this->settingsService->decodeSocials((string) $form[SettingsService::KEY_SOCIALS]);

            if ($errors === []) {
                $form[SettingsService::KEY_SOCIALS] = json_encode(
                    $socials,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
                );
            }
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        if ($errors !== []) {
            return $this->formView($form, $errors);
        }

        $this->settingsService->save($form);
        $this->logAction(AdminActionService::ACTION_SETTINGS_UPDATE, 'settings');
        $this->flash->add('success', 'Настройки сайта сохранены.');

        return $this->redirect('/admin/settings');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private function formInput(array $body): array
    {
        $field = static fn(string $name): string => is_string($body[$name] ?? null) ? trim($body[$name]) : '';

        return [
            SettingsService::KEY_SITE_NAME => $field(SettingsService::KEY_SITE_NAME),
            SettingsService::KEY_SITE_AUTHOR => $field(SettingsService::KEY_SITE_AUTHOR),
            SettingsService::KEY_SITE_DESCRIPTION => $field(SettingsService::KEY_SITE_DESCRIPTION),
            SettingsService::KEY_CONTACT_EMAIL => $field(SettingsService::KEY_CONTACT_EMAIL),
            SettingsService::KEY_CONTACT_TEXT => $field(SettingsService::KEY_CONTACT_TEXT),
            SettingsService::KEY_SOCIALS => is_string($body[SettingsService::KEY_SOCIALS] ?? null)
                ? trim($body[SettingsService::KEY_SOCIALS])
                : '',
            SettingsService::KEY_BACKUP_MAX_AGE_DAYS => $field(SettingsService::KEY_BACKUP_MAX_AGE_DAYS),
            SettingsService::KEY_DISK_USED_PERCENT => $field(SettingsService::KEY_DISK_USED_PERCENT),
        ];
    }

    /**
     * @param array<string, string> $form
     * @return array<int, string>
     */
    private function validate(array $form): array
    {
        $errors = [];

        if ($form[SettingsService::KEY_SITE_NAME] === '') {
            $errors[] = 'Укажите название сайта.';
        } elseif (mb_strlen($form[SettingsService::KEY_SITE_NAME]) > 255) {
            $errors[] = 'Название сайта не должно превышать 255 символов.';
        }

        if ($form[SettingsService::KEY_SITE_AUTHOR] === '') {
            $errors[] = 'Укажите автора сайта.';
        } elseif (mb_strlen($form[SettingsService::KEY_SITE_AUTHOR]) > 255) {
            $errors[] = 'Имя автора не должно превышать 255 символов.';
        }

        if (mb_strlen($form[SettingsService::KEY_SITE_DESCRIPTION]) > 512) {
            $errors[] = 'Описание сайта не должно превышать 512 символов.';
        }

        $email = $form[SettingsService::KEY_CONTACT_EMAIL];
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Укажите корректный email для связи.';
        } elseif (mb_strlen($email) > 255) {
            $errors[] = 'Email не должен превышать 255 символов.';
        }

        if (mb_strlen($form[SettingsService::KEY_CONTACT_TEXT]) > 500) {
            $errors[] = 'Текст для связи не должен превышать 500 символов.';
        }

        $backupMaxAgeDays = $form[SettingsService::KEY_BACKUP_MAX_AGE_DAYS];
        if (preg_match('/^\d+$/', $backupMaxAgeDays) !== 1
            || (int) $backupMaxAgeDays < 1
            || (int) $backupMaxAgeDays > 365
        ) {
            $errors[] = 'Максимальный возраст резервной копии должен быть целым числом от 1 до 365 дней.';
        }

        $diskUsedPercent = $form[SettingsService::KEY_DISK_USED_PERCENT];
        if (preg_match('/^\d+$/', $diskUsedPercent) !== 1
            || (int) $diskUsedPercent < 1
            || (int) $diskUsedPercent > 100
        ) {
            $errors[] = 'Порог заполнения диска должен быть целым числом от 1 до 100 %.';
        }

        return $errors;
    }

    /**
     * @param array<string, string> $form
     * @param array<int, string> $errors
     */
    private function formView(array $form, array $errors): ResponseInterface
    {
        return $this->adminView('pages/admin/settings.html.twig', [
            'active_nav' => 'settings',
            'page_title' => 'Настройки сайта',
            'page_subtitle' => 'Контакты, соцсети и основные данные',
            'form' => $form,
            'errors' => $errors,
        ]);
    }
}
