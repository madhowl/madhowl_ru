<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Views\FrontView;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HomeController
{
    public function __construct(
        private readonly FrontView $frontView,
    ) {
    }

    public function responseWrapper(string $str, int $status = 200): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write($str);

        return $response->withStatus($status);
    }

    public function comingSoon(ServerRequestInterface $request): ResponseInterface
    {
        $html = $this->frontView->comingSoon();

        return $this->responseWrapper($html);
    }
}
