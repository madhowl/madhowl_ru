<?php

declare(strict_types=1);

namespace App\Core;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Файловый логгер приложения: JSON-строки в storage/logs/app-YYYY-MM-DD.log.
 *
 * Перед записью сообщения и контекст очищаются от известных секретов и значений
 * паролей/токенов. Старые файлы удаляются по сроку хранения (LOG_RETENTION_DAYS).
 */
final class Logger
{
    public const string LEVEL_ERROR = 'error';
    public const string LEVEL_WARNING = 'warning';
    public const string LEVEL_INFO = 'info';

    public const string DEFAULT_DIRECTORY = 'storage/logs';
    public const int DEFAULT_RETENTION_DAYS = 14;
    private const int MAX_RETENTION_DAYS = 365;
    private const int MAX_MESSAGE_LENGTH = 4000;
    private const int MAX_CONTEXT_LENGTH = 6000;
    private const int MAX_DEPTH = 3;
    private const int MAX_TRACE_FRAMES = 25;

    /** @var array<string, string> */
    private const array LEVEL_LABELS = [
        self::LEVEL_ERROR => 'Ошибка',
        self::LEVEL_WARNING => 'Предупреждение',
        self::LEVEL_INFO => 'Информация',
    ];

    private readonly string $directory;
    private readonly int $retentionDays;

    /** @var list<string> */
    private readonly array $knownSecrets;

