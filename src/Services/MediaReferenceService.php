<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;

final class MediaReferenceService
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
    ) {}

    public function countUsages(string $scope, string $path): int
    {
        $includeCoverPath = $scope === 'covers';

        return $this->articleRepository->countByMediaPath($path, $includeCoverPath)
            + $this->bookRepository->countByMediaPath($path, $includeCoverPath);
    }

    /**
     * @param array<int, string> $paths
     * @return array<string, int>
     */
    public function usageMap(string $scope, array $paths): array
    {
        $includeCoverPath = $scope === 'covers';
        $merged = $this->articleRepository->countUsageMap($paths, $includeCoverPath);

        foreach ($this->bookRepository->countUsageMap($paths, $includeCoverPath) as $path => $count) {
            $merged[$path] = ($merged[$path] ?? 0) + $count;
        }

        return $merged;
    }

    public function rewriteFolderPrefix(string $scope, string $oldPrefix, string $newPrefix): int
    {
        $includeCoverPath = $scope === 'covers';

        return $this->articleRepository->rewriteMediaPrefix($oldPrefix, $newPrefix, $includeCoverPath)
            + $this->bookRepository->rewriteMediaPrefix($oldPrefix, $newPrefix, $includeCoverPath);
    }

    public function rewriteFileReferences(string $scope, string $oldPath, string $newPath): int
    {
        $includeCoverPath = $scope === 'covers';

        return $this->articleRepository->replaceMediaFile($oldPath, $newPath, $includeCoverPath)
            + $this->bookRepository->replaceMediaFile($oldPath, $newPath, $includeCoverPath);
    }
}
