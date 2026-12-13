<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Security\PasswordPolicy;
use Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$options = getopt('', ['name::', 'email::', 'password::', 'driver::', 'database::']);

$name = trim((string) ($options['name'] ?? $_ENV['ADMIN_NAME'] ?? 'Администратор'));
$email = strtolower(trim((string) ($options['email'] ?? $_ENV['ADMIN_EMAIL'] ?? '')));
$password = (string) ($options['password'] ?? $_ENV['ADMIN_PASSWORD'] ?? '');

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
}

$user->name = $name;
$user->password_hash = password_hash($password, PASSWORD_DEFAULT);
$repository->save($user);

echo $user->wasRecentlyCreated
    ? "Пользователь создан: {$email}\n"
    : "Пользователь обновлён: {$email}\n";
