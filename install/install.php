<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('INSTALL_VIA_ROUTER')) {
    http_response_code(404);
    exit;
}

use App\Core\RequestContext;
use App\Install\DatabaseConfig;
use App\Install\Installer;
use App\Install\InstallException;
use App\Install\InstallSession;
use App\Install\KeyFile;
use App\Install\RequirementsChecker;
use App\Security\PasswordPolicy;

require dirname(__DIR__) . '/vendor/autoload.php';

$basePath = dirname(__DIR__);

if (PHP_SAPI === 'cli') {
    require __DIR__ . '/cli.php';
    exit;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; img-src 'self' data:; base-uri 'none'");

if (!installIsSecureRequest()) {
    installBarePage(
        403,
        'Требуется HTTPS',
        'Веб-установщик доступен только по HTTPS (исключение — localhost). '
        . 'Настройте сертификат в панели хостинга и откройте /install по адресу https://…',
    );
    exit;
}

$installer = new Installer($basePath);
$keyFile = new KeyFile($basePath . '/storage/install.key');
$session = new InstallSession();
$session->start();
$csrf = $session->csrfToken();
$errors = [];
$step = installStep($_GET['step'] ?? 'requirements');

$lockData = $installer->lockData();

if ($installer->isInstalled()) {
    if ($step === 'finish') {
        installRender('finish', [
            'title' => 'Установка завершена',
            'currentStep' => 'finish',
            'lock' => $lockData,
        ]);

        exit;
    }

    http_response_code(409);
    installRender('locked', [
        'title' => 'Сайт уже установлен',
        'currentStep' => 'finish',
        'lock' => $lockData,
    ]);

    exit;
}

if ($step === 'finish') {
    installRedirect('/install?step=requirements');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$session->validateCsrf($_POST['_token'] ?? null)) {
        $errors[] = 'Сессия устарела. Обновите страницу и попробуйте снова.';
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

        if ($action === 'authorize') {
            $checker = new RequirementsChecker();
            $checks = $checker->check($basePath);
            $key = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';

            if (!$keyFile->exists()) {
                $errors[] = 'Файл storage/install.key не найден. Создайте его командой php bin/install-key.php.';
            } elseif (!$keyFile->matches($key)) {
                $errors[] = 'Неверный ключ установки.';
            } elseif (!$checker->allPassed($checks)) {
                $errors[] = 'Исправьте ошибки окружения и повторите проверку.';
            } else {
                $session->authorize();
                installRedirect('/install?step=database');
            }
        } elseif (!$session->isAuthorized()) {
            $errors[] = 'Сначала подтвердите ключ установки.';
            $step = 'requirements';
        } elseif ($action === 'database') {
            $step = 'database';

            try {
                $database = DatabaseConfig::fromArray($_POST);
                $installer->testDatabase($database);
                $state = $session->state();
                $state['db'] = [
                    'driver' => $database->driver,
                    'host' => $database->host,
                    'port' => $database->port,
                    'database' => $database->database,
                    'username' => $database->username,
                    'password' => $database->password,
                ];
                $session->putState($state);
                installRedirect('/install?step=site');
            } catch (InstallException $exception) {
                $errors[] = $exception->getMessage();
            }
        } elseif ($action === 'site') {
            $step = 'site';
            $site = installSiteFromPost($_POST);
            $errors = installValidateSite($site);

            if ($errors === []) {
                $state = $session->state();

                if (!isset($state['db']) || !is_array($state['db'])) {
                    installRedirect('/install?step=database');
                }

                $state['site'] = [
                    'site_name' => $site['site_name'],
                    'site_author' => $site['site_author'],
                    'site_description' => $site['site_description'],
                    'app_url' => $site['app_url'],
                    'assets_base' => $site['assets_base'],
                    'admin_name' => $site['admin_name'],
                    'admin_email' => $site['admin_email'],
                    'admin_password_hash' => password_hash($site['password'], PASSWORD_DEFAULT),
                ];
                $session->putState($state);
                installRedirect('/install?step=run');
            }
        } elseif ($action === 'install') {
            $step = 'run';
            $state = $session->state();

            if (
                !isset($state['db'], $state['site'])
                || !is_array($state['db'])
                || !is_array($state['site'])
            ) {
                installRedirect('/install?step=database');
            }

            try {
                $database = DatabaseConfig::fromArray($state['db']);
                /** @var array<string, mixed> $site */
                $site = $state['site'];

                $installer->install([
                    'site_name' => (string) ($site['site_name'] ?? ''),
                    'site_author' => (string) ($site['site_author'] ?? ''),
                    'site_description' => (string) ($site['site_description'] ?? ''),
                    'app_url' => (string) ($site['app_url'] ?? ''),
                    'assets_base' => (string) ($site['assets_base'] ?? ''),
                    'demo_content' => isset($_POST['demo_content']),
                    'admin_name' => (string) ($site['admin_name'] ?? ''),
                    'admin_email' => (string) ($site['admin_email'] ?? ''),
                    'admin_password_hash' => (string) ($site['admin_password_hash'] ?? ''),
                    'db' => $database,
                ]);

                $session->clear();
                installRedirect('/install?step=finish');
            } catch (InstallException $exception) {
                $errors[] = $exception->getMessage();
            }
        }
    }
}

