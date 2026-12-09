<?php

declare(strict_types=1);

/** @return array<int, string> */
function pkdexAllTypes(): array
{
    return [
        'normal',
        'fire',
        'water',
        'electric',
        'grass',
        'ice',
        'fighting',
        'poison',
        'ground',
        'flying',
        'psychic',
        'bug',
        'rock',
        'ghost',
        'dragon',
        'dark',
        'steel',
        'fairy',
    ];
}

/** @return array<string, string> */
function pkdexTypeColors(): array
{
    return [
        'fire' => 'bg-orange-500 text-white',
        'water' => 'bg-blue-500 text-white',
        'ground' => 'bg-amber-600 text-white',
        'rock' => 'bg-stone-600 text-white',
        'grass' => 'bg-emerald-500 text-white',
        'bug' => 'bg-lime-600 text-white',
        'fairy' => 'bg-pink-400 text-slate-950',
        'ice' => 'bg-cyan-300 text-slate-950',
        'steel' => 'bg-slate-400 text-slate-950',
        'electric' => 'bg-yellow-400 text-slate-950',
        'fighting' => 'bg-red-600 text-white',
        'poison' => 'bg-purple-600 text-white',
        'flying' => 'bg-indigo-400 text-slate-950',
        'psychic' => 'bg-fuchsia-500 text-white',
        'ghost' => 'bg-violet-700 text-white',
        'dragon' => 'bg-indigo-700 text-white',
        'dark' => 'bg-neutral-700 text-white',
        'normal' => 'bg-zinc-400 text-slate-950',
    ];
}

/** @return array<string, string> */
function pkdexStatLabels(string $language = 'en'): array
{
    if ($language === 'ja') {
        return [
            'hp' => 'HP',
            'attack' => 'こうげき',
            'defense' => 'ぼうぎょ',
            'special-attack' => 'とくこう',
            'special-defense' => 'とくぼう',
            'speed' => 'すばやさ',
        ];
    }

    return [
        'hp' => 'HP',
        'attack' => 'Attack',
        'defense' => 'Defense',
        'special-attack' => 'Sp. Atk',
        'special-defense' => 'Sp. Def',
        'speed' => 'Speed',
    ];
}

function pkdexStatBarColorClass(int $value): string
{
    if ($value < 50) {
        return 'bg-rose-500';
    }
    if ($value < 80) {
        return 'bg-amber-500';
    }
    if ($value < 105) {
        return 'bg-emerald-500';
    }
    if ($value < 130) {
        return 'bg-teal-500';
    }

    return 'bg-sky-500';
}

function pkdexTranslateCategory(string $category, string $language = 'en'): string
{
    $key = strtolower(trim($category));

    if ($language === 'ja') {
        return match ($key) {
            'physical' => '物理',
            'special' => '特殊',
            'status' => '変化',
            default => '不明',
        };
    }

    return match ($key) {
        'physical' => 'Physical',
        'special' => 'Special',
        'status' => 'Status',
        default => 'Unknown',
    };
}

function pkdexCategoryBadgeClass(string $category): string
{
    return match (strtolower(trim($category))) {
        'physical' => 'bg-orange-500/15 text-orange-600 dark:text-orange-300 border-orange-500/30',
        'special' => 'bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 border-indigo-500/30',
        'status' => 'bg-slate-500/15 text-slate-600 dark:text-slate-300 border-slate-500/30',
        default => 'bg-slate-500/10 text-slate-500 border-slate-500/20',
    };
}

function pkdexFormatEggGroups(?string $rawEggGroups, string $language = 'en'): string
{
    if ($rawEggGroups === null || trim($rawEggGroups) === '') {
        return $language === 'ja' ? '不明' : 'Unknown';
    }

    static $enMap = [
        'monster' => 'Monster',
        'water1' => 'Water 1',
        'water2' => 'Water 2',
        'water3' => 'Water 3',
        'bug' => 'Bug',
        'flying' => 'Flying',
        'ground' => 'Field',
        'fairy' => 'Fairy',
        'plant' => 'Grass',
        'humanshape' => 'Human-Like',
        'mineral' => 'Mineral',
        'indeterminate' => 'Amorphous',
        'ditto' => 'Ditto',
        'dragon' => 'Dragon',
        'no-eggs' => 'Undiscovered',
    ];

    static $jaMap = [
        'monster' => 'かいじゅう',
        'water1' => 'すいちゅう1',
        'water2' => 'すいちゅう2',
        'water3' => 'すいちゅう3',
        'bug' => 'むし',
        'flying' => 'ひこう',
        'ground' => 'りくじょう',
        'fairy' => 'ようせい',
        'plant' => 'しょくぶつ',
        'humanshape' => 'ひとがた',
        'mineral' => 'こうぶつ',
        'indeterminate' => 'ふていけい',
        'ditto' => 'メタモン',
        'dragon' => 'ドラゴン',
        'no-eggs' => 'タマゴ未発見',
    ];

    $parts = array_filter(array_map('trim', explode(',', $rawEggGroups)), static fn (string $s): bool => $s !== '');
    if ($parts === []) {
        return $language === 'ja' ? '不明' : 'Unknown';
    }

    $map = $language === 'ja' ? $jaMap : $enMap;
    $formatted = array_map(
        static fn (string $part): string => $map[strtolower($part)] ?? pkdexFormatGameVersionLabel($part),
        $parts
    );

    return implode(', ', $formatted);
}

