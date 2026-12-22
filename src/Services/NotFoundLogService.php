<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\PathNormalizer;
use App\Models\NotFoundLog;
use App\Repositories\NotFoundLogRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class NotFoundLogService
{
    private const int MAX_PATH_LENGTH = 255;

    public function __construct(
        private readonly NotFoundLogRepository $repository,
        private readonly ?Logger $logger = null,
    ) {}

    /** @return Collection<int, NotFoundLog> */
    public function all(): Collection
    {
        return $this->repository->findAll();
    }

    public function find(int $id): ?NotFoundLog
    {
        return $this->repository->findById($id);
    }

    public function delete(NotFoundLog $log): void
    {
        $this->repository->delete($log);
    }

    public function clear(): int
    {
        return $this->repository->clear();
    }

    public function recordRequest(ServerRequestInterface $request): ?NotFoundLog
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }

        return $this->record($request->getUri()->getPath());
    }

    public function record(string $path, ?Carbon $at = null): ?NotFoundLog
    {
        $normalized = PathNormalizer::normalize($path);

        if (PathNormalizer::isStaticAsset($normalized) || mb_strlen($normalized) > self::MAX_PATH_LENGTH) {
            return null;
        }

        try {
            return $this->repository->recordVisit($normalized, $at ?? Carbon::now());
        } catch (Throwable $exception) {
            $this->logger?->exception($exception, 'Не удалось записать ошибку 404 в журнал');

            return null;
        }
    }
}