if ($step !== 'requirements' && !$session->isAuthorized()) {
    installRedirect('/install?step=requirements');
}

$state = $session->state();

if (in_array($step, ['site', 'run'], true) && !isset($state['db'])) {
    installRedirect('/install?step=database');
}

if ($step === 'run' && !isset($state['site'])) {
    installRedirect('/install?step=site');
}

$defaultAppUrl = installDetectAppUrl();
$defaultAssetsBase = installDetectAssetsBase();

if ($step === 'requirements') {
    $checker = new RequirementsChecker();
    $checks = $checker->check($basePath);
    installRender('requirements', [
        'title' => 'Проверка окружения',
        'currentStep' => 'requirements',
        'checks' => $checks,
        'checksPassed' => $checker->allPassed($checks),
        'authorized' => $session->isAuthorized(),
        'keyExists' => $keyFile->exists(),
    ]);
} elseif ($step === 'database') {
    $values = isset($_POST['action']) && $_POST['action'] === 'database'
        ? $_POST
        : (is_array($state['db'] ?? null) ? $state['db'] : []);
    installRender('database', [
        'title' => 'База данных',
        'currentStep' => 'database',
        'values' => $values,
    ]);
} elseif ($step === 'site') {
    $values = isset($_POST['action']) && $_POST['action'] === 'site'
        ? $_POST
        : (is_array($state['site'] ?? null) ? $state['site'] : []);
    $values += [
        'app_url' => $defaultAppUrl,
        'assets_base' => $defaultAssetsBase,
    ];
    installRender('site', [
        'title' => 'Сайт и администратор',
        'currentStep' => 'site',
        'values' => $values,
    ]);
} else {
    /** @var array<string, mixed> $site */
    $site = is_array($state['site'] ?? null) ? $state['site'] : [];
    /** @var array<string, mixed> $database */
    $database = is_array($state['db'] ?? null) ? $state['db'] : [];
    installRender('run', [
        'title' => 'Проверка и установка',
        'currentStep' => 'run',
        'site' => $site,
        'database' => $database,
        'demoChecked' => !isset($_POST['action']) || $_POST['action'] !== 'install' || isset($_POST['demo_content']),
    ]);
}

function installStep(mixed $value): string
{
    $step = is_string($value) ? $value : 'requirements';

    return in_array($step, ['requirements', 'database', 'site', 'run', 'finish'], true)
        ? $step
        : 'requirements';
}

