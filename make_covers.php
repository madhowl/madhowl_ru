<?php

declare(strict_types=1);

$dsn = 'mysql:host=127.0.0.1;dbname=blog-2026;charset=utf8mb4';
$user = 'root';
$pass = 'lerd';

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$outDir = __DIR__ . '/public/images/posts';
if (!is_dir($outDir)) {
    mkdir($outDir, 0o775, true);
}

$rows = $pdo->query('SELECT id, title, slug FROM articles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

$palettes = [
    'php' => [[49, 58, 117], [119, 123, 179]],
    'zametki' => [[15, 118, 110], [45, 212, 191]],
    'bezopasnost' => [[153, 27, 27], [239, 68, 68]],
    'flud' => [[109, 40, 217], [192, 132, 252]],
    'nginx' => [[21, 128, 61], [74, 222, 128]],
    'it-novosti' => [[30, 64, 175], [56, 189, 248]],
];

$font = trim((string) shell_exec('fc-match -f "%{file}" "DejaVu Sans:bold" 2>/dev/null'));
if ($font === '' || !file_exists($font)) {
    foreach (
        [
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
        ] as $candidate
    ) {
        if (file_exists($candidate)) {
            $font = $candidate;
            break;
        }
    }
}

$w = 1360;
$h = 480; // соотношение 17:6
$updateStmt = $pdo->prepare('UPDATE articles SET cover_path = :path WHERE id = :id');

foreach ($rows as $row) {
    $id = (int) $row['id'];
    $title = $row['title'];
    $slug = $row['slug'];

    $prefix = explode('-', $slug)[0];
    if ($prefix === 'it') {
        $prefix = 'it-novosti';
    }
    [$c1, $c2] = $palettes[$prefix] ?? [[30, 41, 59], [71, 85, 105]];

    $im = imagecreatetruecolor($w, $h);
    imageantialias($im, true);

    for ($x = 0; $x < $w; $x++) {
        $ratio = $x / $w;
        $r = (int) ($c1[0] + ($c2[0] - $c1[0]) * $ratio);
        $g = (int) ($c1[1] + ($c2[1] - $c1[1]) * $ratio);
        $b = (int) ($c1[2] + ($c2[2] - $c1[2]) * $ratio);
        imageline($im, $x, 0, $x, $h, imagecolorallocate($im, $r, $g, $b));
    }

    $circleColor = imagecolorallocatealpha($im, 255, 255, 255, 114);
    mt_srand($id * 97);
    for ($k = 0; $k < 7; $k++) {
        imagefilledellipse(
            $im,
            mt_rand(80, $w - 80),
            mt_rand(40, $h - 40),
            mt_rand(140, 450),
            mt_rand(140, 450),
            $circleColor
        );
    }

    $white = imagecolorallocate($im, 255, 255, 255);
    $badgeBg = imagecolorallocatealpha($im, 0, 0, 0, 80);
    imagefilledrectangle($im, 64, 52, 340, 102, $badgeBg);

    if ($font && file_exists($font)) {
        imagettftext($im, 16, 0, 82, 84, $white, $font, '#' . $id . '  •  ' . mb_strtoupper($prefix));

        $words = explode(' ', $title);
        $line1 = '';
        $line2 = '';
        foreach ($words as $word) {
            if (mb_strlen($line1 . ' ' . $word) <= 32) {
                $line1 = trim($line1 . ' ' . $word);
            } else {
                $line2 = trim($line2 . ' ' . $word);
            }
        }

        imagettftext($im, 34, 0, 64, 225, $white, $font, $line1);
        if ($line2 !== '') {
            imagettftext($im, 34, 0, 64, 290, $white, $font, $line2);
        }
        imagettftext($im, 14, 0, 64, 425, $white, $font, 'MADHOWL BLOG  |  ' . $slug);
    } else {
        imagestring($im, 5, 80, 70, strtoupper($prefix) . " #{$id}", $white);
        imagestring($im, 5, 64, 225, $slug, $white);
    }

    $relPath = "images/posts/{$slug}.jpg";
    imagejpeg($im, "{$outDir}/{$slug}.jpg", 90);
    imagedestroy($im);

    $updateStmt->execute([':path' => $relPath, ':id' => $id]);
    echo "[{$id}/108] OK: {$relPath}\n";
}

echo "\nГотово! Создано и обновлено в БД: " . count($rows) . "\n";
