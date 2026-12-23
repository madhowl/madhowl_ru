<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Models\User;
use App\Models\UserRole;
use App\Repositories\UserRepository;
use App\Security\PasswordPolicy;
use Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$options = getopt('', ['name::', 'email::', 'password::', 'role::', 'driver::', 'database::']);

$name = trim((string) ($options['name'] ?? $_ENV['ADMIN_NAME'] ?? 'Администратор'));
$email = strtolower(trim((string) ($options['email'] ?? $_ENV['ADMIN_EMAIL'] ?? '')));
$password = (string) ($options['password'] ?? $_ENV['ADMIN_PASSWORD'] ?? '');
$roleValue = strtolower(trim((string) ($options['role'] ?? UserRole::Admin->value)));
$role = UserRole::tryFrom($roleValue);

if ($role === null) {
    fwrite(STDERR, "Роль должна быть admin или editor.\n");
    exit(1);
}

if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Укажите корректный email через --email или ADMIN_EMAIL.\n");
    exit(1);
}

$passwordErrors = (new PasswordPolicy())->validate($password, $email, $name);

if ($passwordErrors !== []) {
    fwrite(STDERR, implode("\n", $passwordErrors) . "\n");
    exit(1);
}

$dbOverrides = [];

if (isset($options['driver']) && is_string($options['driver'])) {
    $dbOverrides['driver'] = $options['driver'];
}

if (isset($options['database']) && is_string($options['database'])) {
    $dbOverrides['database'] = $options['database'];
}

Database::boot($basePath, $dbOverrides);
$repository = new UserRepository();

$user = $repository->findByEmail($email);

if ($user === null) {
    $user = new User();
    $user->email = $email;
} elseif ($user->isAdmin() && $role !== UserRole::Admin && $repository->countAdmins() <= 1) {
    fwrite(STDERR, "Нельзя понизить последнего администратора.\n");
    exit(1);
}

$user->name = $name;
$user->password_hash = password_hash($password, PASSWORD_DEFAULT);
$user->role = $role;
$repository->save($user);

echo $user->wasRecentlyCreated
    ? "Пользователь создан: {$email} ({$role->label()})\n"
    : "Пользователь обновлён: {$email} ({$role->label()})\n";