function installRedirect(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function installIsSecureRequest(): bool
{
    if (RequestContext::isHttps()) {
        return true;
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    $host = (string) preg_replace('/:\d+$/', '', $host);

    return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
}

function installDetectAppUrl(): string
{
    $scheme = installIsSecureRequest() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    return $scheme . '://' . $host;
}

function installDetectAssetsBase(): string
{
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');

    return str_starts_with($script, '/public/') ? '/public' : '';
}

/**
 * @param array<string, mixed> $post
 *
 * @return array<string, string>
 */
function installSiteFromPost(array $post): array
{
    return [
        'site_name' => trim((string) ($post['site_name'] ?? '')),
        'site_author' => trim((string) ($post['site_author'] ?? '')),
        'site_description' => trim((string) ($post['site_description'] ?? '')),
        'app_url' => rtrim(trim((string) ($post['app_url'] ?? '')), '/'),
        'assets_base' => rtrim(trim((string) ($post['assets_base'] ?? '')), '/'),
        'admin_name' => trim((string) ($post['admin_name'] ?? '')),
        'admin_email' => strtolower(trim((string) ($post['admin_email'] ?? ''))),
        'password' => (string) ($post['password'] ?? ''),
        'password_confirm' => (string) ($post['password_confirm'] ?? ''),
    ];
}

/**
 * @param array<string, string> $site
 *
 * @return list<string>
 */
function installValidateSite(array $site): array
{
    $errors = [];

    if ($site['site_name'] === '' || mb_strlen($site['site_name']) > 120) {
        $errors[] = 'Название сайта обязательно и не должно быть длиннее 120 символов.';
    }

    if ($site['site_author'] === '' || mb_strlen($site['site_author']) > 120) {
        $errors[] = 'Имя автора обязательно и не должно быть длиннее 120 символов.';
    }

    if (mb_strlen($site['site_description']) > 500) {
        $errors[] = 'Описание сайта не должно быть длиннее 500 символов.';
    }

    $urlParts = parse_url($site['app_url']);

    if (
        $site['app_url'] === ''
        || filter_var($site['app_url'], FILTER_VALIDATE_URL) === false
        || !is_array($urlParts)
        || !isset($urlParts['scheme'], $urlParts['host'])
        || !in_array(strtolower((string) $urlParts['scheme']), ['http', 'https'], true)
        || isset($urlParts['query'])
        || isset($urlParts['fragment'])
    ) {
        $errors[] = 'Укажите корректный URL сайта, например https://example.com.';
    }

    if (
        $site['assets_base'] !== ''
        && (preg_match('~^/[A-Za-z0-9._/-]*$~', $site['assets_base']) !== 1 || str_contains($site['assets_base'], '..'))
    ) {
        $errors[] = 'Префикс статики должен начинаться с / и содержать только латиницу, цифры, точку, дефис и слэш.';
    }

    if ($site['admin_name'] === '' || mb_strlen($site['admin_name']) > 120) {
        $errors[] = 'Имя администратора обязательно и не должно быть длиннее 120 символов.';
    }

    if (filter_var($site['admin_email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Укажите корректный email администратора.';
    }

    if ($site['password'] !== $site['password_confirm']) {
        $errors[] = 'Пароли не совпадают.';
    }

    foreach ((new PasswordPolicy())->validate($site['password'], $site['admin_email'], $site['admin_name']) as $error) {
        $errors[] = $error;
    }

    return array_values(array_unique($errors));
}

/**
 * @param array<string, mixed> $data
 */
function installRender(string $view, array $data): void
{
    $errors = $GLOBALS['errors'];
    $csrf = $GLOBALS['csrf'];
    $content = installView($view, $data + ['errors' => $errors, 'csrf' => $csrf]);
    $title = (string) ($data['title'] ?? 'Установка');
    $currentStep = (string) ($data['currentStep'] ?? 'requirements');

    require __DIR__ . '/views/layout.php';
}

/**
 * @param array<string, mixed> $data
 */
function installView(string $view, array $data): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/views/' . $view . '.php';

    return (string) ob_get_clean();
}

function installE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param array<string, mixed> $data
 */
function installBarePage(int $status, string $title, string $message, array $data = []): void
{
    http_response_code($status);
    $content = installView('bare', ['title' => $title, 'message' => $message] + $data);
    $errors = [];
    $csrf = '';
    $currentStep = 'requirements';
    require __DIR__ . '/views/layout.php';
}

function installCsrfField(string $csrf): string
{
    return '<input type="hidden" name="_token" value="' . installE($csrf) . '">';
}