    public function __construct(string $basePath, ?string $directory = null, ?int $retentionDays = null)
    {
        $path = $directory !== null && trim($directory) !== ''
            ? trim($directory)
            : self::env('LOG_DIR') ?? self::DEFAULT_DIRECTORY;

        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        $this->directory = $isAbsolute
            ? rtrim($path, '/\\')
            : rtrim($basePath, '/\\') . '/' . trim($path, '/\\');

        $configuredRetention = $retentionDays ?? self::envInt('LOG_RETENTION_DAYS');
        $this->retentionDays = max(
            1,
            min(self::MAX_RETENTION_DAYS, $configuredRetention ?? self::DEFAULT_RETENTION_DAYS),
        );
        $this->knownSecrets = self::collectKnownSecrets();
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    /**
     * @param array<mixed> $context
     */
    public function error(string $message, array $context = []): bool
    {
        return $this->log(self::LEVEL_ERROR, $message, $context);
    }

    /**
     * @param array<mixed> $context
     */
    public function warning(string $message, array $context = []): bool
    {
        return $this->log(self::LEVEL_WARNING, $message, $context);
    }

    /**
     * @param array<mixed> $context
     */
    public function info(string $message, array $context = []): bool
    {
        return $this->log(self::LEVEL_INFO, $message, $context);
    }

    /**
     * Записывает исключение с безопасным стеком вызовов без аргументов.
     */
    public function exception(Throwable $exception, string $message = 'Ошибка приложения.'): bool
    {
        $prefix = trim($message) === '' ? 'Ошибка приложения.' : trim($message);
        $detail = trim($exception->getMessage());

        if ($detail !== '') {
            $prefix .= ': ' . $detail;
        }

        $context = [
            'exception' => $exception::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $this->formatTrace($exception),
        ];

        $previous = $exception->getPrevious();

        if ($previous !== null) {
            $context['previous'] = $previous::class . ': ' . $previous->getMessage();
        }

        return $this->log(self::LEVEL_ERROR, $prefix, $context);
    }

    /**
     * @param array<mixed> $context
     */
    public function log(string $level, string $message, array $context = []): bool
    {
        if (!isset(self::LEVEL_LABELS[$level])) {
            throw new InvalidArgumentException('Некорректный уровень логирования: ' . $level);
        }

        $now = Carbon::now();
        $entry = [
            'timestamp' => $now->toIso8601String(),
            'level' => $level,
            'message' => $this->sanitizeMessage($message),
            'context' => $this->sanitizeContext($context),
        ];

        try {
            $encoded = json_encode(
                $entry,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return false;
        }

        if (is_link($this->directory)) {
            return false;
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return false;
        }

        $path = $this->pathFor($now);

        if (is_link($path)) {
            return false;
        }

        $written = @file_put_contents($path, $encoded . "\n", FILE_APPEND | LOCK_EX);
        $this->prune();

        return $written !== false;
    }

    /**
     * Удаляет файлы логов старше срока хранения.
     */
    public function prune(): int
    {
        if (!is_dir($this->directory) || is_link($this->directory)) {
            return 0;
        }

        $cutoff = Carbon::now()->startOfDay()->subDays($this->retentionDays - 1)->format('Y-m-d');
        $entries = @scandir($this->directory);

        if ($entries === false) {
            return 0;
        }

        $deleted = 0;

        foreach ($entries as $entry) {
            if (preg_match('/^app-(\d{4}-\d{2}-\d{2})\.log$/', $entry, $matches) !== 1) {
                continue;
            }

            if (!self::isValidDate($matches[1]) || $matches[1] >= $cutoff) {
                continue;
            }

            $path = $this->directory . '/' . $entry;

            if (is_link($path) || !is_file($path)) {
                continue;
            }

            if (@unlink($path)) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * Возвращает последние ошибки из файлов логов (сначала новые).
     *
     * @return list<array{
     *     timestamp: string,
     *     timestamp_formatted: string,
     *     level: string,
     *     level_label: string,
     *     message: string,
     *     exception: string,
     *     file: string,
     *     line: int|null,
     *     trace: string,
     *     context: array<mixed>
     * }>
     */
    public function recentErrors(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));
        $entries = [];

        foreach ($this->logFiles() as $path) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            if ($lines === false) {
                continue;
            }

            for ($index = count($lines) - 1; $index >= 0; --$index) {
                $data = json_decode($lines[$index], true);

                if (!is_array($data) || ($data['level'] ?? null) !== self::LEVEL_ERROR) {
                    continue;
                }

                $entry = $this->normalizeEntry($data);

                if ($entry === null) {
                    continue;
                }

                $entries[] = $entry;

                if (count($entries) >= $limit) {
                    break 2;
                }
            }
        }

        return $entries;
    }

    private function pathFor(Carbon $now): string
    {
        return $this->directory . '/app-' . $now->format('Y-m-d') . '.log';
    }

    /**
     * @return list<string>
     */
    private function logFiles(): array
    {
        if (!is_dir($this->directory) || is_link($this->directory)) {
            return [];
        }

        $entries = @scandir($this->directory);

        if ($entries === false) {
            return [];
        }

        $files = [];

        foreach ($entries as $entry) {
            if (preg_match('/^app-(\d{4}-\d{2}-\d{2})\.log$/', $entry, $matches) !== 1) {
                continue;
            }

            if (!self::isValidDate($matches[1])) {
                continue;
            }

            $path = $this->directory . '/' . $entry;

            if (is_link($path) || !is_file($path)) {
                continue;
            }

            $files[] = $path;
        }

        rsort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array<mixed> $data
     * @return array{
     *     timestamp: string,
     *     timestamp_formatted: string,
     *     level: string,
     *     level_label: string,
     *     message: string,
     *     exception: string,
     *     file: string,
     *     line: int|null,
     *     trace: string,
     *     context: array<mixed>
     * }|null
     */
    private function normalizeEntry(array $data): ?array
    {
        $timestamp = $data['timestamp'] ?? null;
        $level = $data['level'] ?? null;
        $message = $data['message'] ?? null;
        $context = $data['context'] ?? [];

        if (
            !is_string($timestamp)
            || $timestamp === ''
            || !is_string($level)
            || !is_string($message)
            || !is_array($context)
        ) {
            return null;
        }

        try {
            $formatted = Carbon::parse($timestamp)->format('d.m.Y H:i:s');
        } catch (Throwable) {
            $formatted = $timestamp;
        }

        $line = $context['line'] ?? null;

        return [
            'timestamp' => $timestamp,
            'timestamp_formatted' => $formatted,
            'level' => $level,
            'level_label' => self::LEVEL_LABELS[$level] ?? $level,
            'message' => $message,
            'exception' => is_string($context['exception'] ?? null) ? $context['exception'] : '',
            'file' => is_string($context['file'] ?? null) ? $context['file'] : '',
            'line' => is_int($line) ? $line : null,
            'trace' => is_string($context['trace'] ?? null) ? $context['trace'] : '',
            'context' => $context,
        ];
    }

    private function sanitizeMessage(string $message): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $message) ?? $message);
        $normalized = $this->redact($normalized);

