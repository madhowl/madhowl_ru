<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;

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
    public function snippet(Article|Book|BookChapter|string $source, string $term): array
    {
        $text = $this->plainText($this->sourceText($source));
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
        }

        if ($end < $textLength) {
            $space = mb_strrpos($after, ' ');

            if ($space !== false) {
                $after = mb_substr($after, 0, $space);
            }

            $after = rtrim($after) . '…';
        }

        return [
            'before' => $before,
            'match' => $match,
            'after' => $after,
        ];
    }

    private function sourceText(Article|Book|BookChapter|string $source): string
    {
        if (is_string($source)) {
            return $source;
        }

        if ($source instanceof Article) {
            $text = trim((string) ($source->excerpt ?? ''));

            return $text !== '' ? $text : (string) $source->content;
        }

        if ($source instanceof Book) {
            foreach ([$source->annotation, $source->subtitle, $source->meta_description, $source->title] as $candidate) {
                $text = trim((string) ($candidate ?? ''));

                if ($text !== '') {
                    return $text;
                }
            }

            return '';
        }

        return (string) ($source->content ?? '');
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
        $text = (string) preg_replace(
            '#</?(?:p|div|br|h[1-6]|li|ul|ol|pre|blockquote|tr|td|th|table|figure|figcaption)\b[^>]*>#i',
            ' ',
            $text,
        );
        $text = strip_tags($text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }
}
