<?php

declare(strict_types=1);

/** @var string $title */
/** @var string $content */
/** @var string $currentStep */
/** @var list<string> $errors */
$steps = [
    'requirements' => 'Окружение',
    'database' => 'База данных',
    'site' => 'Сайт и вход',
    'run' => 'Установка',
    'finish' => 'Готово',
];
$stepKeys = array_keys($steps);
$currentIndex = array_search($currentStep, $stepKeys, true);
$currentIndex = $currentIndex === false ? 0 : $currentIndex;
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= installE($title) ?> — установка</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: #f4f6fa;
            --card: #ffffff;
            --text: #1d2433;
            --muted: #5d687a;
            --border: #d9dfea;
            --accent: #3b5bdb;
            --accent-dark: #2f49b0;
            --ok: #1b7f4f;
            --ok-bg: #e6f6ee;
            --fail: #b42318;
            --fail-bg: #fdecec;
            --warn-bg: #fff7e0;
            --warn: #7a4d00;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #12161f;
                --card: #1a202c;
                --text: #e8ecf4;
                --muted: #a4aec0;
                --border: #303a4c;
                --accent: #7c96ff;
                --accent-dark: #6783f5;
                --ok: #7ee2b0;
                --ok-bg: #143627;
                --fail: #ff9c96;
                --fail-bg: #3b1d1d;
                --warn-bg: #3a2f12;
                --warn: #ffd98a;
            }
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 24px 16px 48px;
            background: var(--bg);
            color: var(--text);
            font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }

        .wrap { max-width: 860px; margin: 0 auto; }

        .top {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            align-items: baseline;
            justify-content: space-between;
            margin-bottom: 18px;
        }

        .top h1 { margin: 0; font-size: 22px; letter-spacing: -0.01em; }
        .top span { color: var(--muted); font-size: 14px; }

        .progress {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            padding: 0;
            margin: 0 0 18px;
            list-style: none;
            counter-reset: step;
        }

        .progress li {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 7px 12px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: var(--card);
            color: var(--muted);
            font-size: 13px;
        }

        .progress li::before {
            counter-increment: step;
            content: counter(step);
            display: grid;
            place-items: center;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: var(--bg);
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        .progress li.done { color: var(--ok); border-color: color-mix(in srgb, var(--ok) 35%, var(--border)); }
        .progress li.done::before { content: "✓"; background: var(--ok-bg); color: var(--ok); }
        .progress li.active { color: var(--accent); border-color: var(--accent); font-weight: 600; }
        .progress li.active::before { background: var(--accent); color: #fff; }

        .card {
            padding: 26px;
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--card);
            box-shadow: 0 10px 30px rgb(20 30 60 / 8%);
        }

        h2 { margin: 0 0 10px; font-size: 20px; }
        h2:not(:first-child) { margin-top: 28px; }
        h3 { margin: 22px 0 8px; font-size: 15px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); }
        p { margin: 0 0 12px; }

        .lead { color: var(--muted); }

        .checks { margin: 0; padding: 0; list-style: none; display: grid; gap: 8px; }

        .check {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .check .mark { flex: 0 0 auto; font-weight: 700; }
        .check.ok { background: var(--ok-bg); border-color: color-mix(in srgb, var(--ok) 30%, var(--border)); }
        .check.ok .mark { color: var(--ok); }
        .check.fail { background: var(--fail-bg); border-color: color-mix(in srgb, var(--fail) 30%, var(--border)); }
        .check.fail .mark { color: var(--fail); }
        .check small { display: block; color: var(--muted); margin-top: 2px; }

        .alert {
            margin: 0 0 16px;
            padding: 12px 14px;
            border: 1px solid color-mix(in srgb, var(--fail) 35%, var(--border));
            border-radius: 10px;
            background: var(--fail-bg);
            color: var(--fail);
        }

        .alert.warn {
            border-color: color-mix(in srgb, var(--warn) 35%, var(--border));
            background: var(--warn-bg);
            color: var(--warn);
        }

        .alert ul { margin: 6px 0 0; padding-left: 20px; }

        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }

        label { display: block; font-weight: 600; font-size: 14px; margin-bottom: 5px; }

        input, select, textarea {
            width: 100%;
            padding: 10px 11px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: var(--card);
            color: var(--text);
            font: inherit;
        }

        textarea { min-height: 90px; resize: vertical; }

        input:focus, select:focus, textarea:focus {
            outline: 2px solid color-mix(in srgb, var(--accent) 45%, transparent);
            outline-offset: 1px;
            border-color: var(--accent);
        }

        .field { margin-bottom: 14px; }
        .hint { color: var(--muted); font-size: 13px; margin: 5px 0 0; }

        .button {
            display: inline-block;
            padding: 11px 18px;
            border: 1px solid transparent;
            border-radius: 9px;
            background: var(--accent);
            color: #fff;
            font: inherit;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .button:hover { background: var(--accent-dark); }
        .button.secondary { background: transparent; color: var(--accent); border-color: var(--accent); }
        .button.secondary:hover { background: color-mix(in srgb, var(--accent) 10%, transparent); }

        .actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 22px; }

        .summary { width: 100%; border-collapse: collapse; margin: 8px 0 18px; }
        .summary th, .summary td { padding: 9px 10px; border-bottom: 1px solid var(--border); text-align: left; vertical-align: top; }
        .summary th { width: 38%; color: var(--muted); font-weight: 600; }

        .toggle { display: flex; gap: 10px; align-items: flex-start; margin: 16px 0; }
        .toggle input { width: auto; margin-top: 4px; }
        .toggle label { margin: 0; font-weight: 500; }

        code {
            padding: 1px 5px;
            border-radius: 5px;
            background: color-mix(in srgb, var(--text) 8%, transparent);
            font-size: 0.92em;
        }

        .footer { margin-top: 16px; color: var(--muted); font-size: 13px; text-align: center; }

        @media (max-width: 640px) {
            .card { padding: 18px; }
            .grid { grid-template-columns: 1fr; }
            .progress { gap: 6px; }
            .progress li { padding: 5px 9px; font-size: 12px; }
        }
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h1>Установка блога</h1>
        <span>MVC Project 2026</span>
    </div>

    <ol class="progress">
        <?php foreach ($steps as $key => $label): ?>
            <?php $index = array_search($key, $stepKeys, true); ?>
            <li class="<?= $index < $currentIndex ? 'done' : ($key === $currentStep ? 'active' : '') ?>">
                <?= installE($label) ?>
            </li>
        <?php endforeach; ?>
    </ol>

    <main class="card">
        <?php if ($errors !== []): ?>
            <div class="alert">
                <strong>Не удалось продолжить:</strong>
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= installE($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?= $content ?>
    </main>

    <p class="footer">После установки удалите каталог <code>install/</code> и ключ установки.</p>
</div>
</body>
</html>
