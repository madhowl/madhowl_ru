<?php

declare(strict_types=1);

namespace App\Core;

final class Flash
{
    private const string SESSION_KEY = '_flash';

    public function __construct(
        private readonly Session $session,
    ) {}

    public function add(string $type, string $message): void
    {
        $messages = $this->session->get(self::SESSION_KEY, []);

        if (!is_array($messages)) {
            $messages = [];
        }

        $messages[] = [
            'type' => $type,
            'message' => $message,
        ];

        $this->session->put(self::SESSION_KEY, $messages);
    }

    /**
     * @return array<int, array{type: string, message: string}>
     */
    public function pull(): array
    {
        $messages = $this->session->get(self::SESSION_KEY, []);
        $this->session->forget(self::SESSION_KEY);

        if (!is_array($messages)) {
            return [];
        }

        return array_values(array_filter($messages, static function (mixed $message): bool {
            return is_array($message)
                && isset($message['type'], $message['message'])
                && is_string($message['type'])
                && is_string($message['message']);
        }));
    }
}
