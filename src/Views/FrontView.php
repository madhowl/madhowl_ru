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

    public function comingSoon()
    {
        return $this->twig->display('coming-soon.html');
    }
}
