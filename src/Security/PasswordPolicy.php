<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Политика паролей администратора: длина, состав и очевидные совпадения.
 */
final class PasswordPolicy
{
    public const int MIN_LENGTH = 12;
    public const int MAX_LENGTH = 72;

    private const array COMMON_PASSWORDS = [
        'password',
        'password123',
        'qwerty',
        'qwerty123',
        '123456789012',
        'admin',
        'adminadmin',
        'administrator',
        'letmein',
        'welcome',
        'iloveyou',
        'monkey',
        'dragon',
        'football',
        'sunshine',
        'princess',
    ];

    /**
     * @return list<string> Список ошибок; пустой массив — пароль подходит.
     */
    public function validate(string $password, string $email = '', string $name = ''): array
    {
        $errors = [];
        $length = strlen($password);

        if ($length < self::MIN_LENGTH) {
            $errors[] = 'Пароль должен содержать не менее ' . self::MIN_LENGTH . ' символов.';
        }

        if ($length > self::MAX_LENGTH) {
            $errors[] = 'Пароль должен содержать не более ' . self::MAX_LENGTH . ' байт.';
        }

        if (preg_match('/[A-Za-zА-Яа-яЁё]/u', $password) !== 1) {
            $errors[] = 'Пароль должен содержать хотя бы одну букву.';
        }

        if (preg_match('/\d/', $password) !== 1) {
            $errors[] = 'Пароль должен содержать хотя бы одну цифру.';
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            $errors[] = 'Пароль не должен содержать управляющих символов.';
        }

        $lower = mb_strtolower($password, 'UTF-8');

        if (in_array($lower, self::COMMON_PASSWORDS, true)) {
            $errors[] = 'Пароль слишком распространён.';
        }

        $lettersOnly = (string) preg_replace('/[^\p{L}]/u', '', $lower);

        if ($lettersOnly !== '' && $lettersOnly !== $lower && in_array($lettersOnly, self::COMMON_PASSWORDS, true)) {
            $errors[] = 'Пароль слишком распространён.';
        }

        if ($email !== '') {
            $localPart = mb_strtolower(explode('@', $email, 2)[0], 'UTF-8');

            if (mb_strlen($localPart, 'UTF-8') >= 3 && str_contains($lower, $localPart)) {
                $errors[] = 'Пароль не должен содержать часть email.';
            }
        }

        if ($name !== '' && mb_strlen($name, 'UTF-8') >= 3 && str_contains($lower, mb_strtolower($name, 'UTF-8'))) {
            $errors[] = 'Пароль не должен содержать имя.';
        }

        return $errors;
    }
}
