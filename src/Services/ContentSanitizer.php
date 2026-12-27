<?php

declare(strict_types=1);

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Очищает HTML статей по allowlist-правилам редактора TinyMCE.
 *
 * Санитайзер применяется при сохранении статьи, поэтому в базе
 * хранится только безопасная разметка.
 */
final class ContentSanitizer
{
    private const int MAX_INPUT_LENGTH = 2_000_000;

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->withMaxInputLength(self::MAX_INPUT_LENGTH)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeLinks()
            ->allowRelativeMedias();

        foreach ($this->allowedElements() as $element => $attributes) {
            $config = $config->allowElement($element, $attributes);
        }

        // Обёртки HTML5: тег удаляется, содержимое сохраняется.
        foreach (['article', 'aside', 'footer', 'header', 'main', 'nav', 'section'] as $element) {
            $config = $config->blockElement($element);
        }

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function sanitize(?string $html): string
    {
        return $this->sanitizer->sanitize((string) $html);
    }

    /**
     * @return array<string, list<string>>
     */
    private function allowedElements(): array
    {
        return [
            'p' => [],
            'br' => [],
            'hr' => [],
            'h1' => ['id'],
            'h2' => ['id'],
            'h3' => ['id'],
            'h4' => ['id'],
            'h5' => ['id'],
            'h6' => ['id'],
            'strong' => [],
            'b' => [],
            'em' => [],
            'i' => [],
            'u' => [],
            's' => [],
            'strike' => [],
            'sub' => [],
            'sup' => [],
            'small' => [],
            'mark' => [],
            'abbr' => ['title'],
            'time' => ['datetime'],
            'ul' => [],
            'ol' => ['start', 'reversed', 'type'],
            'li' => ['value'],
            'dl' => [],
            'dt' => [],
            'dd' => [],
            'blockquote' => ['cite'],
            'pre' => ['class'],
            'code' => ['class'],
            'kbd' => [],
            'samp' => [],
            'var' => [],
            'span' => ['class'],
            'div' => ['class'],
            'a' => ['href', 'title', 'target', 'rel', 'class'],
            'img' => ['src', 'srcset', 'alt', 'title', 'width', 'height', 'class', 'loading'],
            'figure' => ['class'],
            'figcaption' => ['class'],
            'picture' => [],
            'source' => ['src', 'srcset', 'type', 'media', 'sizes'],
            'video' => ['src', 'poster', 'controls', 'width', 'height', 'class'],
            'audio' => ['src', 'controls', 'class'],
            'table' => ['class'],
            'caption' => [],
            'colgroup' => ['span'],
            'col' => ['span'],
            'thead' => [],
            'tbody' => [],
            'tfoot' => [],
            'tr' => [],
            'th' => ['colspan', 'rowspan', 'scope', 'class'],
            'td' => ['colspan', 'rowspan', 'class'],
        ];
    }
}