function pkdexResolveLanguage(): string
{
    $requested = isset($_GET['language'])
        ? trim((string) $_GET['language'])
        : (isset($_COOKIE['pkdex_language']) ? trim((string) $_COOKIE['pkdex_language']) : 'en');

    return in_array($requested, ['en', 'ja'], true) ? $requested : 'en';
}

function pkdexSetPreferenceCookie(string $name, string $value): void
{
    if (headers_sent()) {
        return;
    }

    if (isset($_COOKIE[$name]) && (string) $_COOKIE[$name] === $value) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);

    setcookie($name, $value, [
        'expires' => time() + 31536000,
        'path' => '/',
        'samesite' => 'Lax',
        'secure' => $isHttps,
        'httponly' => false,
    ]);
}

function pkdexRenderThemeBootScript(): string
{
    return <<<'HTML'
    <script>
        tailwind.config = {
            darkMode: ['selector', '[data-theme="dark"]'],
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'Roboto', 'sans-serif'],
                    }
                }
            }
        };
    </script>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('pkdex:theme');
                if (!saved) {
                    var m = document.cookie.match(/(?:^|;\s*)pkdex_theme=([^;]*)/);
                    saved = m ? decodeURIComponent(m[1]) : null;
                }
                var theme = saved === 'light' || saved === 'dark'
                    ? saved
                    : (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
                document.documentElement.dataset.theme = theme;
            } catch (e) {
                document.documentElement.dataset.theme = 'dark';
            }
        })();
    </script>
HTML;
}

function pkdexSharedStyles(): string
{
    return <<<'CSS'
        :root {
            color-scheme: light;
            --surface-page: #f1f5f9;
            --surface-card: #ffffff;
            --surface-subtle: #f8fafc;
            --border-subtle: #e2e8f0;
            --text-primary: #0f172a;
            --text-muted: #64748b;
        }
        :root[data-theme="dark"] {
            color-scheme: dark;
            --surface-page: #020617;
            --surface-card: #0f172a;
            --surface-subtle: #1e293b;
            --border-subtle: #1e293b;
            --text-primary: #f1f5f9;
            --text-muted: #94a3b8;
        }
        body {
            background-color: var(--surface-page);
            color: var(--text-primary);
            transition: background-color 180ms ease, color 180ms ease;
        }
        .pk-card {
            background-color: var(--surface-card);
            border: 1px solid var(--border-subtle);
            transition: transform 160ms ease, box-shadow 160ms ease, border-color 160ms ease;
        }
        .pokemon-card:hover {
            transform: translateY(-3px);
        }
        .pk-scrollbar::-webkit-scrollbar {
            height: 6px;
            width: 6px;
        }
        .pk-scrollbar::-webkit-scrollbar-thumb {
            background: rgba(148, 163, 184, 0.35);
            border-radius: 9999px;
        }
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(6px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .animate-fade-up {
            animation: fadeUp 220ms ease-out both;
        }
CSS;
}

function pkdexRenderDatabaseErrorPage(string $language = 'en'): void
{
    http_response_code(503);
    $title = $language === 'ja' ? 'データベース接続エラー — PKDex' : 'Database Connection Error — PKDex';
    $heading = $language === 'ja' ? 'データベースに接続できません' : 'Unable to connect to the database';
    $body = $language === 'ja'
        ? 'MySQLサーバーが起動しているか、<code>config/config.php</code>（または <code>.env</code>）の接続設定を確認してください。'
        : 'Please verify that your MySQL server is running and check your credentials in <code>config/config.php</code> (or <code>.env</code>).';
    $retry = $language === 'ja' ? '再読み込み' : 'Try Again';
    ?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($language) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <script src="https://cdn.tailwindcss.com"></script>
    <?= pkdexRenderThemeBootScript() ?>
    <style><?= pkdexSharedStyles() ?></style>
</head>
<body class="min-h-screen flex items-center justify-center p-6">
    <main class="pk-card max-w-lg w-full rounded-2xl p-8 text-center shadow-lg">
        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-rose-500/15 text-3xl">⚠️</div>
        <h1 class="text-xl font-extrabold tracking-tight"><?= htmlspecialchars($heading) ?></h1>
        <p class="mt-3 text-sm text-slate-600 dark:text-slate-300 leading-relaxed"><?= $body ?></p>
        <div class="mt-6">
            <a href="" class="inline-flex items-center justify-center rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow hover:bg-blue-700 transition"><?= htmlspecialchars($retry) ?></a>
        </div>
    </main>
</body>
</html>
    <?php
    exit;
}
