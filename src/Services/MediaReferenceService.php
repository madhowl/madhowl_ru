<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ArticleRepository;

final class MediaReferenceService
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
    ) {}

    public function countUsages(string $scope, string $path): int
    {
        return $this->articleRepository->countByMediaPath($path, $scope === 'covers');
    }

    /**
     * @param array<int, string> $paths
     * @return array<string, int>
     */
    public function usageMap(string $scope, array $paths): array
    {
        return $this->articleRepository->countUsageMap($paths, $scope === 'covers');
    }

    public function rewriteFolderPrefix(string $scope, string $oldPrefix, string $newPrefix): int
    {
        return $this->articleRepository->rewriteMediaPrefix($oldPrefix, $newPrefix, $scope === 'covers');
    }

    public function rewriteFileReferences(string $scope, string $oldPath, string $newPath): int
    {
        return $this->articleRepository->replaceMediaFile($oldPath, $newPath, $scope === 'covers');
    }
}
