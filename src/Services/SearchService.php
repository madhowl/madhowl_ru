<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;

/**
 * Готовит текстовый сниппет результата поиска с безопасной подсветкой.
 */
final class SearchService
{
    private const int CONTEXT_BEFORE = 80;
    private const int CONTEXT_AFTER = 140;
    private const int FALLBACK_LENGTH = 220;

    /**
     * @return array{before: string, match: string, after: string}
     */
    public function snippet(Article $article, string $term): array
    {
        $text = trim((string) ($article->excerpt ?? ''));

        if ($text === '') {
            $text = (string) $article->content;
        }

        $text = $this->plainText($text);
        $term = trim($term);

        if ($text === '' || $term === '') {
            return $this->fallback($text);
        }

        $position = mb_stripos($text, $term);

        if ($position === false) {
            return $this->fallback($text);
        }

        $length = mb_strlen($term);
        $textLength = mb_strlen($text);
        $start = max(0, $position - self::CONTEXT_BEFORE);
        $end = min($textLength, $position + $length + self::CONTEXT_AFTER);

        $before = mb_substr($text, $start, $position - $start);
        $match = mb_substr($text, $position, $length);
        $after = mb_substr($text, $position + $length, $end - $position - $length);

        if ($start > 0) {
            $space = mb_strpos($before, ' ');

            if ($space !== false) {
                $before = mb_substr($before, $space + 1);
            }

            $before = '…' . ltrim($before);
        } else {
            $before = rtrim($before);
        }

        if ($end < $textLength) {
            $space = mb_strrpos($after, ' ');

            if ($space !== false) {
                $after = mb_substr($after, 0, $space);
            }

            $after = rtrim($after) . '…';
        } else {
            $after = ltrim($after);
        }

        return [
            'before' => $before,
            'match' => $match,
            'after' => $after,
        ];
    }

    /**
     * @return array{before: string, match: string, after: string}
     */
    private function fallback(string $text): array
    {
        if (mb_strlen($text) <= self::FALLBACK_LENGTH) {
            return ['before' => $text, 'match' => '', 'after' => ''];
        }

        $cut = mb_substr($text, 0, self::FALLBACK_LENGTH);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false) {
            $cut = mb_substr($cut, 0, $space);
        }

        return ['before' => rtrim($cut) . '…', 'match' => '', 'after' => ''];
    }

    private function plainText(string $text): string
    {
        $text = strip_tags($text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }
}
