<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$selectedLanguage = pkdexResolveLanguage();
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

try {
    $repository = new PokemonRepository((new Database($config['db']))->pdo());
    $pokemon = $id > 0 ? $repository->getPokemonDetails($id) : null;
} catch (Throwable $exception) {
    pkdexRenderDatabaseErrorPage($selectedLanguage);
}

$allowedVersions = pkdexGameVersions();
$requestedVersion = isset($_GET['version'])
    ? pkdexNormalizeGameVersion(trim((string) $_GET['version']))
    : (isset($_COOKIE['pkdex_version']) ? pkdexNormalizeGameVersion(trim((string) $_COOKIE['pkdex_version'])) : '');

$selectedMethod = isset($_GET['method']) ? strtolower(trim((string) $_GET['method'])) : 'level-up';
$machineMethodAliases = ['machine', 'machine-tm', 'machine-hm', 'tm', 'hm'];
if (in_array($selectedMethod, $machineMethodAliases, true)) {
    $selectedMethod = 'machine';
}
$availableMethods = ['level-up', 'machine', 'egg', 'tutor'];
if (!in_array($selectedMethod, $availableMethods, true)) {
    $selectedMethod = 'level-up';
}

$versionGroups = [];
$selectedVersion = $requestedVersion;
if ($pokemon !== null) {
    $versionGroups = array_values(array_intersect(
        $allowedVersions,
        array_unique(array_merge(array_keys($pokemon['moves']), array_keys($pokemon['locations'] ?? [])))
    ));

    if ($selectedVersion === '' || !in_array($selectedVersion, $versionGroups, true)) {
        $selectedVersion = $versionGroups[0] ?? '';
    }
}

if (isset($_GET['version']) && in_array($selectedVersion, $allowedVersions, true)) {
    pkdexSetPreferenceCookie('pkdex_version', $selectedVersion);
}
pkdexSetPreferenceCookie('pkdex_language', $selectedLanguage);

