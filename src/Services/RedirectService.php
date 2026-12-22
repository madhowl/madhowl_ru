<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\PathNormalizer;
use App\Models\RedirectRule;
use App\Repositories\RedirectRepository;
use Illuminate\Database\Eloquent\Collection;

final class RedirectService
{
    public const array STATUS_CODES = [301, 302, 308];

    private const int MAX_SOURCE_LENGTH = 255;
    private const int MAX_TARGET_LENGTH = 1024;

    public function __construct(
        private readonly RedirectRepository $redirectRepository,
    ) {}

    /** @return Collection<int, RedirectRule> */
    public function all(): Collection
    {
        return $this->redirectRepository->findAll();
    }

    public function find(int $id): ?RedirectRule
    {
        return $this->redirectRepository->findById($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     errors: list<string>,
     *     form: array{source_path: string, target_url: string, status_code: int, is_active: bool}
     * }
     */
    public function validate(array $input, ?int $ignoreId = null): array
    {
        $sourceRaw = is_string($input['source_path'] ?? null) ? trim($input['source_path']) : '';
        $targetRaw = is_string($input['target_url'] ?? null) ? trim($input['target_url']) : '';
        $statusCode = $this->parseStatusCode($input['status_code'] ?? 301);
        $isActive = filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOL);
        $errors = [];

        $sourcePath = $this->validateSourcePath($sourceRaw, $errors);
        $targetUrl = $this->validateTargetUrl($targetRaw, $errors);

        if (!in_array($statusCode, self::STATUS_CODES, true)) {
            $errors[] = 'Код перенаправления должен быть 301, 302 или 308.';
        }

        if ($errors === [] && $this->redirectRepository->findBySourcePath($sourcePath, $ignoreId) !== null) {
            $errors[] = 'Правило для этого пути уже существует.';
        }

        if (
            $errors === []
            && $this->introducesLoop($sourcePath, $targetUrl, $ignoreId)
        ) {
            $errors[] = 'Целевой адрес образует петлю редиректов.';
        }

        return [
            'errors' => $errors,
            'form' => [
                'source_path' => $sourcePath,
                'target_url' => $targetUrl,
                'status_code' => $statusCode,
                'is_active' => $isActive,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $form
     */
    public function create(array $form): RedirectRule
    {
        $rule = new RedirectRule();
        $this->fill($rule, $form);
        $this->redirectRepository->save($rule);

        return $rule;
    }

    /**
     * @param array<string, mixed> $form
     */
    public function update(RedirectRule $rule, array $form): void
    {
        $this->fill($rule, $form);
        $this->redirectRepository->save($rule);
    }

    public function delete(RedirectRule $rule): void
    {
        $this->redirectRepository->delete($rule);
    }

    /**
     * Возвращает цель и код активного правила для пути запроса и учитывает переход.
     *
     * @return array{target_url: string, status_code: int}|null
     */
    public function resolve(string $requestPath): ?array
    {
        $path = PathNormalizer::normalize($requestPath);
        $rule = $this->redirectRepository->findActiveBySourcePath($path);

        if ($rule === null) {
            return null;
        }

        $statusCode = (int) $rule->status_code;
        $target = (string) $rule->target_url;

        if (!in_array($statusCode, self::STATUS_CODES, true)) {
            return null;
        }

        $errors = [];
        $targetUrl = $this->validateTargetUrl($target, $errors);

        if ($errors !== [] || $targetUrl === '') {
            return null;
        }

        if ($this->localTargetPath($targetUrl) === $path) {
            return null;
        }

        $this->redirectRepository->incrementHits((int) $rule->id);

        return [
            'target_url' => $targetUrl,
            'status_code' => $statusCode,
        ];
    }

    /**
     * @param list<string> $errors
     */
    private function validateSourcePath(string $path, array &$errors): string
    {
        if ($path === '') {
            $errors[] = 'Укажите путь редиректа.';

            return '';
        }

        if (mb_strlen($path) > self::MAX_SOURCE_LENGTH) {
            $errors[] = sprintf('Путь не должен превышать %d символов.', self::MAX_SOURCE_LENGTH);

            return '';
        }

        if (!str_starts_with($path, '/')) {
            $errors[] = 'Путь редиректа должен начинаться с /.';

            return '';
        }

        if ($path === '/') {
            $errors[] = 'Нельзя перенаправлять корень сайта.';

            return '';
        }

        if (preg_match('/[\x00-\x20\x7F]/', $path) === 1) {
            $errors[] = 'Путь не должен содержать пробелы и управляющие символы.';

            return '';
        }

        if (str_contains($path, '?') || str_contains($path, '#')) {
            $errors[] = 'Путь редиректа не должен содержать query-строку или фрагмент.';

            return '';
        }

        if (str_contains($path, '\\')) {
            $errors[] = 'Путь редиректа не должен содержать обратную косую черту.';

            return '';
        }

        if (str_contains($path, '//')) {
            $errors[] = 'Путь редиректа не должен содержать двойные слеши.';

            return '';
        }

        if (preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1) {
            $errors[] = 'Путь редиректа не должен содержать сегменты . или ...';

            return '';
        }

        if (preg_match('/%(?:2f|5c|2e)/i', $path) === 1) {
            $errors[] = 'Путь редиректа содержит недопустимую percent-последовательность.';

            return '';
        }

        if (preg_match("/[<>\"'{}|^`]/", $path) === 1) {
            $errors[] = 'Путь редиректа содержит недопустимые символы.';

            return '';
        }

        return rtrim($path, '/');
    }

    /**
     * @param list<string> $errors
     */
    private function validateTargetUrl(string $target, array &$errors): string
    {
        if ($target === '') {
            $errors[] = 'Укажите целевой URL.';

            return '';
        }

        if (mb_strlen($target) > self::MAX_TARGET_LENGTH) {
            $errors[] = sprintf('Целевой URL не должен превышать %d символов.', self::MAX_TARGET_LENGTH);

            return '';
        }

        if (preg_match('/[\x00-\x20\x7F]/', $target) === 1) {
            $errors[] = 'Целевой URL не должен содержать пробелы и управляющие символы.';

            return '';
        }

        if (str_contains($target, '\\')) {
            $errors[] = 'Целевой URL не должен содержать обратную косую черту.';

            return '';
        }

        if (str_starts_with($target, '/')) {
            if (str_starts_with($target, '//')) {
                $errors[] = 'Локальный URL не должен начинаться с //.';

                return '';
            }

            $parts = parse_url($target);

            if (
                $parts === false
                || isset($parts['scheme'])
                || isset($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                $errors[] = 'Некорректный локальный URL.';

                return '';
            }

            $path = $parts['path'] ?? '';

            if (
                !is_string($path)
                || !str_starts_with($path, '/')
                || str_contains($path, '//')
                || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1
                || preg_match('/%(?:2f|5c|2e)/i', $path) === 1
            ) {
                $errors[] = 'Локальный URL содержит недопустимый путь.';

                return '';
            }

            return $target;
        }

        $parts = parse_url($target);

        if ($parts === false) {
            $errors[] = 'Некорректный целевой URL.';

            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (
            !in_array($scheme, ['http', 'https'], true)
            || preg_match('#^https?://#i', $target) !== 1
        ) {
            $errors[] = 'Целевой URL должен быть локальным путём или адресом http/https.';

            return '';
        }

        $host = $parts['host'] ?? '';

        if (!is_string($host) || $host === '') {
            $errors[] = 'Внешний URL должен содержать домен.';

            return '';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            $errors[] = 'Внешний URL не должен содержать логин или пароль.';

            return '';
        }

        return $target;
    }

    private function parseStatusCode(mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }

        return 0;
    }

    private function introducesLoop(string $sourcePath, string $targetUrl, ?int $ignoreId): bool
    {
        $current = $this->localTargetPath($targetUrl);

        if ($current === null) {
            return false;
        }

        $map = $this->redirectRepository->sourceTargetMap($ignoreId);
        $map[$sourcePath] = $targetUrl;
        $visited = [];

        while ($current !== null) {
            if ($current === $sourcePath || isset($visited[$current])) {
                return true;
            }

            $visited[$current] = true;

            if (!isset($map[$current])) {
                return false;
            }

            $current = $this->localTargetPath($map[$current]);
        }

        return false;
    }

    private function localTargetPath(string $targetUrl): ?string
    {
        if (!str_starts_with($targetUrl, '/')) {
            return null;
        }

        $parts = parse_url($targetUrl);

        if ($parts === false) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if (!is_string($path) || $path === '') {
            return null;
        }

        return PathNormalizer::normalize($path);
    }

    /**
     * @param array<string, mixed> $form
     */
    private function fill(RedirectRule $rule, array $form): void
    {
        $rule->source_path = (string) ($form['source_path'] ?? '');
        $rule->target_url = (string) ($form['target_url'] ?? '');
        $rule->status_code = (int) ($form['status_code'] ?? 301);
        $rule->is_active = (bool) ($form['is_active'] ?? false);

        if (!$rule->exists) {
            $rule->hits = 0;
        }
    }
}
