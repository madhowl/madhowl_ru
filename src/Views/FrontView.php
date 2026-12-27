<?php

declare(strict_types=1);

namespace App\Views;

use Twig\Environment;

class FrontView
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function render(string $template, array $context = []): string
    {
        return $this->twig->render($template, $context);
    }

    public function comingSoon(): string
    {
        return $this->twig->render('coming-soon.html');
    }

    /**
     * @param array<string, mixed> $context
     */
    public function homePage(array $context): string
    {
        return $this->twig->render('pages/home.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function sitemap(array $context): string
    {
        return $this->twig->render('sitemap.xml.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function blogPage(array $context): string
    {
        return $this->twig->render('pages/blog.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function categoryPage(array $context): string
    {
        return $this->twig->render('pages/category.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function tagPage(array $context): string
    {
        return $this->twig->render('pages/tag.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function postPage(array $context): string
    {
        return $this->twig->render('pages/post.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function booksPage(array $context): string
    {
        return $this->twig->render('pages/books/index.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function bookPage(array $context): string
    {
        return $this->twig->render('pages/books/show.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function bookChapterPage(array $context): string
    {
        return $this->twig->render('pages/books/chapter.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function searchPage(array $context): string
    {
        return $this->twig->render('pages/search.html.twig', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function staticPage(array $context): string
    {
        return $this->twig->render('pages/page.html.twig', $context);
    }

    public function error404(): string
    {
        return $this->twig->render('pages/page-404.html.twig');
    }

    public function errorPage(int $status, string $message): string
    {
        return $this->twig->render('pages/error.html.twig', [
            'status' => $status,
            'message' => $message,
        ]);
    }
}