// Normalize moves for ALL versions so client-side version switching is instantaneous.
$movesByVersionAndMethod = [];
if ($pokemon !== null) {
    foreach ($versionGroups as $ver) {
        $grouped = [
            'level-up' => [],
            'machine' => [],
            'egg' => [],
            'tutor' => [],
        ];

        foreach (($pokemon['moves'][$ver] ?? []) as $move) {
            $method = strtolower((string) ($move['method'] ?? ''));
            if (in_array($method, $machineMethodAliases, true)) {
                $method = 'machine';
            }
            if (!isset($grouped[$method])) {
                continue;
            }
            $grouped[$method][] = $move;
        }

        // Sort level-up by level ASC then name ASC.
        usort($grouped['level-up'], static function (array $a, array $b): int {
            $lvlCmp = ((int) $a['level']) <=> ((int) $b['level']);
            return $lvlCmp !== 0 ? $lvlCmp : strcmp((string) $a['name'], (string) $b['name']);
        });

        // Sort machine moves by HM first, then TM, then machine number ASC, then name ASC.
        usort($grouped['machine'], static function (array $a, array $b): int {
            $mA = strtoupper((string) ($a['machine'] ?? ''));
            $mB = strtoupper((string) ($b['machine'] ?? ''));
            $rankA = $mA === '' ? 2 : (str_starts_with($mA, 'HM') ? 0 : 1);
            $rankB = $mB === '' ? 2 : (str_starts_with($mB, 'HM') ? 0 : 1);
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }
            preg_match('/(\d+)/', $mA, $numA);
            preg_match('/(\d+)/', $mB, $numB);
            $nA = isset($numA[1]) ? (int) $numA[1] : 9999;
            $nB = isset($numB[1]) ? (int) $numB[1] : 9999;
            if ($nA !== $nB) {
                return $nA <=> $nB;
            }
            return strcmp((string) $a['name'], (string) $b['name']);
        });

        // Sort egg & tutor alphabetically.
        usort($grouped['egg'], static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        usort($grouped['tutor'], static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        $movesByVersionAndMethod[$ver] = $grouped;
    }
}

// Normalize locations for ALL versions (filtering noisy entries BEFORE emptiness checks).
$locationsByVersion = [];
$hideLocationsForVersions = ['legends-za', 'legends-z-a', 'pokemon-legends-za', 'pokemon-legends-z-a'];
if ($pokemon !== null) {
    foreach ($versionGroups as $ver) {
        if (in_array(strtolower($ver), $hideLocationsForVersions, true)) {
            $locationsByVersion[$ver] = [];
            continue;
        }
        $cleanList = [];
        $seen = [];
        foreach (($pokemon['locations'][$ver] ?? []) as $location) {
            $rawName = (string) ($location['name'] ?? '');
            $parts = array_filter(array_map('trim', explode(',', $rawName)), static fn (string $p): bool => $p !== '');
            foreach ($parts as $part) {
                if (str_contains($part, 'Legends') || is_numeric($part)) {
                    continue;
                }
                $formatted = pkdexFormatGameVersionLabel(str_replace('-area', '', $part));
                $dedupe = strtolower($formatted);
                if (isset($seen[$dedupe])) {
                    continue;
                }
                $seen[$dedupe] = true;
                $cleanList[] = [
                    'name' => $formatted,
                    'max_chance' => $location['max_chance'] ?? null,
                ];
            }
        }
        $locationsByVersion[$ver] = $cleanList;
    }
}

$currentMovesByMethod = $movesByVersionAndMethod[$selectedVersion] ?? [
    'level-up' => [],
    'machine' => [],
    'egg' => [],
    'tutor' => [],
];
$currentMoves = $currentMovesByMethod[$selectedMethod] ?? [];
$currentLocations = $locationsByVersion[$selectedVersion] ?? [];

// Type Effectiveness Chart (Gen 6+)
$typeChart = [
    'normal' => ['rock' => 0.5, 'ghost' => 0.0, 'steel' => 0.5],
    'fire' => ['fire' => 0.5, 'water' => 0.5, 'grass' => 2.0, 'ice' => 2.0, 'bug' => 2.0, 'rock' => 0.5, 'dragon' => 0.5, 'steel' => 2.0],
    'water' => ['fire' => 2.0, 'water' => 0.5, 'grass' => 0.5, 'ground' => 2.0, 'rock' => 2.0, 'dragon' => 0.5],
    'electric' => ['water' => 2.0, 'electric' => 0.5, 'grass' => 0.5, 'ground' => 0.0, 'flying' => 2.0, 'dragon' => 0.5],
    'grass' => ['fire' => 0.5, 'water' => 2.0, 'grass' => 0.5, 'poison' => 0.5, 'ground' => 2.0, 'flying' => 0.5, 'bug' => 0.5, 'rock' => 2.0, 'dragon' => 0.5, 'steel' => 0.5],
    'ice' => ['fire' => 0.5, 'water' => 0.5, 'grass' => 2.0, 'ground' => 2.0, 'flying' => 2.0, 'dragon' => 2.0, 'steel' => 0.5, 'ice' => 0.5],
    'fighting' => ['normal' => 2.0, 'ice' => 2.0, 'poison' => 0.5, 'flying' => 0.5, 'psychic' => 0.5, 'bug' => 0.5, 'rock' => 2.0, 'ghost' => 0.0, 'dark' => 2.0, 'steel' => 2.0, 'fairy' => 0.5],
    'poison' => ['grass' => 2.0, 'poison' => 0.5, 'ground' => 0.5, 'rock' => 0.5, 'ghost' => 0.5, 'steel' => 0.0, 'fairy' => 2.0],
    'ground' => ['fire' => 2.0, 'electric' => 2.0, 'grass' => 0.5, 'poison' => 2.0, 'flying' => 0.0, 'bug' => 0.5, 'rock' => 2.0, 'steel' => 2.0],
    'flying' => ['electric' => 0.5, 'grass' => 2.0, 'fighting' => 2.0, 'bug' => 2.0, 'rock' => 0.5, 'steel' => 0.5],
    'psychic' => ['fighting' => 2.0, 'poison' => 2.0, 'psychic' => 0.5, 'dark' => 0.0, 'steel' => 0.5],
    'bug' => ['fire' => 0.5, 'grass' => 2.0, 'fighting' => 0.5, 'poison' => 0.5, 'flying' => 0.5, 'psychic' => 2.0, 'ghost' => 0.5, 'dark' => 2.0, 'steel' => 0.5, 'fairy' => 0.5],
    'rock' => ['fire' => 2.0, 'ice' => 2.0, 'fighting' => 0.5, 'ground' => 0.5, 'flying' => 2.0, 'bug' => 2.0, 'steel' => 0.5],
    'ghost' => ['normal' => 0.0, 'psychic' => 2.0, 'ghost' => 2.0, 'dark' => 0.5],
    'dragon' => ['dragon' => 2.0, 'steel' => 0.5, 'fairy' => 0.0],
    'dark' => ['fighting' => 0.5, 'psychic' => 2.0, 'ghost' => 2.0, 'dark' => 0.5, 'fairy' => 0.5],
    'steel' => ['fire' => 0.5, 'water' => 0.5, 'electric' => 0.5, 'ice' => 2.0, 'rock' => 2.0, 'fairy' => 2.0, 'steel' => 0.5],
    'fairy' => ['fire' => 0.5, 'fighting' => 2.0, 'poison' => 0.5, 'dragon' => 2.0, 'dark' => 2.0, 'steel' => 0.5],
];

$weaknesses = [];
$resistances = [];
$immunities = [];
if ($pokemon !== null) {
    foreach (array_keys($typeChart) as $attackingType) {
        $multiplier = 1.0;
        foreach ($pokemon['types'] as $defendingType) {
            $defendingKey = strtolower((string) $defendingType);
            $multiplier *= $typeChart[$attackingType][$defendingKey] ?? 1.0;
        }
        if ($multiplier === 0.0) {
            $immunities[$attackingType] = 0.0;
        } elseif ($multiplier > 1.0) {
            $weaknesses[$attackingType] = $multiplier;
        } elseif ($multiplier < 1.0) {
            $resistances[$attackingType] = $multiplier;
        }
    }
    arsort($weaknesses);
    asort($resistances);
}

$statLabels = pkdexStatLabels($selectedLanguage);
$typeColors = pkdexTypeColors();
$baseStatTotal = 0;
if ($pokemon !== null) {
    foreach ($pokemon['stats'] as $stat) {
        $baseStatTotal += (int) $stat['value'];
    }
}

$artworkBaseUrl = 'https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/other/official-artwork/';
$officialArtworkUrl = $pokemon !== null ? $artworkBaseUrl . (int) $pokemon['pokemon_id'] . '.png' : '';
$officialArtworkShinyUrl = $pokemon !== null ? $artworkBaseUrl . 'shiny/' . (int) $pokemon['pokemon_id'] . '.png' : '';

$evolutionStages = [];
if ($pokemon !== null && $pokemon['evolution_chain'] !== []) {
    foreach ($pokemon['evolution_chain'] as $stage) {
        $depth = (int) ($stage['stage_depth'] ?? 0);
        $toPokemonId = (int) ($stage['to_pokemon_id'] ?? 0);
        if ($toPokemonId <= 0) {
            continue;
        }
        $evolutionStages[$depth][$toPokemonId] = [
            'to_pokemon_id' => $toPokemonId,
            'name' => (string) ($stage['name'] ?? ''),
            'name_japanese' => (string) ($stage['name_japanese'] ?? ''),
            'sprite_url' => (string) ($stage['sprite_url'] ?? ''),
            'evolution_method' => $stage['evolution_method'] ?? null,
            'min_level' => $stage['min_level'] ?? null,
        ];
    }
    ksort($evolutionStages);
}

$primaryDisplayName = '';
$secondaryDisplayName = '';
if ($pokemon !== null) {
    $enName = pkdexFormatGameVersionLabel((string) $pokemon['name']);
    $jaName = trim((string) ($pokemon['name_japanese'] ?? ''));
    if ($selectedLanguage === 'ja' && $jaName !== '') {
        $primaryDisplayName = $jaName;
        $secondaryDisplayName = $enName;
    } else {
        $primaryDisplayName = $enName;
        $secondaryDisplayName = $jaName;
    }
}

$pageTitle = $pokemon !== null
    ? sprintf('%s #%s — PKDex', $primaryDisplayName, str_pad((string) $pokemon['pokemon_id'], 4, '0', STR_PAD_LEFT))
    : ($selectedLanguage === 'ja' ? 'ポケモンが見つかりません — PKDex' : 'Pokémon Not Found — PKDex');

if ($pokemon === null) {
    http_response_code(404);
}

$text = [
    'back_to_list' => $selectedLanguage === 'ja' ? '一覧に戻る' : 'Back to Pokédex',
    'not_found_title' => $selectedLanguage === 'ja' ? 'ポケモンが見つかりませんでした' : 'Pokémon not found',
    'not_found_desc' => $selectedLanguage === 'ja'
        ? '指定された図鑑番号のポケモンはデータベースに存在しません。'
        : 'The requested Pokémon ID was not found in the local database.',
    'basic_info' => $selectedLanguage === 'ja' ? '基本情報' : 'Basic Info',
    'normal' => $selectedLanguage === 'ja' ? '通常' : 'Normal',
    'shiny' => $selectedLanguage === 'ja' ? '色違い' : 'Shiny',
    'height' => $selectedLanguage === 'ja' ? '高さ' : 'Height',
    'weight' => $selectedLanguage === 'ja' ? '重さ' : 'Weight',
    'base_exp' => $selectedLanguage === 'ja' ? '基礎経験値' : 'Base Exp',
    'egg_group' => $selectedLanguage === 'ja' ? 'タマゴグループ' : 'Egg Groups',
    'gender' => $selectedLanguage === 'ja' ? '性別比率' : 'Gender Ratio',
    'genderless' => $selectedLanguage === 'ja' ? '性別不明' : 'Genderless',
    'stats' => $selectedLanguage === 'ja' ? '種族値' : 'Base Stats',
    'bst' => $selectedLanguage === 'ja' ? '合計' : 'Total',
    'type_eff' => $selectedLanguage === 'ja' ? 'タイプ相性（防御）' : 'Type Defenses',
    'weaknesses' => $selectedLanguage === 'ja' ? '弱点' : 'Weaknesses',
    'resistances' => $selectedLanguage === 'ja' ? '耐性' : 'Resistances',
    'immunities' => $selectedLanguage === 'ja' ? '無効 (0x)' : 'Immunities (0x)',
    'none' => $selectedLanguage === 'ja' ? 'なし' : 'None',
    'evolution_tree' => $selectedLanguage === 'ja' ? '進化ツリー' : 'Evolution Chain',
    'no_evolution' => $selectedLanguage === 'ja'
        ? '進化データがありません。<code>php update_database.php</code> を実行して同期してください。'
        : 'No evolution chain in database yet. Run <code>php update_database.php</code> to sync.',
    'moves' => $selectedLanguage === 'ja' ? '覚えるわざ' : 'Moves',
    'select_version' => $selectedLanguage === 'ja' ? 'ゲームバージョン' : 'Game Version',
    'search_moves' => $selectedLanguage === 'ja' ? 'わざを検索...' : 'Filter moves...',
    'method_level_up' => $selectedLanguage === 'ja' ? 'レベルアップ' : 'Level Up',
    'method_machine' => $selectedLanguage === 'ja' ? 'わざマシン' : 'TM / HM',
    'method_egg' => $selectedLanguage === 'ja' ? 'タマゴわざ' : 'Egg',
    'method_tutor' => $selectedLanguage === 'ja' ? '教えわざ' : 'Tutor',
    'col_move' => $selectedLanguage === 'ja' ? 'わざ名' : 'Move',
    'col_type' => $selectedLanguage === 'ja' ? 'タイプ' : 'Type',
    'col_level' => $selectedLanguage === 'ja' ? 'Lv.' : 'Lv.',
    'col_machine' => $selectedLanguage === 'ja' ? 'マシン' : 'Machine',
    'col_category' => $selectedLanguage === 'ja' ? '分類' : 'Category',
    'col_power' => $selectedLanguage === 'ja' ? '威力' : 'Power',
    'col_acc' => $selectedLanguage === 'ja' ? '命中' : 'Acc',
    'col_pp' => $selectedLanguage === 'ja' ? 'PP (最大)' : 'PP (Max)',
    'col_contact' => $selectedLanguage === 'ja' ? '接触' : 'Contact',
    'no_moves' => $selectedLanguage === 'ja' ? 'このバージョン・習得方法のわざはありません。' : 'No moves for this method and version.',
    'locations' => $selectedLanguage === 'ja' ? '生息地' : 'Locations',
    'no_version' => $selectedLanguage === 'ja' ? 'バージョンが選択されていません。' : 'No game version selected.',
    'no_locations' => $selectedLanguage === 'ja' ? 'このバージョンでの野生出現情報はありません。' : 'No known wild encounter locations in this version.',
    'yes' => $selectedLanguage === 'ja' ? 'はい' : 'Yes',
    'no' => $selectedLanguage === 'ja' ? 'いいえ' : 'No',
    'theme_to_light' => $selectedLanguage === 'ja' ? 'ライトモードに切替' : 'Switch to light mode',
    'theme_to_dark' => $selectedLanguage === 'ja' ? 'ダークモードに切替' : 'Switch to dark mode',
    'language' => $selectedLanguage === 'ja' ? '言語' : 'Language',
    'kbd_hint' => $selectedLanguage === 'ja' ? '← / → キーで前後のポケモンへ移動' : 'Tip: use ← / → arrow keys to browse',
];
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($selectedLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="PKDex">
    <meta name="theme-color" content="#2563eb">
    <link rel="manifest" href="manifest.json">
    <link rel="apple-touch-icon" href="favicon.svg">
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <?= pkdexRenderThemeBootScript() ?>
    <style>
        <?= pkdexSharedStyles() ?>
    </style>
</head>
<body class="min-h-screen antialiased selection:bg-blue-500/30">
<div class="sticky top-0 z-30 border-b border-slate-200/80 dark:border-slate-800/80 bg-white/85 dark:bg-slate-950/85 backdrop-blur-md">
    <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
        <a
            id="back-to-main-list"
            href="index.php<?= $selectedVersion !== '' ? '?version=' . urlencode($selectedVersion) : '' ?>"
            class="inline-flex items-center gap-2 rounded-xl bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800 px-3.5 py-2 text-xs sm:text-sm font-bold text-slate-800 dark:text-slate-100 transition hover:bg-blue-600 hover:text-white hover:border-blue-600"
        >
            <span>←</span>
            <span><?= htmlspecialchars($text['back_to_list']) ?></span>
        </a>

        <div class="flex items-center gap-2.5">
            <label for="language-selector" class="sr-only"><?= htmlspecialchars($text['language']) ?></label>
            <select
                id="language-selector"
                class="rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 px-2.5 py-1.5 text-xs sm:text-sm font-semibold text-slate-800 dark:text-slate-200 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/30"
            >
                <option value="en" <?= $selectedLanguage === 'en' ? 'selected' : '' ?>>EN</option>
                <option value="ja" <?= $selectedLanguage === 'ja' ? 'selected' : '' ?>>日本語</option>
            </select>

            <button
                id="theme-toggle"
                type="button"
                class="flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 text-base shadow-sm transition hover:bg-slate-100 dark:hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500/40"
                aria-label="<?= htmlspecialchars($text['theme_to_light']) ?>"
            >🌙</button>
        </div>
    </div>
</div>

<main class="mx-auto max-w-7xl px-4 py-6 sm:px-6">
    <?php if ($pokemon === null): ?>
        <section class="pk-card mx-auto mt-10 max-w-lg rounded-2xl p-8 text-center shadow-sm">
            <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-rose-500/15 text-3xl">❓</div>
            <h1 class="text-xl font-extrabold"><?= htmlspecialchars($text['not_found_title']) ?></h1>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400"><?= htmlspecialchars($text['not_found_desc']) ?></p>
            <a href="index.php" class="mt-6 inline-flex items-center rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white shadow hover:bg-blue-700 transition">
                ← <?= htmlspecialchars($text['back_to_list']) ?>
            </a>
        </section>
    <?php else: ?>
        <!-- Hero & Neighbor Navigation -->
        <header class="mb-6 flex flex-col items-center gap-4 text-center animate-fade-up">
            <div class="flex w-full items-center justify-between gap-3">
                <?php if ($pokemon['neighbors']['previous'] !== null): ?>
                    <?php
                    $prev = $pokemon['neighbors']['previous'];
                    $prevName = $selectedLanguage === 'ja' && !empty($prev['name_japanese'])
                        ? (string) $prev['name_japanese']
                        : pkdexFormatGameVersionLabel((string) $prev['name']);
                    ?>
                    <a
                        id="prev-pokemon-link"
                        href="details.php?id=<?= (int) $prev['pokemon_id'] ?><?= $selectedVersion !== '' ? '&version=' . urlencode($selectedVersion) : '' ?>"
                        class="neighbor-link pk-card inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs sm:text-sm font-bold text-slate-700 dark:text-slate-200 hover:border-blue-500 hover:text-blue-600 dark:hover:text-blue-400"
                    >
                        <span>←</span>
                        <span class="hidden sm:inline"><?= htmlspecialchars($prevName) ?></span>
                        <span class="font-mono text-slate-400">#<?= str_pad((string) $prev['pokemon_id'], 4, '0', STR_PAD_LEFT) ?></span>
                    </a>
                <?php else: ?>
                    <span></span>
                <?php endif; ?>

                <div class="flex flex-col items-center">
                    <span class="font-mono text-xs sm:text-sm font-bold text-blue-600 dark:text-blue-400">#<?= str_pad((string) $pokemon['pokemon_id'], 4, '0', STR_PAD_LEFT) ?></span>
                    <h1 class="text-2xl font-black tracking-tight sm:text-4xl"><?= htmlspecialchars($primaryDisplayName) ?></h1>
                    <?php if ($secondaryDisplayName !== ''): ?>
                        <p class="mt-0.5 text-sm font-medium text-slate-500 dark:text-slate-400"><?= htmlspecialchars($secondaryDisplayName) ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($pokemon['neighbors']['next'] !== null): ?>
                    <?php
                    $next = $pokemon['neighbors']['next'];
                    $nextName = $selectedLanguage === 'ja' && !empty($next['name_japanese'])
                        ? (string) $next['name_japanese']
                        : pkdexFormatGameVersionLabel((string) $next['name']);
                    ?>
                    <a
                        id="next-pokemon-link"
                        href="details.php?id=<?= (int) $next['pokemon_id'] ?><?= $selectedVersion !== '' ? '&version=' . urlencode($selectedVersion) : '' ?>"
                        class="neighbor-link pk-card inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs sm:text-sm font-bold text-slate-700 dark:text-slate-200 hover:border-blue-500 hover:text-blue-600 dark:hover:text-blue-400"
                    >
                        <span class="font-mono text-slate-400">#<?= str_pad((string) $next['pokemon_id'], 4, '0', STR_PAD_LEFT) ?></span>
                        <span class="hidden sm:inline"><?= htmlspecialchars($nextName) ?></span>
                        <span>→</span>
                    </a>
                <?php else: ?>
                    <span></span>
                <?php endif; ?>
            </div>
            <p class="hidden sm:block text-[11px] font-medium text-slate-400 dark:text-slate-500"><?= htmlspecialchars($text['kbd_hint']) ?></p>
        </header>

        <!-- Top 3-column Summary Cards -->
        <section class="grid gap-5 xl:grid-cols-3">
            <!-- Basic Info Card -->
            <article class="pk-card rounded-2xl p-5 sm:p-6 shadow-sm flex flex-col justify-between">
                <div>
                    <h2 class="text-base font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                        <span>📋</span> <?= htmlspecialchars($text['basic_info']) ?>
                    </h2>

                    <div class="mt-4 grid grid-cols-2 gap-3">
                        <div class="rounded-2xl bg-slate-100/80 dark:bg-slate-800/50 p-3 text-center">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['normal']) ?></span>
                            <img
                                src="<?= htmlspecialchars($officialArtworkUrl) ?>"
                                data-fallback="<?= htmlspecialchars((string) $pokemon['sprite_url']) ?>"
                                onerror="if(this.dataset.fallback && this.src !== this.dataset.fallback){this.src=this.dataset.fallback;}"
                                alt="<?= htmlspecialchars($primaryDisplayName) ?>"
                                class="mx-auto mt-2 h-36 w-36 object-contain drop-shadow"
                            >
                        </div>
                        <div class="rounded-2xl bg-slate-100/80 dark:bg-slate-800/50 p-3 text-center">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-amber-600 dark:text-amber-400">✨ <?= htmlspecialchars($text['shiny']) ?></span>
                            <img
                                src="<?= htmlspecialchars($officialArtworkShinyUrl) ?>"
                                data-fallback="<?= htmlspecialchars((string) ($pokemon['sprite_shiny_url'] ?: $pokemon['sprite_url'])) ?>"
                                onerror="if(this.dataset.fallback && this.src !== this.dataset.fallback){this.src=this.dataset.fallback;}"
                                alt="<?= htmlspecialchars($primaryDisplayName . ' ' . $text['shiny']) ?>"
                                class="mx-auto mt-2 h-36 w-36 object-contain drop-shadow"
                            >
                        </div>
                    </div>

                    <!-- Types -->
                    <div class="mt-4 flex flex-wrap justify-center gap-2">
                        <?php foreach ($pokemon['types'] as $type): ?>
                            <?php $typeKey = strtolower((string) $type); ?>
                            <span class="rounded-full px-4 py-1 text-xs font-extrabold uppercase tracking-wider shadow-sm <?= htmlspecialchars($typeColors[$typeKey] ?? 'bg-slate-500 text-white') ?>">
                                <?= htmlspecialchars(pkdexTranslateTypeLabel((string) $type, $selectedLanguage)) ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Attributes Grid -->
                <dl class="mt-5 grid grid-cols-2 gap-2.5 text-sm">
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800 px-3 py-2">
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['height']) ?></dt>
                        <dd class="mt-0.5 font-mono font-bold"><?= number_format(((int) $pokemon['height']) / 10, 1) ?> m</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800 px-3 py-2">
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['weight']) ?></dt>
                        <dd class="mt-0.5 font-mono font-bold"><?= number_format(((int) $pokemon['weight']) / 10, 1) ?> kg</dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800 px-3 py-2">
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['base_exp']) ?></dt>
                        <dd class="mt-0.5 font-mono font-bold"><?= $pokemon['base_experience'] !== null ? (int) $pokemon['base_experience'] : '—' ?></dd>
                    </div>
                    <div class="rounded-xl bg-slate-50 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800 px-3 py-2">
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['egg_group']) ?></dt>
                        <dd class="mt-0.5 font-semibold text-xs leading-snug"><?= htmlspecialchars(pkdexFormatEggGroups($pokemon['egg_groups'] ?? null, $selectedLanguage)) ?></dd>
                    </div>
                    <div class="col-span-2 rounded-xl bg-slate-50 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800 px-3 py-2.5">
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5"><?= htmlspecialchars($text['gender']) ?></dt>
                        <?php if (is_numeric($pokemon['male_percentage'] ?? null) && is_numeric($pokemon['female_percentage'] ?? null)): ?>
                            <?php
                            $malePct = (float) $pokemon['male_percentage'];
                            $femalePct = (float) $pokemon['female_percentage'];
                            ?>
                            <div class="flex h-2 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800">
                                <?php if ($malePct > 0): ?>
                                    <div class="bg-sky-500" style="width: <?= $malePct ?>%"></div>
                                <?php endif; ?>
                                <?php if ($femalePct > 0): ?>
                                    <div class="bg-pink-500" style="width: <?= $femalePct ?>%"></div>
                                <?php endif; ?>
                            </div>
                            <div class="mt-1.5 flex justify-between text-xs font-bold">
                                <span class="text-sky-600 dark:text-sky-400">♂ <?= rtrim(rtrim(number_format($malePct, 1), '0'), '.') ?>%</span>
                                <span class="text-pink-600 dark:text-pink-400">♀ <?= rtrim(rtrim(number_format($femalePct, 1), '0'), '.') ?>%</span>
                            </div>
                        <?php else: ?>
                            <dd class="text-xs font-semibold text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['genderless']) ?></dd>
                        <?php endif; ?>
                    </div>
                </dl>
            </article>

            <!-- Base Stats & Type Effectiveness Card -->
            <article class="pk-card rounded-2xl p-5 sm:p-6 shadow-sm flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between">
                        <h2 class="text-base font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                            <span>📊</span> <?= htmlspecialchars($text['stats']) ?>
                        </h2>
                        <span class="rounded-full bg-blue-500/10 px-2.5 py-0.5 font-mono text-xs font-extrabold text-blue-600 dark:text-blue-400">
                            <?= htmlspecialchars($text['bst']) ?>: <?= $baseStatTotal ?>
                        </span>
                    </div>

                    <ul class="mt-4 space-y-2.5">
                        <?php foreach ($pokemon['stats'] as $stat): ?>
                            <?php
                            $statName = (string) $stat['name'];
                            $value = (int) $stat['value'];
                            $barWidth = min(100, (int) round(($value / 200) * 100));
                            $barColor = pkdexStatBarColorClass($value);
                            ?>
                            <li class="grid grid-cols-[72px_1fr_36px] items-center gap-2.5 text-xs sm:text-sm">
                                <span class="font-bold text-slate-600 dark:text-slate-300"><?= htmlspecialchars($statLabels[$statName] ?? pkdexFormatGameVersionLabel($statName)) ?></span>
                                <div class="h-3 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800">
                                    <div class="h-full rounded-full <?= $barColor ?> transition-all duration-300" style="width: <?= $barWidth ?>%"></div>
                                </div>
                                <span class="text-right font-mono font-extrabold text-slate-900 dark:text-slate-100"><?= $value ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <!-- Type Effectiveness -->
                <div class="mt-6 pt-5 border-t border-slate-200/80 dark:border-slate-800 space-y-3.5">
                    <h3 class="text-sm font-extrabold tracking-tight text-slate-900 dark:text-white"><?= htmlspecialchars($text['type_eff']) ?></h3>

                    <div>
                        <p class="text-[11px] font-bold uppercase tracking-wider text-rose-600 dark:text-rose-400 mb-1.5"><?= htmlspecialchars($text['weaknesses']) ?></p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php if ($weaknesses === []): ?>
                                <span class="text-xs text-slate-400"><?= htmlspecialchars($text['none']) ?></span>
                            <?php else: ?>
                                <?php foreach ($weaknesses as $type => $multiplier): ?>
                                    <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase <?= htmlspecialchars($typeColors[$type] ?? 'bg-slate-500 text-white') ?>">
                                        <span><?= htmlspecialchars(pkdexTranslateTypeLabel((string) $type, $selectedLanguage)) ?></span>
                                        <span class="rounded bg-black/20 px-1 text-[10px]"><?= rtrim(rtrim(number_format($multiplier, 2), '0'), '.') ?>×</span>
                                    </span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div>
                        <p class="text-[11px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400 mb-1.5"><?= htmlspecialchars($text['resistances']) ?></p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php if ($resistances === []): ?>
                                <span class="text-xs text-slate-400"><?= htmlspecialchars($text['none']) ?></span>
                            <?php else: ?>
                                <?php foreach ($resistances as $type => $multiplier): ?>
                                    <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase <?= htmlspecialchars($typeColors[$type] ?? 'bg-slate-500 text-white') ?>">
                                        <span><?= htmlspecialchars(pkdexTranslateTypeLabel((string) $type, $selectedLanguage)) ?></span>
                                        <span class="rounded bg-black/20 px-1 text-[10px]"><?= rtrim(rtrim(number_format($multiplier, 2), '0'), '.') ?>×</span>
                                    </span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($immunities !== []): ?>
                        <div>
                            <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5"><?= htmlspecialchars($text['immunities']) ?></p>
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach ($immunities as $type => $multiplier): ?>
                                    <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase <?= htmlspecialchars($typeColors[$type] ?? 'bg-slate-500 text-white') ?>">
                                        <span><?= htmlspecialchars(pkdexTranslateTypeLabel((string) $type, $selectedLanguage)) ?></span>
                                        <span class="rounded bg-black/25 px-1 text-[10px]">0×</span>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </article>

            <!-- Evolution Tree Card -->
            <article class="pk-card rounded-2xl p-5 sm:p-6 shadow-sm">
                <h2 class="text-base font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                    <span>🌱</span> <?= htmlspecialchars($text['evolution_tree']) ?>
                </h2>

                <?php if ($evolutionStages === []): ?>
                    <p class="mt-6 text-center text-sm text-slate-500 dark:text-slate-400"><?= $text['no_evolution'] ?></p>
                <?php else: ?>
                    <div class="mt-5 flex flex-col items-center gap-3">
                        <?php $stageIndex = 0; ?>
                        <?php foreach ($evolutionStages as $depth => $stageGroup): ?>
                            <?php if ($stageIndex > 0): ?>
                                <div class="text-lg font-bold text-slate-400 dark:text-slate-500" aria-hidden="true">↓</div>
                            <?php endif; ?>
                            <?php $stageIndex++; ?>

                            <?php $countInStage = count($stageGroup); ?>
                            <div class="w-full <?= $countInStage === 1 ? 'flex justify-center' : ($countInStage > 4 ? 'grid grid-cols-2 sm:grid-cols-4 gap-2.5' : 'grid grid-cols-2 gap-3') ?>">
                                <?php foreach ($stageGroup as $stage): ?>
                                    <?php
                                    $isCurrent = (int) $stage['to_pokemon_id'] === (int) $pokemon['pokemon_id'];
                                    $stageName = $selectedLanguage === 'ja' && !empty($stage['name_japanese'])
                                        ? (string) $stage['name_japanese']
                                        : pkdexFormatGameVersionLabel((string) $stage['name']);
                                    $method = trim((string) ($stage['evolution_method'] ?? ''));
                                    if ($method === '' && $stage['min_level'] !== null) {
                                        $method = 'Level ' . (int) $stage['min_level'];
                                    }
                                    ?>
                                    <a
                                        href="details.php?id=<?= (int) $stage['to_pokemon_id'] ?><?= $selectedVersion !== '' ? '&version=' . urlencode($selectedVersion) : '' ?>"
                                        class="evo-link flex flex-col items-center rounded-xl border p-3 text-center transition hover:scale-[1.03] <?= $isCurrent ? 'border-blue-500 bg-blue-500/10 ring-1 ring-blue-500/40' : 'border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-900/50 hover:border-blue-400' ?> <?= $countInStage === 1 ? 'w-44' : '' ?>"
                                    >
                                        <img src="<?= htmlspecialchars((string) $stage['sprite_url']) ?>" alt="<?= htmlspecialchars($stageName) ?>" class="h-16 w-16 object-contain" loading="lazy">
                                        <p class="mt-1 text-xs sm:text-sm font-bold <?= $isCurrent ? 'text-blue-600 dark:text-blue-400' : 'text-slate-800 dark:text-slate-200' ?>">
                                            <?= htmlspecialchars($stageName) ?>
                                        </p>
                                        <?php if ($method !== ''): ?>
                                            <span class="mt-1 rounded-md bg-slate-200/80 dark:bg-slate-800 px-2 py-0.5 text-[10px] font-semibold text-slate-600 dark:text-slate-300 leading-tight">
                                                <?= htmlspecialchars($method) ?>
                                            </span>
                                        <?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>
        </section>

        <!-- Bottom Section: Moves + Locations -->
        <section class="mt-6 grid gap-5 lg:grid-cols-3 lg:items-start">
            <!-- Moves Panel -->
            <article class="pk-card rounded-2xl p-5 sm:p-6 shadow-sm lg:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                        <span>⚔️</span> <?= htmlspecialchars($text['moves']) ?>
                    </h2>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative">
                            <input
                                id="move-search-input"
                                type="search"
                                placeholder="<?= htmlspecialchars($text['search_moves']) ?>"
                                class="w-40 sm:w-48 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950/70 px-3 py-1.5 text-xs text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/25"
                            >
                        </div>

                        <?php if ($versionGroups !== []): ?>
                            <label for="version" class="sr-only"><?= htmlspecialchars($text['select_version']) ?></label>
                            <select
                                id="version"
                                name="version"
                                class="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950/70 px-3 py-1.5 text-xs sm:text-sm font-semibold text-slate-800 dark:text-slate-100 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/25"
                            >
                                <?php foreach ($versionGroups as $version): ?>
                                    <option value="<?= htmlspecialchars($version) ?>" <?= $version === $selectedVersion ? 'selected' : '' ?>>
                                        <?= htmlspecialchars(pkdexFormatGameVersionLabelLocalized($version, $selectedLanguage)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Learn Method Tabs -->
                <div class="mt-4 flex flex-wrap items-center gap-1.5 border-b border-slate-200/80 dark:border-slate-800 pb-3" id="move-method-switcher">
                    <?php
                    $methodTabs = [
                        'level-up' => $text['method_level_up'],
                        'machine' => $text['method_machine'],
                        'egg' => $text['method_egg'],
                        'tutor' => $text['method_tutor'],
                    ];
                    ?>
                    <?php foreach ($methodTabs as $methodKey => $methodLabel): ?>
                        <?php $isActive = $selectedMethod === $methodKey; ?>
                        <?php $methodCount = count($currentMovesByMethod[$methodKey] ?? []); ?>
                        <button
                            type="button"
                            data-method="<?= htmlspecialchars($methodKey) ?>"
                            class="method-tab-btn inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition <?= $isActive ? 'bg-blue-600 text-white shadow-sm' : 'bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700' ?>"
                        >
                            <span><?= htmlspecialchars($methodLabel) ?></span>
                            <span class="method-count rounded-full bg-black/15 px-1.5 text-[10px]"><?= $methodCount ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="mt-4 overflow-x-auto pk-scrollbar rounded-xl border border-slate-200 dark:border-slate-800">
                    <table class="w-full min-w-[660px] text-left text-xs">
                        <thead>
                            <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-900/80 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <th class="px-3 py-2.5"><?= htmlspecialchars($text['col_move']) ?></th>
                                <th class="px-3 py-2.5"><?= htmlspecialchars($text['col_type']) ?></th>
                                <th class="px-3 py-2.5" id="moves-secondary-header"><?= $selectedMethod === 'level-up' ? htmlspecialchars($text['col_level']) : htmlspecialchars($text['col_machine']) ?></th>
                                <th class="px-3 py-2.5"><?= htmlspecialchars($text['col_category']) ?></th>
                                <th class="px-3 py-2.5 text-right"><?= htmlspecialchars($text['col_power']) ?></th>
                                <th class="px-3 py-2.5 text-right"><?= htmlspecialchars($text['col_acc']) ?></th>
                                <th class="px-3 py-2.5 text-right"><?= htmlspecialchars($text['col_pp']) ?></th>
                                <th class="px-3 py-2.5 text-center"><?= htmlspecialchars($text['col_contact']) ?></th>
                            </tr>
                        </thead>
                        <tbody id="moves-table-body" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <?php if ($currentMoves === []): ?>
                                <tr>
                                    <td colspan="8" class="px-3 py-5 text-center text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['no_moves']) ?></td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($currentMoves as $move): ?>
                                    <?php $moveTypeKey = strtolower((string) ($move['move_type'] ?? '')); ?>
                                    <?php $catBadge = pkdexCategoryBadgeClass((string) ($move['category'] ?? '')); ?>
                                    <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition">
                                        <td class="px-3 py-2 font-semibold capitalize text-slate-900 dark:text-slate-100"><?= htmlspecialchars(str_replace('-', ' ', (string) $move['name'])) ?></td>
                                        <td class="px-3 py-2">
                                            <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase <?= htmlspecialchars($typeColors[$moveTypeKey] ?? 'bg-slate-500 text-white') ?>">
                                                <?= htmlspecialchars(pkdexTranslateTypeLabel((string) ($move['move_type'] ?? 'Unknown'), $selectedLanguage)) ?>
                                            </span>
                                        </td>
                                        <td class="px-3 py-2 font-mono font-bold text-slate-700 dark:text-slate-300">
                                            <?php if ($selectedMethod === 'level-up'): ?>
                                                <?= (int) $move['level'] > 0 ? (int) $move['level'] : '—' ?>
                                            <?php elseif ($selectedMethod === 'machine'): ?>
                                                <?= htmlspecialchars((string) ($move['machine'] ?? 'TM')) ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-2">
                                            <span class="inline-flex rounded-md border px-2 py-0.5 text-[10px] font-semibold <?= $catBadge ?>">
                                                <?= htmlspecialchars(pkdexTranslateCategory((string) ($move['category'] ?? 'Unknown'), $selectedLanguage)) ?>
                                            </span>
                                        </td>
                                        <td class="px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300"><?= isset($move['power']) && $move['power'] !== null ? (int) $move['power'] : '—' ?></td>
                                        <td class="px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300"><?= isset($move['accuracy']) && $move['accuracy'] !== null ? ((int) $move['accuracy']) . '%' : '—' ?></td>
                                        <td class="px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300"><?= isset($move['pp']) && $move['pp'] !== null ? ((int) $move['pp']) . ' / ' . (int) ($move['max_pp'] ?? $move['pp']) : '—' ?></td>
                                        <td class="px-3 py-2 text-center text-slate-600 dark:text-slate-400">
                                            <?php if (!array_key_exists('makes_contact', $move) || $move['makes_contact'] === null): ?>—<?php else: ?><?= $move['makes_contact'] ? htmlspecialchars($text['yes']) : htmlspecialchars($text['no']) ?><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </article>

            <!-- Locations Panel -->
            <article class="pk-card rounded-2xl p-5 sm:p-6 shadow-sm">
                <div class="flex items-center justify-between gap-2 mb-4">
                    <h2 class="text-base font-extrabold tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
                        <span>🗺️</span> <?= htmlspecialchars($text['locations']) ?>
                    </h2>
                    <?php if ($selectedVersion !== ''): ?>
                        <span id="locations-version-pill" class="rounded-full bg-slate-100 dark:bg-slate-800 px-2.5 py-0.5 text-[11px] font-bold text-slate-600 dark:text-slate-300">
                            <?= htmlspecialchars(pkdexFormatGameVersionLabelLocalized($selectedVersion, $selectedLanguage)) ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div id="locations-list" class="space-y-2">
                    <?php if ($selectedVersion === ''): ?>
                        <p class="text-sm text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['no_version']) ?></p>
                    <?php elseif ($currentLocations === []): ?>
                        <p class="text-sm text-slate-500 dark:text-slate-400"><?= htmlspecialchars($text['no_locations']) ?></p>
                    <?php else: ?>
                        <?php foreach ($currentLocations as $location): ?>
                            <div class="flex items-center justify-between gap-2 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50/80 dark:bg-slate-900/60 px-3.5 py-2.5 text-xs sm:text-sm font-semibold text-slate-800 dark:text-slate-200">
                                <span><?= htmlspecialchars((string) $location['name']) ?></span>
                                <?php if ($location['max_chance'] !== null): ?>
                                    <span class="shrink-0 rounded-full bg-blue-500/15 px-2 py-0.5 font-mono text-[11px] font-bold text-blue-600 dark:text-blue-400"><?= (int) $location['max_chance'] ?>%</span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </article>
        </section>
    <?php endif; ?>
</main>

<script>
(() => {
    const activeLanguage = <?= json_encode($selectedLanguage, JSON_THROW_ON_ERROR) ?>;
    const i18n = {
        en: {
            themeToLight: 'Switch to light mode',
            themeToDark: 'Switch to dark mode',
            colLevel: 'Lv.',
            colMachine: 'Machine',
            colDetail: 'Method',
            noMoves: 'No moves for this method and version.',
            noLocations: 'No known wild encounter locations in this version.',
            noVersion: 'No game version selected.',
            yes: 'Yes',
            no: 'No',
            categories: { physical: 'Physical', special: 'Special', status: 'Status', unknown: 'Unknown' },
            types: {
                normal: 'Normal', fire: 'Fire', water: 'Water', electric: 'Electric',
                grass: 'Grass', ice: 'Ice', fighting: 'Fighting', poison: 'Poison',
                ground: 'Ground', flying: 'Flying', psychic: 'Psychic', bug: 'Bug',
                rock: 'Rock', ghost: 'Ghost', dragon: 'Dragon', dark: 'Dark',
                steel: 'Steel', fairy: 'Fairy',
            },
        },
        ja: {
            themeToLight: 'ライトモードに切替',
            themeToDark: 'ダークモードに切替',
            colLevel: 'Lv.',
            colMachine: 'マシン',
            colDetail: '詳細',
            noMoves: 'このバージョン・習得方法のわざはありません。',
            noLocations: 'このバージョンでの野生出現情報はありません。',
            noVersion: 'バージョンが選択されていません。',
            yes: 'はい',
            no: 'いいえ',
            categories: { physical: '物理', special: '特殊', status: '変化', unknown: '不明' },
            types: {
                normal: 'ノーマル', fire: 'ほのお', water: 'みず', electric: 'でんき',
                grass: 'くさ', ice: 'こおり', fighting: 'かくとう', poison: 'どく',
                ground: 'じめん', flying: 'ひこう', psychic: 'エスパー', bug: 'むし',
                rock: 'いわ', ghost: 'ゴースト', dragon: 'ドラゴン', dark: 'あく',
                steel: 'はがね', fairy: 'フェアリー',
            },
        },
    };
    const t = i18n[activeLanguage] || i18n.en;

    const themeToggle = document.getElementById('theme-toggle');
    const languageSelector = document.getElementById('language-selector');
    const STORAGE_THEME_KEY = 'pkdex:theme';
    const STORAGE_LANGUAGE_KEY = 'pkdex:selectedLanguage';
    const STORAGE_VERSION_KEY = 'pkdex:selectedVersion';

    // Track exact navigation depth from index.php in per-entry history.state for 0ms bfcache Back navigation.
    let historyDepth = 0;
    try {
        const currentState = window.history.state && typeof window.history.state === 'object' ? window.history.state : {};
        if (typeof currentState.pkdexDepth === 'number' && currentState.pkdexDepth >= 1) {
            historyDepth = currentState.pkdexDepth;
        } else {
            const pendingDepth = Number(sessionStorage.getItem('pkdex:pendingDepth') || '0');
            if (pendingDepth >= 1) {
                historyDepth = pendingDepth;
                window.history.replaceState({ ...currentState, pkdexDepth: historyDepth }, '', window.location.href);
            }
        }
        sessionStorage.removeItem('pkdex:pendingDepth');
    } catch (e) {}

    const backToMainListLink = document.getElementById('back-to-main-list');
    backToMainListLink?.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        try {
            const indexLanguage = sessionStorage.getItem('pkdex:indexLanguage');
            if (historyDepth >= 1 && window.history.length > historyDepth && indexLanguage === activeLanguage) {
                e.preventDefault();
                sessionStorage.setItem('pkdex:restoreScroll', '1');
                window.history.go(-historyDepth);
                return;
            }
            const originHref = sessionStorage.getItem('pkdex:indexOriginHref');
            if (originHref) {
                const target = new URL(originHref, window.location.origin);
                const latestVer = localStorage.getItem(STORAGE_VERSION_KEY);
                if (latestVer) target.searchParams.set('version', latestVer);
                if (activeLanguage !== 'en') target.searchParams.set('language', activeLanguage);
                else target.searchParams.delete('language');
                sessionStorage.setItem('pkdex:restoreScroll', '1');
                backToMainListLink.href = target.pathname + (target.searchParams.toString() ? '?' + target.searchParams.toString() : '');
            }
        } catch (err) {}
    });

    // Propagate incremented depth when hopping to another Pokémon via Prev/Next/Evolution links.
    const markNextHop = () => {
        if (historyDepth >= 1) {
            try { sessionStorage.setItem('pkdex:pendingDepth', String(historyDepth + 1)); } catch (e) {}
        }
    };
    document.querySelectorAll('.neighbor-link, .evo-link').forEach((link) => {
        link.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            markNextHop();
        });
    });

    const setCookie = (name, value, days = 365) => {
        try {
            const expires = new Date(Date.now() + days * 864e5).toUTCString();
            const secure = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = `${name}=${encodeURIComponent(value)}; expires=${expires}; path=/; SameSite=Lax${secure}`;
        } catch (e) {}
    };

    const applyTheme = (theme) => {
        const normalized = theme === 'light' ? 'light' : 'dark';
        document.documentElement.dataset.theme = normalized;
        if (themeToggle) {
            themeToggle.textContent = normalized === 'dark' ? '🌙' : '☀️';
            themeToggle.setAttribute('aria-label', normalized === 'dark' ? t.themeToLight : t.themeToDark);
        }
    };

    applyTheme(document.documentElement.dataset.theme || 'dark');
    themeToggle?.addEventListener('click', () => {
        const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        applyTheme(next);
        try { localStorage.setItem(STORAGE_THEME_KEY, next); } catch (e) {}
        setCookie('pkdex_theme', next);
    });

    languageSelector?.addEventListener('change', () => {
        const nextLang = languageSelector.value === 'ja' ? 'ja' : 'en';
        try {
            localStorage.setItem(STORAGE_LANGUAGE_KEY, nextLang);
            sessionStorage.removeItem('pkdex:pendingDepth');
        } catch (e) {}
        setCookie('pkdex_language', nextLang);
        const url = new URL(window.location.href);
        if (nextLang !== 'en') url.searchParams.set('language', nextLang); else url.searchParams.delete('language');
        window.location.href = url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : '');
    });

    // Keyboard navigation: Left/Right arrows move to prev/next Pokémon
    document.addEventListener('keydown', (e) => {
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName || '')) return;
        if (e.metaKey || e.ctrlKey || e.altKey) return;
        if (e.key === 'ArrowLeft') {
            const prev = document.getElementById('prev-pokemon-link');
            if (prev) {
                markNextHop();
                window.location.href = prev.href;
            }
        } else if (e.key === 'ArrowRight') {
            const next = document.getElementById('next-pokemon-link');
            if (next) {
                markNextHop();
                window.location.href = next.href;
            }
        }
    });

