<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly FrontView $frontView,
    ) {}

    public function comingSoon(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responseWrapper($this->frontView->comingSoon());
    }

    public function dashboardRedirect(ServerRequestInterface $request): ResponseInterface
    {
        return $this->redirect('/admin', 301);
    }
}
