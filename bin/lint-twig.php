<?php

declare(strict_types=1);

use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\ArrayLoader;
use Twig\Source;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$templatesArgument = $argv[1] ?? $basePath . '/templates';

if (!str_starts_with($templatesArgument, DIRECTORY_SEPARATOR)) {
    $templatesArgument = getcwd() . DIRECTORY_SEPARATOR . $templatesArgument;
}

$templatesPath = realpath($templatesArgument);

if ($templatesPath === false || !is_dir($templatesPath)) {
    fwrite(STDERR, "Templates directory not found: {$templatesArgument}\n");
    exit(1);
}

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($templatesPath, FilesystemIterator::SKIP_DOTS),
);

/** @var SplFileInfo $file */
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'twig') {
        continue;
    }

    $path = $file->getPathname();
    $relative = ltrim(substr($path, strlen($templatesPath)), DIRECTORY_SEPARATOR);
    $displayName = str_starts_with($path, $basePath . DIRECTORY_SEPARATOR)
        ? substr($path, strlen($basePath) + 1)
        : basename($templatesPath) . DIRECTORY_SEPARATOR . $relative;
    $files[$displayName] = $path;
}

ksort($files);

$twig = new Environment(new ArrayLoader());
$checked = 0;
$errors = 0;

foreach ($files as $displayName => $path) {
    $code = file_get_contents($path);
    if ($code === false) {
        fwrite(STDERR, "{$displayName}: unable to read template\n");
        ++$errors;
        continue;
    }

    try {
        $twig->parse($twig->tokenize(new Source($code, $displayName)));
        ++$checked;
    } catch (TwigError $exception) {
        fwrite(STDERR, sprintf("%s: %s\n", $displayName, $exception->getMessage()));
        ++$errors;
    }
}

if ($errors > 0) {
    fwrite(STDERR, sprintf("Twig lint failed: %d error(s), %d template(s) checked\n", $errors, $checked));
    exit(1);
}

printf("Twig lint OK: %d templates\n", $checked);
