<?php

declare(strict_types=1);

namespace App\Install;

use RuntimeException;

/**
 * Ожидаемая ошибка установки с сообщением для пользователя.
 */
final class InstallException extends RuntimeException {}