<?php if ($pokemon !== null): ?>
    const movesByVersion = <?= json_encode($movesByVersionAndMethod, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    const locationsByVersion = <?= json_encode($locationsByVersion, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    const versionLabels = <?= json_encode(
        array_combine($versionGroups, array_map(static fn (string $v): string => pkdexFormatGameVersionLabelLocalized($v, $selectedLanguage), $versionGroups)),
        JSON_THROW_ON_ERROR
    ) ?>;
    const typeColorMap = <?= json_encode($typeColors, JSON_THROW_ON_ERROR) ?>;

    let activeVersion = <?= json_encode($selectedVersion, JSON_THROW_ON_ERROR) ?>;
    let activeMethod = <?= json_encode($selectedMethod, JSON_THROW_ON_ERROR) ?>;

    const versionSelect = document.getElementById('version');
    const methodSwitcher = document.getElementById('move-method-switcher');
    const moveSearchInput = document.getElementById('move-search-input');
    const moveTableBody = document.getElementById('moves-table-body');
    const secondaryHeader = document.getElementById('moves-secondary-header');
    const locationsList = document.getElementById('locations-list');
    const locationsVersionPill = document.getElementById('locations-version-pill');

    const categoryBadgeClass = (cat) => {
        const k = String(cat || '').toLowerCase();
        if (k === 'physical') return 'bg-orange-500/15 text-orange-600 dark:text-orange-300 border-orange-500/30';
        if (k === 'special') return 'bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 border-indigo-500/30';
        if (k === 'status') return 'bg-slate-500/15 text-slate-600 dark:text-slate-300 border-slate-500/30';
        return 'bg-slate-500/10 text-slate-500 border-slate-500/20';
    };

    const localizeType = (typeName) => {
        const k = String(typeName || '').toLowerCase();
        return t.types[k] || String(typeName || 'Unknown');
    };

    const updateNavigationLinksVersion = (ver) => {
        if (!ver) return;
        const selectors = ['#back-to-main-list', '.neighbor-link', '.evo-link'];
        document.querySelectorAll(selectors.join(', ')).forEach((link) => {
            const url = new URL(link.href, window.location.origin);
            url.searchParams.set('version', ver);
            link.href = url.pathname + url.search;
        });
    };

    const updateMethodCounts = () => {
        const versionMoves = movesByVersion[activeVersion] || {};
        methodSwitcher?.querySelectorAll('button[data-method]').forEach((btn) => {
            const m = btn.dataset.method;
            const count = Array.isArray(versionMoves[m]) ? versionMoves[m].length : 0;
            const badge = btn.querySelector('.method-count');
            if (badge) badge.textContent = String(count);
        });
    };

    const renderMoves = () => {
        if (!moveTableBody || !secondaryHeader) return;
        const versionMoves = movesByVersion[activeVersion] || {};
        const allMoves = Array.isArray(versionMoves[activeMethod]) ? versionMoves[activeMethod] : [];
        const query = (moveSearchInput?.value || '').trim().toLowerCase();

        secondaryHeader.textContent = activeMethod === 'level-up'
            ? t.colLevel
            : (activeMethod === 'machine' ? t.colMachine : t.colDetail);

        const moves = query === '' ? allMoves : allMoves.filter((move) => {
            const name = String(move.name || '').replaceAll('-', ' ').toLowerCase();
            const typeEn = String(move.move_type || '').toLowerCase();
            const typeLoc = localizeType(typeEn).toLowerCase();
            const machine = String(move.machine || '').toLowerCase();
            return name.includes(query) || typeEn.includes(query) || typeLoc.includes(query) || machine.includes(query);
        });

        moveTableBody.innerHTML = '';
        if (moves.length === 0) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 8;
            td.className = 'px-3 py-5 text-center text-slate-500 dark:text-slate-400';
            td.textContent = t.noMoves;
            tr.appendChild(td);
            moveTableBody.appendChild(tr);
            return;
        }

        const fragment = document.createDocumentFragment();
        moves.forEach((move) => {
            const tr = document.createElement('tr');
            tr.className = 'hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition';

            const tdName = document.createElement('td');
            tdName.className = 'px-3 py-2 font-semibold capitalize text-slate-900 dark:text-slate-100';
            tdName.textContent = String(move.name ?? '').replaceAll('-', ' ');

            const tdType = document.createElement('td');
            tdType.className = 'px-3 py-2';
            const typeKey = String(move.move_type ?? 'unknown').toLowerCase();
            const typePill = document.createElement('span');
            typePill.className = 'inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ' + (typeColorMap[typeKey] || 'bg-slate-500 text-white');
            typePill.textContent = localizeType(typeKey);
            tdType.appendChild(typePill);

            const tdDetail = document.createElement('td');
            tdDetail.className = 'px-3 py-2 font-mono font-bold text-slate-700 dark:text-slate-300';
            if (activeMethod === 'level-up') {
                tdDetail.textContent = Number(move.level ?? 0) > 0 ? String(Number(move.level)) : '—';
            } else if (activeMethod === 'machine') {
                const machineLabel = move.machine || 'TM';
                const badge = document.createElement('span');
                badge.className = 'inline-flex rounded-md px-1.5 py-0.5 text-[11px] ' + (String(machineLabel).startsWith('HM')
                    ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                    : 'bg-blue-500/15 text-blue-700 dark:text-blue-300');
                badge.textContent = machineLabel;
                tdDetail.appendChild(badge);
            } else {
                tdDetail.textContent = '—';
            }

            const tdCat = document.createElement('td');
            tdCat.className = 'px-3 py-2';
            const catKey = String(move.category ?? 'unknown').toLowerCase();
            const catPill = document.createElement('span');
            catPill.className = 'inline-flex rounded-md border px-2 py-0.5 text-[10px] font-semibold ' + categoryBadgeClass(catKey);
            catPill.textContent = t.categories[catKey] || String(move.category ?? 'Unknown');
            tdCat.appendChild(catPill);

            const tdPower = document.createElement('td');
            tdPower.className = 'px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300';
            tdPower.textContent = move.power === null || move.power === undefined ? '—' : String(Number(move.power));

            const tdAcc = document.createElement('td');
            tdAcc.className = 'px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300';
            tdAcc.textContent = move.accuracy === null || move.accuracy === undefined ? '—' : `${Number(move.accuracy)}%`;

            const tdPp = document.createElement('td');
            tdPp.className = 'px-3 py-2 text-right font-mono text-slate-700 dark:text-slate-300';
            tdPp.textContent = move.pp === null || move.pp === undefined ? '—' : `${Number(move.pp)} / ${Number(move.max_pp ?? move.pp)}`;

            const tdContact = document.createElement('td');
            tdContact.className = 'px-3 py-2 text-center text-slate-600 dark:text-slate-400';
            tdContact.textContent = move.makes_contact === null || move.makes_contact === undefined ? '—' : (move.makes_contact ? t.yes : t.no);

            tr.append(tdName, tdType, tdDetail, tdCat, tdPower, tdAcc, tdPp, tdContact);
            fragment.appendChild(tr);
        });
        moveTableBody.appendChild(fragment);
    };

    const renderLocations = () => {
        if (!locationsList) return;
        if (locationsVersionPill) {
            locationsVersionPill.textContent = versionLabels[activeVersion] || activeVersion;
        }
        locationsList.innerHTML = '';
        if (!activeVersion) {
            const p = document.createElement('p');
            p.className = 'text-sm text-slate-500 dark:text-slate-400';
            p.textContent = t.noVersion;
            locationsList.appendChild(p);
            return;
        }
        const items = Array.isArray(locationsByVersion[activeVersion]) ? locationsByVersion[activeVersion] : [];
        if (items.length === 0) {
            const p = document.createElement('p');
            p.className = 'text-sm text-slate-500 dark:text-slate-400';
            p.textContent = t.noLocations;
            locationsList.appendChild(p);
            return;
        }
        const fragment = document.createDocumentFragment();
        items.forEach((loc) => {
            const row = document.createElement('div');
            row.className = 'flex items-center justify-between gap-2 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50/80 dark:bg-slate-900/60 px-3.5 py-2.5 text-xs sm:text-sm font-semibold text-slate-800 dark:text-slate-200';
            const nameSpan = document.createElement('span');
            nameSpan.textContent = loc.name;
            row.appendChild(nameSpan);
            if (loc.max_chance !== null && loc.max_chance !== undefined) {
                const chanceSpan = document.createElement('span');
                chanceSpan.className = 'shrink-0 rounded-full bg-blue-500/15 px-2 py-0.5 font-mono text-[11px] font-bold text-blue-600 dark:text-blue-400';
                chanceSpan.textContent = `${Number(loc.max_chance)}%`;
                row.appendChild(chanceSpan);
            }
            fragment.appendChild(row);
        });
        locationsList.appendChild(fragment);
    };

    const setActiveMethod = (method) => {
        activeMethod = method;
        methodSwitcher?.querySelectorAll('button[data-method]').forEach((btn) => {
            const isActive = btn.dataset.method === activeMethod;
            btn.classList.toggle('bg-blue-600', isActive);
            btn.classList.toggle('text-white', isActive);
            btn.classList.toggle('shadow-sm', isActive);
            btn.classList.toggle('bg-slate-100', !isActive);
            btn.classList.toggle('dark:bg-slate-800', !isActive);
            btn.classList.toggle('text-slate-700', !isActive);
            btn.classList.toggle('dark:text-slate-300', !isActive);
        });
        renderMoves();
        const url = new URL(window.location.href);
        if (activeMethod !== 'level-up') url.searchParams.set('method', activeMethod); else url.searchParams.delete('method');
        window.history.replaceState(window.history.state, '', url.pathname + '?' + url.searchParams.toString());
    };

    methodSwitcher?.querySelectorAll('button[data-method]').forEach((btn) => {
        btn.addEventListener('click', () => setActiveMethod(btn.dataset.method || 'level-up'));
    });

    moveSearchInput?.addEventListener('input', renderMoves);

    // Zero-reload version switching!
    versionSelect?.addEventListener('change', () => {
        const nextVersion = versionSelect.value;
        if (!nextVersion) return;
        activeVersion = nextVersion;
        try { localStorage.setItem(STORAGE_VERSION_KEY, activeVersion); } catch (e) {}
        setCookie('pkdex_version', activeVersion);
        updateMethodCounts();
        renderMoves();
        renderLocations();
        updateNavigationLinksVersion(activeVersion);

        const url = new URL(window.location.href);
        url.searchParams.set('version', activeVersion);
        window.history.replaceState(window.history.state, '', url.pathname + '?' + url.searchParams.toString());
    });

    updateMethodCounts();
    renderMoves();
    renderLocations();
<?php endif; ?>
})();
</script>
</body>
</html>