        if ($normalized === '') {
            return 'Ошибка приложения.';
        }

        if (mb_strlen($normalized) > self::MAX_MESSAGE_LENGTH) {
            return mb_substr($normalized, 0, self::MAX_MESSAGE_LENGTH) . '…';
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private function sanitizeContext(array $context, int $depth = 0): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = '[REDACTED]';
                continue;
            }

            $sanitized[$key] = $this->sanitizeValue($value, $depth);
        }

        return $sanitized;
    }

    private function sanitizeValue(mixed $value, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            $redacted = $this->redact($value);

            if (mb_strlen($redacted) > self::MAX_CONTEXT_LENGTH) {
                return mb_substr($redacted, 0, self::MAX_CONTEXT_LENGTH) . '…';
            }

            return $redacted;
        }

        if ($value instanceof Throwable) {
            return $this->sanitizeContext([
                'exception' => $value::class,
                'message' => $value->getMessage(),
                'file' => $value->getFile(),
                'line' => $value->getLine(),
                'trace' => $this->formatTrace($value),
            ], $depth + 1);
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[array]';
            }

            return $this->sanitizeContext($value, $depth + 1);
        }

        if (is_object($value)) {
            return '[' . $value::class . ']';
        }

        return '[resource]';
    }

    private function isSensitiveKey(string $key): bool
    {
        return preg_match(
            '/(?:password|passwd|pwd|secret|token|api[_-]?key|authorization|cookie|session|private[_-]?key)/i',
            $key,
        ) === 1;
    }

    private function redact(string $value): string
    {
        foreach ($this->knownSecrets as $secret) {
            $value = str_replace($secret, '[REDACTED]', $value);
        }

        $patterns = [
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/iu' => '$1 [REDACTED]',
            '/([a-z][a-z0-9+.-]*:\/\/)([^\/\s:@]+):([^\/\s@]+)@/iu' => '$1[REDACTED]@',
            '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/' => '[REDACTED]',
            '/((?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?token|refresh[_-]?token|authorization|cookie|session[_-]?id|db[_-]?password)\s*["\']?\s*(?:=>|[:=])\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&}]+)/iu' => '$1[REDACTED]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        return $value;
    }

    private function formatTrace(Throwable $exception): string
    {
        $lines = [];

        foreach (array_slice($exception->getTrace(), 0, self::MAX_TRACE_FRAMES) as $index => $frame) {
            $file = is_string($frame['file'] ?? null) ? $frame['file'] : '[internal]';
            $line = is_int($frame['line'] ?? null) ? ':' . $frame['line'] : '';
            $class = is_string($frame['class'] ?? null) ? $frame['class'] : '';
            $type = is_string($frame['type'] ?? null) ? $frame['type'] : '';
            $function = is_string($frame['function'] ?? null) ? $frame['function'] : '';
            $lines[] = '#' . $index . ' ' . $file . $line . ': ' . $class . $type . $function . '()';
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function collectKnownSecrets(): array
    {
        $secrets = [];

        foreach ([$_ENV, $_SERVER] as $source) {
            foreach ($source as $key => $value) {
                if (!is_string($key) || !is_string($value)) {
                    continue;
                }

                if (trim($value) === '' || mb_strlen($value) < 4) {
                    continue;
                }

                if (preg_match('/(?:^|_)(?:PASSWORD|PASSWD|SECRET|TOKEN|API_KEY|APP_KEY|PRIVATE_KEY|AUTH_KEY)(?:_|$)/i', $key) !== 1) {
                    continue;
                }

                $secrets[] = $value;
            }
        }

        $secrets = array_values(array_unique($secrets));
        usort($secrets, static fn(string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return $secrets;
    }

    private static function env(string $key): ?string
    {
        $value = getenv($key);

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$key]) && is_string($source[$key]) && trim($source[$key]) !== '') {
                return trim($source[$key]);
            }
        }

        return null;
    }

    private static function envInt(string $key): ?int
    {
        $value = self::env($key);

        if ($value === null || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    private static function isValidDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
