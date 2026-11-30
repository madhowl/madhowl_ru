<?php

require __DIR__ . '/../vendor/autoload.php';

$html = include '../templates/coming-soon.html';
use App\Models\Article;

echo $html;
