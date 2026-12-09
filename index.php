<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$selectedLanguage = pkdexResolveLanguage();

try {
    $repository = new PokemonRepository((new Database($config['db']))->pdo());
    $allowedVersions = pkdexGameVersions();
    $availableVersions = array_values(array_intersect($allowedVersions, $repository->listGameVersions()));
    if ($availableVersions === []) {
        $availableVersions = $allowedVersions;
    }

    $hasUrlVersion = isset($_GET['version']);
    $requestedVersion = $hasUrlVersion
        ? pkdexNormalizeGameVersion(trim((string) $_GET['version']))
        : (isset($_COOKIE['pkdex_version']) ? pkdexNormalizeGameVersion(trim((string) $_COOKIE['pkdex_version'])) : '');

    $hasUrlGen = isset($_GET['gen']);
    $selectedGen = $hasUrlGen
        ? trim((string) $_GET['gen'])
        : (isset($_COOKIE['pkdex_gen']) ? trim((string) $_COOKIE['pkdex_gen']) : 'all');

    $hasUrlType = isset($_GET['type']);
    $selectedType = $hasUrlType ? strtolower(trim((string) $_GET['type'])) : 'all';

    $hasUrlTab = isset($_GET['tab']);
    $requestedTab = $hasUrlTab
        ? trim((string) $_GET['tab'])
        : (isset($_COOKIE['pkdex_tab']) ? trim((string) $_COOKIE['pkdex_tab']) : 'pokemon');
    $selectedTab = in_array($requestedTab, ['pokemon', 'tmhm'], true) ? $requestedTab : 'pokemon';

    $search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';

    $generationFilters = pkdexGenerationFilters();
    $allTypes = pkdexAllTypes();

    $selectedVersion = in_array($requestedVersion, $availableVersions, true)
        ? $requestedVersion
        : ($availableVersions[0] ?? '');

    if ($selectedGen !== 'all' && !array_key_exists($selectedGen, $generationFilters)) {
        $selectedGen = 'all';
    }

    if ($selectedType !== 'all' && !in_array($selectedType, $allTypes, true)) {
        $selectedType = 'all';
    }

    if ($selectedVersion !== '') {
        pkdexSetPreferenceCookie('pkdex_version', $selectedVersion);
    }
    pkdexSetPreferenceCookie('pkdex_language', $selectedLanguage);
    pkdexSetPreferenceCookie('pkdex_gen', $selectedGen);
    pkdexSetPreferenceCookie('pkdex_tab', $selectedTab);

    // Fast ETag / 304 Not Modified check to avoid re-querying & re-sending the full catalog on repeat visits.
    $etagSeed = implode('|', [
        (string) filemtime(__FILE__),
        (string) filemtime(__DIR__ . '/src/ViewHelpers.php'),
        $repository->getCatalogFingerprint($selectedVersion),
        $selectedLanguage,
        $selectedVersion,
        $selectedGen,
        $selectedType,
        $selectedTab,
        $search,
    ]);
    $etag = '"' . sha1($etagSeed) . '"';
    header('Cache-Control: private, max-age=60');
    header('ETag: ' . $etag);
    header('Vary: Cookie');

    $clientEtag = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) : '';
    if ($clientEtag !== '' && ($clientEtag === $etag || $clientEtag === 'W/' . $etag)) {
        http_response_code(304);
        exit;
    }

    // Load complete catalog in 2 fast indexed queries so client search/filter/clear is instantaneous.
    $allPokemon = $repository->listPokemon();
    $gameTmhm = $selectedVersion !== '' ? $repository->listGameTmHm($selectedVersion) : [];
} catch (Throwable $exception) {
    pkdexRenderDatabaseErrorPage($selectedLanguage);
}

$palette = pkdexGameVersionPalette();
$typeColors = pkdexTypeColors();

$versionStyleMap = [];
foreach ($availableVersions as $versionKey) {
    $color = $palette[$versionKey] ?? ['bg' => '#e2e8f0', 'text' => '#0f172a'];
    $bg = isset($color['bg_secondary'])
        ? 'linear-gradient(110deg, ' . $color['bg'] . ' 0%, ' . $color['bg_secondary'] . ' 100%)'
        : $color['bg'];
    $versionStyleMap[$versionKey] = [
        'bg' => $bg,
        'text' => $color['text'],
    ];
}

// Pre-filter initial SSR slice so first paint matches URL filters immediately.
$initialFiltered = array_values(array_filter(
    $allPokemon,
    static function (array $entry) use ($search, $selectedGen, $selectedType, $generationFilters): bool {
        $pokemonId = (int) $entry['pokemon_id'];
        if ($selectedGen !== 'all' && isset($generationFilters[$selectedGen])) {
            $range = $generationFilters[$selectedGen];
            if ($pokemonId < $range['min'] || $pokemonId > $range['max']) {
                return false;
            }
        }
        if ($selectedType !== 'all') {
            $typesLower = array_map('strtolower', (array) ($entry['types'] ?? []));
            if (!in_array($selectedType, $typesLower, true)) {
                return false;
            }
        }
        if ($search !== '') {
            $needle = mb_strtolower($search, 'UTF-8');
            $enName = mb_strtolower((string) $entry['name'], 'UTF-8');
            $jaName = mb_strtolower((string) ($entry['name_japanese'] ?? ''), 'UTF-8');
            $idStr = (string) $pokemonId;
            $paddedId = str_pad($idStr, 4, '0', STR_PAD_LEFT);
            if (
                !str_contains($enName, $needle)
                && ($jaName === '' || !str_contains($jaName, $needle))
                && !str_contains($idStr, ltrim($needle, '#'))
                && !str_contains($paddedId, ltrim($needle, '#'))
            ) {
                return false;
            }
        }
        return true;
    }
));

$initialSsrCount = 36;
$initialPokemon = array_slice($initialFiltered, 0, $initialSsrCount);

$catalogPayload = array_map(static function (array $entry): array {
    return [
        'id' => (int) $entry['pokemon_id'],
        'name' => (string) $entry['name'],
        'nameJa' => (string) ($entry['name_japanese'] ?? ''),
        'sprite' => (string) $entry['sprite_url'],
        'types' => array_values(array_map(static fn (string $t): string => strtolower($t), (array) ($entry['types'] ?? []))),
    ];
}, $allPokemon);

$text = [
    'subtitle' => $selectedLanguage === 'ja'
        ? 'ポケモンのステータス・わざ・進化・生息地をすばやく検索。'
        : 'Fast local Pokédex with stats, moves, evolutions, locations & TM/HM coverage.',
    'language' => $selectedLanguage === 'ja' ? '言語' : 'Language',
    'theme_to_light' => $selectedLanguage === 'ja' ? 'ライトモードに切替' : 'Switch to light mode',
    'theme_to_dark' => $selectedLanguage === 'ja' ? 'ダークモードに切替' : 'Switch to dark mode',
    'tab_pokemon' => $selectedLanguage === 'ja' ? 'ポケモン' : 'Pokémon',
    'tab_tmhm' => $selectedLanguage === 'ja' ? 'わざマシン / ひでん' : 'TM / HM',
    'all_gens' => $selectedLanguage === 'ja' ? '全世代' : 'All Gens',
    'all_types' => $selectedLanguage === 'ja' ? '全タイプ' : 'All Types',
    'type_filter_label' => $selectedLanguage === 'ja' ? 'タイプ絞り込み' : 'Type',
    'search_label' => $selectedLanguage === 'ja' ? '名前または番号で検索' : 'Search by name or #',
    'search_pokemon_placeholder' => $selectedLanguage === 'ja' ? 'ピカチュウ、pikachu または 25（/ で検索）' : 'Search pikachu, ピカチュウ, or #25 (press /)',
    'search_tmhm_placeholder' => $selectedLanguage === 'ja' ? 'わざ名・タイプ・番号で検索（例: 24, fly）' : 'Search move name, type, or # (e.g. fly, 24)',
    'game_version' => $selectedLanguage === 'ja' ? 'ゲームバージョン' : 'Game Version',
    'select_game_version' => $selectedLanguage === 'ja' ? 'ゲームバージョンを選択' : 'Select game version',
    'toggle_versions' => $selectedLanguage === 'ja' ? 'バージョン切替' : 'Change version',
    'reset_filters' => $selectedLanguage === 'ja' ? 'フィルターをリセット' : 'Reset filters',
    'no_pokemon_in_db' => $selectedLanguage === 'ja'
        ? 'データベースにポケモンが見つかりません。先に <code>php update_database.php</code> を実行してください。'
        : 'No Pokémon found in the database. Run <code>php update_database.php</code> first.',
    'no_pokemon_filters' => $selectedLanguage === 'ja'
        ? '現在の条件に一致するポケモンは見つかりませんでした。'
        : 'No Pokémon match the current filters.',
    'tmhm_all' => $selectedLanguage === 'ja' ? 'すべて' : 'All',
    'tmhm_only_tm' => $selectedLanguage === 'ja' ? 'わざマシンのみ' : 'TM Only',
    'tmhm_only_hm' => $selectedLanguage === 'ja' ? 'ひでんマシンのみ' : 'HM Only',
    'tmhm_no_data' => $selectedLanguage === 'ja'
        ? 'このゲームバージョンのわざマシン/ひでんマシンデータが見つかりません。'
        : 'No TM/HM data found for this game version.',
    'tmhm_loading' => $selectedLanguage === 'ja' ? 'わざマシンを読み込み中...' : 'Loading TM/HM list...',
    'tmhm_machine' => $selectedLanguage === 'ja' ? 'マシン' : 'Machine',
    'tmhm_move_type' => $selectedLanguage === 'ja' ? 'タイプ' : 'Type',
    'tmhm_name' => $selectedLanguage === 'ja' ? 'わざ名' : 'Move',
    'tmhm_category' => $selectedLanguage === 'ja' ? '分類' : 'Category',
    'tmhm_power' => $selectedLanguage === 'ja' ? '威力' : 'Power',
    'tmhm_accuracy' => $selectedLanguage === 'ja' ? '命中' : 'Acc',
    'tmhm_pp' => $selectedLanguage === 'ja' ? 'PP (最大)' : 'PP (Max)',
    'tmhm_contact' => $selectedLanguage === 'ja' ? '接触' : 'Contact',
    'tmhm_no_match' => $selectedLanguage === 'ja'
        ? '選択した条件に一致するわざマシン/ひでんマシンがありません。'
        : 'No TM/HM entries match your current filter.',
    'no_data' => '—',
    'yes' => $selectedLanguage === 'ja' ? 'はい' : 'Yes',
    'no' => $selectedLanguage === 'ja' ? 'いいえ' : 'No',
    'showing_label' => $selectedLanguage === 'ja' ? '件表示' : 'shown',
    'back_to_top' => $selectedLanguage === 'ja' ? 'トップへ戻る' : 'Back to top',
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
    <title>PKDex — Pokédex Database</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <?= pkdexRenderThemeBootScript() ?>
    <style>
        <?= pkdexSharedStyles() ?>
    </style>
</head>
<body class="min-h-screen antialiased selection:bg-blue-500/30">
<div class="sticky top-0 z-30 border-b border-slate-200/80 dark:border-slate-800/80 bg-white/85 dark:bg-slate-950/85 backdrop-blur-md">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6">
        <a href="index.php" class="flex items-center gap-3 group">
            <img src="favicon.svg" alt="" class="h-9 w-9 rounded-xl shadow-sm transition group-hover:scale-105">
            <div>
                <div class="flex items-center gap-2">
                    <span class="text-lg font-black tracking-tight text-slate-900 dark:text-white">PKDex</span>
                    <span class="rounded-full bg-blue-500/10 px-2 py-0.5 text-[11px] font-bold text-blue-600 dark:text-blue-400"><?= count($allPokemon) ?></span>
                </div>
                <p class="hidden text-xs text-slate-500 dark:text-slate-400 sm:block"><?= htmlspecialchars($text['subtitle']) ?></p>
            </div>
        </a>

        <div class="flex items-center gap-2.5">
            <div class="inline-flex rounded-xl bg-slate-100 dark:bg-slate-900 p-1 border border-slate-200/80 dark:border-slate-800" id="content-tabs" role="tablist">
                <button
                    type="button"
                    role="tab"
                    data-tab="pokemon"
                    aria-selected="<?= $selectedTab === 'pokemon' ? 'true' : 'false' ?>"
                    class="tab-btn inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs sm:text-sm font-semibold transition <?= $selectedTab === 'pokemon' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white' ?>"
                >
                    <span>🧬</span>
                    <span><?= htmlspecialchars($text['tab_pokemon']) ?></span>
                </button>
                <button
                    type="button"
                    role="tab"
                    data-tab="tmhm"
                    aria-selected="<?= $selectedTab === 'tmhm' ? 'true' : 'false' ?>"
                    class="tab-btn inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs sm:text-sm font-semibold transition <?= $selectedTab === 'tmhm' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white' ?>"
                >
                    <span>💿</span>
                    <span><?= htmlspecialchars($text['tab_tmhm']) ?></span>
                    <span id="tmhm-count-pill" class="rounded-full bg-black/15 px-1.5 py-0.2 text-[10px] font-bold"><?= count($gameTmhm) ?></span>
                </button>
            </div>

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

<main class="mx-auto max-w-7xl px-4 py-5 sm:px-6 sm:py-6">
    <!-- Controls & Filters -->
    <section class="pk-card mb-6 rounded-2xl p-4 sm:p-5 shadow-sm space-y-4">
        <form method="get" id="filters-form" class="grid gap-3 md:grid-cols-12 md:items-end">
            <input type="hidden" id="active-tab-input" name="tab" value="<?= $selectedTab !== 'pokemon' ? htmlspecialchars($selectedTab) : '' ?>">
            <input type="hidden" id="version" name="version" value="<?= htmlspecialchars($selectedVersion) ?>">

            <div class="md:col-span-6">
                <label for="search" class="block text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5"><?= htmlspecialchars($text['search_label']) ?></label>
                <div class="relative">
                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-400">🔎</span>
                    <input
                        id="search"
                        name="search"
                        type="search"
                        autocomplete="off"
                        value="<?= htmlspecialchars($search) ?>"
                        placeholder="<?= htmlspecialchars($selectedTab === 'tmhm' ? $text['search_tmhm_placeholder'] : $text['search_pokemon_placeholder']) ?>"
                        class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950/70 py-2.5 pl-9 pr-9 text-sm text-slate-900 dark:text-slate-100 placeholder:text-slate-400 focus:border-blue-500 focus:bg-white dark:focus:bg-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-500/25"
                    >
                    <button
                        type="button"
                        id="clear-search-btn"
                        aria-label="Clear search"
                        class="<?= $search === '' ? 'hidden' : '' ?> absolute inset-y-0 right-2.5 flex items-center text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 text-sm font-bold px-1"
                    >✕</button>
                </div>
            </div>

            <div class="md:col-span-3" id="type-filter-wrapper">
                <label for="type-filter" class="block text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5"><?= htmlspecialchars($text['type_filter_label']) ?></label>
                <select
                    id="type-filter"
                    name="type"
                    class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950/70 px-3 py-2.5 text-sm font-semibold text-slate-800 dark:text-slate-100 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/25"
                >
                    <option value="all"><?= htmlspecialchars($text['all_types']) ?></option>
                    <?php foreach ($allTypes as $typeKey): ?>
                        <option value="<?= htmlspecialchars($typeKey) ?>" <?= $selectedType === $typeKey ? 'selected' : '' ?>>
                            <?= htmlspecialchars(ucfirst(pkdexTranslateTypeLabel($typeKey, $selectedLanguage))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-3">
                <label for="version-select" class="block text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5">🎮 <?= htmlspecialchars($text['game_version']) ?></label>
                <select
                    id="version-select"
                    autocomplete="off"
                    class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-950/70 px-3 py-2.5 text-sm font-semibold text-slate-800 dark:text-slate-100 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/25"
                >
                    <?php foreach ($availableVersions as $version): ?>
                        <option value="<?= htmlspecialchars($version) ?>" <?= $version === $selectedVersion ? 'selected' : '' ?>>
                            <?= htmlspecialchars(pkdexFormatGameVersionLabelLocalized($version, $selectedLanguage)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>

        <!-- Version pill bar (desktop quick switcher) -->
        <div id="version-selector" class="hidden sm:flex flex-wrap gap-1.5 pt-1">
            <?php foreach ($availableVersions as $version): ?>
                <?php $style = $versionStyleMap[$version] ?? ['bg' => '#e2e8f0', 'text' => '#0f172a']; ?>
                <button
                    type="button"
                    data-version-option="<?= htmlspecialchars($version) ?>"
                    class="version-option rounded-lg px-2.5 py-1 text-xs font-bold shadow-sm transition hover:brightness-110 focus:outline-none <?= $version === $selectedVersion ? 'ring-2 ring-offset-2 ring-blue-500 dark:ring-offset-slate-900 scale-[1.02]' : 'opacity-80 hover:opacity-100' ?>"
                    style="background: <?= htmlspecialchars($style['bg']) ?>; color: <?= htmlspecialchars($style['text']) ?>"
                >
                    <?= htmlspecialchars(pkdexFormatGameVersionLabelLocalized($version, $selectedLanguage)) ?>
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Generation Filter Strip -->
        <div id="gen-filters-row" class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/80 dark:border-slate-800/80 <?= $selectedTab !== 'pokemon' ? 'hidden' : '' ?>">
            <div class="flex flex-wrap gap-1.5" id="gen-filters">
                <button
                    type="button"
                    data-gen-label="all"
                    class="gen-filter-btn rounded-lg px-2.5 py-1.5 text-xs font-bold transition <?= $selectedGen === 'all' ? 'bg-blue-600 text-white shadow-sm' : 'bg-slate-100 dark:bg-slate-800/80 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700' ?>"
                ><?= htmlspecialchars($text['all_gens']) ?></button>
                <?php foreach ($generationFilters as $label => $range): ?>
                    <?php $isActive = $selectedGen === $label; ?>
                    <button
                        type="button"
                        data-gen-label="<?= htmlspecialchars($label) ?>"
                        data-min-id="<?= (int) $range['min'] ?>"
                        data-max-id="<?= (int) $range['max'] ?>"
                        class="gen-filter-btn rounded-lg px-2.5 py-1.5 text-xs font-bold transition <?= $isActive ? 'bg-blue-600 text-white shadow-sm' : 'bg-slate-100 dark:bg-slate-800/80 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700' ?>"
                    >
                        <?= htmlspecialchars(pkdexFormatGenerationLabel($label, $selectedLanguage)) ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <div class="flex items-center gap-3 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <span id="pokemon-result-count"><?= count($initialFiltered) ?> / <?= count($allPokemon) ?> <?= htmlspecialchars($text['showing_label']) ?></span>
                <button type="button" id="reset-filters-btn" class="hidden text-blue-600 dark:text-blue-400 hover:underline"><?= htmlspecialchars($text['reset_filters']) ?></button>
            </div>
        </div>
    </section>

    <?php if ($allPokemon === []): ?>
        <section class="rounded-2xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 p-5 text-sm font-medium">
            <?= $text['no_pokemon_in_db'] ?>
        </section>
    <?php else: ?>
        <!-- Pokémon Panel -->
        <section id="pokemon-panel" class="tab-panel <?= $selectedTab !== 'pokemon' ? 'hidden' : '' ?>">
            <div id="pokemon-grid" class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                <?php foreach ($initialPokemon as $entry): ?>
                    <?php
                    $pokemonId = (int) $entry['pokemon_id'];
                    $displayName = $selectedLanguage === 'ja' && !empty($entry['name_japanese'])
                        ? (string) $entry['name_japanese']
                        : (string) $entry['name'];
                    ?>
                    <a
                        href="details.php?id=<?= $pokemonId ?>&version=<?= urlencode($selectedVersion) ?>"
                        class="pokemon-card pk-card group relative flex flex-col items-center rounded-2xl p-3.5 shadow-sm hover:shadow-md hover:border-blue-400/70 dark:hover:border-blue-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                        data-pokemon-id="<?= $pokemonId ?>"
                    >
                        <span class="self-end font-mono text-[11px] font-bold text-slate-400 dark:text-slate-500">#<?= str_pad((string) $pokemonId, 4, '0', STR_PAD_LEFT) ?></span>
                        <div class="my-1 flex h-24 w-24 items-center justify-center rounded-2xl bg-slate-100/80 dark:bg-slate-800/50 transition group-hover:scale-105">
                            <img src="<?= htmlspecialchars((string) $entry['sprite_url']) ?>" alt="<?= htmlspecialchars($displayName) ?>" class="h-20 w-20 object-contain drop-shadow-sm" loading="lazy" decoding="async">
                        </div>
                        <h2 class="pokemon-name mt-2 text-center text-sm font-bold text-slate-900 dark:text-slate-100 <?= $selectedLanguage === 'ja' ? '' : 'capitalize' ?>">
                            <?= htmlspecialchars($displayName) ?>
                        </h2>
                        <div class="mt-2 flex flex-wrap justify-center gap-1">
                            <?php foreach ($entry['types'] as $type): ?>
                                <?php $typeKey = strtolower((string) $type); ?>
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide <?= htmlspecialchars($typeColors[$typeKey] ?? 'bg-slate-500 text-white') ?>">
                                    <?= htmlspecialchars(pkdexTranslateTypeLabel((string) $type, $selectedLanguage)) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
            <div id="scroll-sentinel" class="h-8 w-full" aria-hidden="true"></div>
            <p id="pokemon-empty-message" class="<?= $initialFiltered !== [] ? 'hidden' : '' ?> rounded-2xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 p-5 text-center text-sm font-medium">
                <?= htmlspecialchars($text['no_pokemon_filters']) ?>
            </p>
        </section>

        <!-- TM/HM Panel -->
        <section id="tmhm-panel" class="tab-panel <?= $selectedTab !== 'tmhm' ? 'hidden' : '' ?>">
            <div class="pk-card mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl p-3 sm:px-4 shadow-sm">
                <div class="flex flex-wrap items-center gap-1.5" id="tmhm-type-switcher">
                    <button type="button" data-tmhm-type="all" class="rounded-lg px-3 py-1.5 text-xs font-bold transition bg-blue-600 text-white shadow-sm"><?= htmlspecialchars($text['tmhm_all']) ?></button>
                    <button type="button" data-tmhm-type="tm" class="rounded-lg px-3 py-1.5 text-xs font-bold transition bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700"><?= htmlspecialchars($text['tmhm_only_tm']) ?></button>
                    <button type="button" data-tmhm-type="hm" class="rounded-lg px-3 py-1.5 text-xs font-bold transition bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700"><?= htmlspecialchars($text['tmhm_only_hm']) ?></button>
                </div>
                <div class="flex items-center gap-2 text-xs font-semibold text-slate-500 dark:text-slate-400">
                    <span id="tmhm-version-badge" class="rounded-full bg-slate-100 dark:bg-slate-800 px-2.5 py-1 text-slate-700 dark:text-slate-200">
                        <?= htmlspecialchars(pkdexFormatGameVersionLabelLocalized($selectedVersion, $selectedLanguage)) ?>
                    </span>
                    <span id="tmhm-visible-count"><?= count($gameTmhm) ?> <?= htmlspecialchars($text['showing_label']) ?></span>
                </div>
            </div>

            <div id="tmhm-loading-banner" class="hidden pk-card mb-4 rounded-2xl p-6 text-center text-sm font-semibold text-slate-500 dark:text-slate-400">
                <?= htmlspecialchars($text['tmhm_loading']) ?>
            </div>

            <div id="tmhm-table-container" class="<?= $gameTmhm === [] ? 'hidden' : '' ?> pk-card overflow-hidden rounded-2xl shadow-sm">
                <div class="overflow-x-auto pk-scrollbar">
                    <table class="w-full min-w-[780px] text-left text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-900/80 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <th class="px-4 py-3 w-24"><?= htmlspecialchars($text['tmhm_machine']) ?></th>
                                <th class="px-4 py-3 w-48"><?= htmlspecialchars($text['tmhm_name']) ?></th>
                                <th class="px-4 py-3 w-28"><?= htmlspecialchars($text['tmhm_move_type']) ?></th>
                                <th class="px-4 py-3 w-28"><?= htmlspecialchars($text['tmhm_category']) ?></th>
                                <th class="px-4 py-3 w-20 text-right"><?= htmlspecialchars($text['tmhm_power']) ?></th>
                                <th class="px-4 py-3 w-20 text-right"><?= htmlspecialchars($text['tmhm_accuracy']) ?></th>
                                <th class="px-4 py-3 w-28 text-right"><?= htmlspecialchars($text['tmhm_pp']) ?></th>
                                <th class="px-4 py-3 w-24 text-center"><?= htmlspecialchars($text['tmhm_contact']) ?></th>
                            </tr>
                        </thead>
                        <tbody id="tmhm-grid" class="divide-y divide-slate-100 dark:divide-slate-800/80">
                            <?php foreach ($gameTmhm as $entry): ?>
                                <?php $moveTypeKey = strtolower((string) ($entry['move_type'] ?? '')); ?>
                                <?php $catBadge = pkdexCategoryBadgeClass((string) $entry['category']); ?>
                                <tr class="tmhm-row hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition">
                                    <td class="px-4 py-2.5 font-mono text-xs font-bold">
                                        <span class="inline-flex rounded-md px-2 py-0.5 <?= $entry['type'] === 'HM' ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300' : 'bg-blue-500/15 text-blue-700 dark:text-blue-300' ?>">
                                            <?= htmlspecialchars((string) $entry['machine']) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-2.5 font-semibold capitalize text-slate-900 dark:text-slate-100"><?= htmlspecialchars(pkdexFormatGameVersionLabel((string) $entry['name'])) ?></td>
                                    <td class="px-4 py-2.5">
                                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide <?= htmlspecialchars($typeColors[$moveTypeKey] ?? 'bg-slate-500 text-white') ?>">
                                            <?= htmlspecialchars(pkdexTranslateTypeLabel((string) ($entry['move_type'] ?? 'Unknown'), $selectedLanguage)) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <span class="inline-flex rounded-md border px-2 py-0.5 text-[11px] font-semibold <?= $catBadge ?>">
                                            <?= htmlspecialchars(pkdexTranslateCategory((string) $entry['category'], $selectedLanguage)) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300"><?= $entry['power'] !== null ? (int) $entry['power'] : '—' ?></td>
                                    <td class="px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300"><?= $entry['accuracy'] !== null ? ((int) $entry['accuracy']) . '%' : '—' ?></td>
                                    <td class="px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300"><?= $entry['pp'] !== null ? ((int) $entry['pp']) . ' / ' . ((int) ($entry['max_pp'] ?? $entry['pp'])) : '—' ?></td>
                                    <td class="px-4 py-2.5 text-center text-xs text-slate-600 dark:text-slate-400">
                                        <?php if ($entry['makes_contact'] === null): ?>—<?php else: ?><?= $entry['makes_contact'] ? htmlspecialchars($text['yes']) : htmlspecialchars($text['no']) ?><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <p id="tmhm-empty-message" class="<?= $gameTmhm !== [] ? 'hidden' : '' ?> rounded-2xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 p-5 text-center text-sm font-medium">
                <?= htmlspecialchars($text['tmhm_no_data']) ?>
            </p>
            <p id="tmhm-filter-empty-message" class="hidden rounded-2xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 p-5 text-center text-sm font-medium">
                <?= htmlspecialchars($text['tmhm_no_match']) ?>
            </p>
        </section>
    <?php endif; ?>
</main>

<button
    id="back-to-top"
    type="button"
    aria-label="<?= htmlspecialchars($text['back_to_top']) ?>"
    class="hidden fixed bottom-5 right-5 z-20 flex h-11 w-11 items-center justify-center rounded-full bg-blue-600 text-white shadow-lg transition hover:bg-blue-700 hover:scale-105 focus:outline-none focus:ring-2 focus:ring-blue-400"
>↑</button>

<script>
(function () {
    const pokemonCatalog = <?= json_encode($catalogPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    const initialTmhm = <?= json_encode($gameTmhm, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    const typeColorMap = <?= json_encode($typeColors, JSON_THROW_ON_ERROR) ?>;
    const generationRanges = <?= json_encode($generationFilters, JSON_THROW_ON_ERROR) ?>;
    const availableVersions = <?= json_encode($availableVersions, JSON_THROW_ON_ERROR) ?>;
    const versionLabels = {
        en: <?= json_encode(array_combine($availableVersions, array_map(static fn (string $v): string => pkdexFormatGameVersionLabelLocalized($v, 'en'), $availableVersions)), JSON_THROW_ON_ERROR) ?>,
        ja: <?= json_encode(array_combine($availableVersions, array_map(static fn (string $v): string => pkdexFormatGameVersionLabelLocalized($v, 'ja'), $availableVersions)), JSON_THROW_ON_ERROR) ?>,
    };

    const i18n = {
        en: {
            searchPokemon: 'Search pikachu, ピカチュウ, or #25 (press /)',
            searchTmhm: 'Search move name, type, or # (e.g. fly, 24)',
            shown: 'shown',
            yes: 'Yes',
            no: 'No',
            themeToLight: 'Switch to light mode',
            themeToDark: 'Switch to dark mode',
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
            searchPokemon: 'ピカチュウ、pikachu または 25（/ で検索）',
            searchTmhm: 'わざ名・タイプ・番号で検索（例: 24, fly）',
            shown: '件表示',
            yes: 'はい',
            no: 'いいえ',
            themeToLight: 'ライトモードに切替',
            themeToDark: 'ダークモードに切替',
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

    const form = document.getElementById('filters-form');
    const searchInput = document.getElementById('search');
    const clearSearchBtn = document.getElementById('clear-search-btn');
    const typeFilterSelect = document.getElementById('type-filter');
    const typeFilterWrapper = document.getElementById('type-filter-wrapper');
    const versionInput = document.getElementById('version');
    const versionSelect = document.getElementById('version-select');
    const versionButtons = document.querySelectorAll('.version-option');
    const genFiltersRow = document.getElementById('gen-filters-row');
    const genButtons = document.querySelectorAll('.gen-filter-btn');
    const tabButtons = document.querySelectorAll('.tab-btn');
    const pokemonPanel = document.getElementById('pokemon-panel');
    const tmhmPanel = document.getElementById('tmhm-panel');
    const grid = document.getElementById('pokemon-grid');
    const sentinel = document.getElementById('scroll-sentinel');
    const pokemonEmptyMessage = document.getElementById('pokemon-empty-message');
    const resultCountNode = document.getElementById('pokemon-result-count');
    const resetFiltersBtn = document.getElementById('reset-filters-btn');
    const tmhmGrid = document.getElementById('tmhm-grid');
    const tmhmTableContainer = document.getElementById('tmhm-table-container');
    const tmhmLoadingBanner = document.getElementById('tmhm-loading-banner');
    const tmhmEmptyMessage = document.getElementById('tmhm-empty-message');
    const tmhmFilterEmptyMessage = document.getElementById('tmhm-filter-empty-message');
    const tmhmTypeSwitcher = document.getElementById('tmhm-type-switcher');
    const tmhmCountPill = document.getElementById('tmhm-count-pill');
    const tmhmVisibleCount = document.getElementById('tmhm-visible-count');
    const tmhmVersionBadge = document.getElementById('tmhm-version-badge');
    const languageSelector = document.getElementById('language-selector');
    const themeToggle = document.getElementById('theme-toggle');
    const backToTopBtn = document.getElementById('back-to-top');

    const STORAGE_VERSION_KEY = 'pkdex:selectedVersion';
    const STORAGE_TAB_KEY = 'pkdex:activeTab';
    const STORAGE_LANGUAGE_KEY = 'pkdex:selectedLanguage';
    const STORAGE_GEN_KEY = 'pkdex:selectedGen';
    const STORAGE_THEME_KEY = 'pkdex:theme';

    function setCookie(name, value, days = 365) {
        try {
            const expires = new Date(Date.now() + days * 864e5).toUTCString();
            const secure = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = `${name}=${encodeURIComponent(value)}; expires=${expires}; path=/; SameSite=Lax${secure}`;
        } catch (e) {}
    }

    function setStoredValue(key, value) {
        try { localStorage.setItem(key, value); } catch (e) {}
        if (key === STORAGE_VERSION_KEY) setCookie('pkdex_version', value);
        if (key === STORAGE_LANGUAGE_KEY) setCookie('pkdex_language', value);
        if (key === STORAGE_TAB_KEY) setCookie('pkdex_tab', value);
        if (key === STORAGE_GEN_KEY) setCookie('pkdex_gen', value);
        if (key === STORAGE_THEME_KEY) setCookie('pkdex_theme', value);
    }

    function getStoredValue(key) {
        try {
            const v = localStorage.getItem(key);
            if (v !== null) return v;
        } catch (e) {}
        return null;
    }

    const urlParams = new URLSearchParams(window.location.search);
    let activeLanguage = <?= json_encode($selectedLanguage, JSON_THROW_ON_ERROR) ?>;
    let activeVersion = <?= json_encode($selectedVersion, JSON_THROW_ON_ERROR) ?>;
    let activeGen = <?= json_encode($selectedGen, JSON_THROW_ON_ERROR) ?>;
    let activeType = <?= json_encode($selectedType, JSON_THROW_ON_ERROR) ?>;
    let activeTab = <?= json_encode($selectedTab, JSON_THROW_ON_ERROR) ?>;
    let activeTmhmType = 'all';

    // Respect URL params first; fall back to localStorage only when URL didn't specify it.
    if (!urlParams.has('version')) {
        const storedVer = getStoredValue(STORAGE_VERSION_KEY);
        if (storedVer && availableVersions.includes(storedVer)) {
            activeVersion = storedVer;
        }
    }
    if (!urlParams.has('gen')) {
        const storedGen = getStoredValue(STORAGE_GEN_KEY);
        if (storedGen && (storedGen === 'all' || Object.prototype.hasOwnProperty.call(generationRanges, storedGen))) {
            activeGen = storedGen;
        }
    }
    if (!urlParams.has('tab')) {
        const storedTab = getStoredValue(STORAGE_TAB_KEY);
        if (storedTab === 'pokemon' || storedTab === 'tmhm') {
            activeTab = storedTab;
        }
    }

    // In-memory cache of TM/HM entries per game version (zero reload switching).
    const tmhmCache = new Map();
    if (activeVersion) {
        tmhmCache.set(<?= json_encode($selectedVersion, JSON_THROW_ON_ERROR) ?>, initialTmhm);
    }

    // Theme handling
    function applyTheme(theme) {
        const normalized = theme === 'light' ? 'light' : 'dark';
        document.documentElement.dataset.theme = normalized;
        if (themeToggle) {
            themeToggle.textContent = normalized === 'dark' ? '🌙' : '☀️';
            themeToggle.setAttribute('aria-label', normalized === 'dark' ? i18n[activeLanguage].themeToLight : i18n[activeLanguage].themeToDark);
        }
    }
    applyTheme(document.documentElement.dataset.theme || 'dark');
    themeToggle?.addEventListener('click', () => {
        const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        applyTheme(next);
        setStoredValue(STORAGE_THEME_KEY, next);
    });

    function localizeType(typeKey) {
        const k = String(typeKey || '').toLowerCase();
        return i18n[activeLanguage].types[k] || typeKey;
    }

    function formatMoveName(slug) {
        return String(slug || '').replace(/[-_]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
    }

    function categoryBadgeClass(cat) {
        const k = String(cat || '').toLowerCase();
        if (k === 'physical') return 'bg-orange-500/15 text-orange-600 dark:text-orange-300 border-orange-500/30';
        if (k === 'special') return 'bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 border-indigo-500/30';
        if (k === 'status') return 'bg-slate-500/15 text-slate-600 dark:text-slate-300 border-slate-500/30';
        return 'bg-slate-500/10 text-slate-500 border-slate-500/20';
    }

    function updateUrlState() {
        const url = new URL(window.location.href);
        const searchVal = (searchInput?.value || '').trim();
        if (searchVal) url.searchParams.set('search', searchVal); else url.searchParams.delete('search');
        if (activeVersion) url.searchParams.set('version', activeVersion); else url.searchParams.delete('version');
        if (activeGen !== 'all') url.searchParams.set('gen', activeGen); else url.searchParams.delete('gen');
        if (activeType !== 'all') url.searchParams.set('type', activeType); else url.searchParams.delete('type');
        if (activeTab !== 'pokemon') url.searchParams.set('tab', activeTab); else url.searchParams.delete('tab');
        if (activeLanguage !== 'en') url.searchParams.set('language', activeLanguage); else url.searchParams.delete('language');
        window.history.replaceState(null, '', url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : ''));
    }

    // Efficient virtualized/chunked Pokémon grid rendering
    const PAGE_SIZE = 48;
    let filteredPokemon = [];
    let renderedCount = 0;

    function buildPokemonCard(entry) {
        const card = document.createElement('a');
        card.className = 'pokemon-card pk-card group relative flex flex-col items-center rounded-2xl p-3.5 shadow-sm hover:shadow-md hover:border-blue-400/70 dark:hover:border-blue-500/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500';
        card.dataset.pokemonId = String(entry.id);
        card.href = `details.php?id=${entry.id}${activeVersion ? '&version=' + encodeURIComponent(activeVersion) : ''}`;

        const num = document.createElement('span');
        num.className = 'self-end font-mono text-[11px] font-bold text-slate-400 dark:text-slate-500';
        num.textContent = '#' + String(entry.id).padStart(4, '0');

        const spriteBox = document.createElement('div');
        spriteBox.className = 'my-1 flex h-24 w-24 items-center justify-center rounded-2xl bg-slate-100/80 dark:bg-slate-800/50 transition group-hover:scale-105';

        const img = document.createElement('img');
        img.src = entry.sprite;
        img.alt = activeLanguage === 'ja' && entry.nameJa ? entry.nameJa : entry.name;
        img.className = 'h-20 w-20 object-contain drop-shadow-sm';
        img.loading = 'lazy';
        img.decoding = 'async';
        spriteBox.appendChild(img);

        const title = document.createElement('h2');
        title.className = 'pokemon-name mt-2 text-center text-sm font-bold text-slate-900 dark:text-slate-100' + (activeLanguage === 'ja' ? '' : ' capitalize');
        title.textContent = activeLanguage === 'ja' && entry.nameJa ? entry.nameJa : entry.name;

        const typesDiv = document.createElement('div');
        typesDiv.className = 'mt-2 flex flex-wrap justify-center gap-1';
        entry.types.forEach((t) => {
            const pill = document.createElement('span');
            pill.className = 'rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ' + (typeColorMap[t] || 'bg-slate-500 text-white');
            pill.textContent = localizeType(t);
            typesDiv.appendChild(pill);
        });

        card.append(num, spriteBox, title, typesDiv);
        return card;
    }

    function appendMorePokemon(targetCount = null) {
        if (!grid || renderedCount >= filteredPokemon.length) return;
        const fragment = document.createDocumentFragment();
        const limit = targetCount !== null ? Math.max(renderedCount + PAGE_SIZE, targetCount) : (renderedCount + PAGE_SIZE);
        const end = Math.min(limit, filteredPokemon.length);
        for (let i = renderedCount; i < end; i++) {
            fragment.appendChild(buildPokemonCard(filteredPokemon[i]));
        }
        grid.appendChild(fragment);
        renderedCount = end;
    }

    function filterAndRenderPokemon() {
        if (!grid) return;
        const rawTerm = (searchInput?.value || '').trim().toLowerCase();
        const numericTerm = rawTerm.replace(/^#/, '');
        const range = activeGen !== 'all' ? generationRanges[activeGen] : null;

        filteredPokemon = pokemonCatalog.filter((entry) => {
            if (range && (entry.id < range.min || entry.id > range.max)) return false;
            if (activeType !== 'all' && !entry.types.includes(activeType)) return false;
            if (rawTerm !== '') {
                const en = entry.name.toLowerCase();
                const ja = (entry.nameJa || '').toLowerCase();
                const idStr = String(entry.id);
                const padded = idStr.padStart(4, '0');
                if (!en.includes(rawTerm) && !ja.includes(rawTerm) && !(numericTerm !== '' && (idStr.includes(numericTerm) || padded.includes(numericTerm)))) {
                    return false;
                }
            }
            return true;
        });

        grid.innerHTML = '';
        renderedCount = 0;
        appendMorePokemon();

        if (pokemonEmptyMessage) {
            pokemonEmptyMessage.classList.toggle('hidden', filteredPokemon.length > 0);
        }
        if (resultCountNode) {
            resultCountNode.textContent = `${filteredPokemon.length} / ${pokemonCatalog.length} ${i18n[activeLanguage].shown}`;
        }
        const hasActiveFilter = rawTerm !== '' || activeGen !== 'all' || activeType !== 'all';
        resetFiltersBtn?.classList.toggle('hidden', !hasActiveFilter);
    }

    // TM/HM rendering & async version fetch
    function renderTmhmTable() {
        if (!tmhmGrid) return;
        const allItems = tmhmCache.get(activeVersion) || [];
        const term = (searchInput?.value || '').trim().toLowerCase();

        if (tmhmCountPill) tmhmCountPill.textContent = String(allItems.length);
        if (tmhmVersionBadge) tmhmVersionBadge.textContent = versionLabels[activeLanguage]?.[activeVersion] || activeVersion;

        if (allItems.length === 0) {
            tmhmTableContainer?.classList.add('hidden');
            tmhmFilterEmptyMessage?.classList.add('hidden');
            tmhmEmptyMessage?.classList.remove('hidden');
            if (tmhmVisibleCount) tmhmVisibleCount.textContent = `0 ${i18n[activeLanguage].shown}`;
            return;
        }

        tmhmEmptyMessage?.classList.add('hidden');

        const filtered = allItems.filter((item) => {
            const machineType = String(item.type || '').toLowerCase();
            if (activeTmhmType !== 'all' && machineType !== activeTmhmType) return false;
            if (activeType !== 'all' && String(item.move_type || '').toLowerCase() !== activeType) return false;
            if (activeTab === 'tmhm' && term !== '') {
                const moveLabel = formatMoveName(item.name).toLowerCase();
                const machine = String(item.machine || '').toLowerCase();
                const moveTypeEn = String(item.move_type || '').toLowerCase();
                const moveTypeLoc = localizeType(moveTypeEn).toLowerCase();
                if (!moveLabel.includes(term) && !machine.includes(term) && !String(item.number).includes(term) && !moveTypeEn.includes(term) && !moveTypeLoc.includes(term)) {
                    return false;
                }
            }
            return true;
        });

        tmhmGrid.innerHTML = '';
        if (filtered.length === 0) {
            tmhmTableContainer?.classList.add('hidden');
            tmhmFilterEmptyMessage?.classList.remove('hidden');
            if (tmhmVisibleCount) tmhmVisibleCount.textContent = `0 / ${allItems.length} ${i18n[activeLanguage].shown}`;
            return;
        }

        tmhmFilterEmptyMessage?.classList.add('hidden');
        tmhmTableContainer?.classList.remove('hidden');
        if (tmhmVisibleCount) tmhmVisibleCount.textContent = `${filtered.length} / ${allItems.length} ${i18n[activeLanguage].shown}`;

        const fragment = document.createDocumentFragment();
        filtered.forEach((entry) => {
            const tr = document.createElement('tr');
            tr.className = 'tmhm-row hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition';

            const tdMachine = document.createElement('td');
            tdMachine.className = 'px-4 py-2.5 font-mono text-xs font-bold';
            const badge = document.createElement('span');
            badge.className = 'inline-flex rounded-md px-2 py-0.5 ' + (entry.type === 'HM'
                ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                : 'bg-blue-500/15 text-blue-700 dark:text-blue-300');
            badge.textContent = entry.machine;
            tdMachine.appendChild(badge);

            const tdName = document.createElement('td');
            tdName.className = 'px-4 py-2.5 font-semibold capitalize text-slate-900 dark:text-slate-100';
            tdName.textContent = formatMoveName(entry.name);

            const tdType = document.createElement('td');
            tdType.className = 'px-4 py-2.5';
            const typeKey = String(entry.move_type || '').toLowerCase();
            const typePill = document.createElement('span');
            typePill.className = 'inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide ' + (typeColorMap[typeKey] || 'bg-slate-500 text-white');
            typePill.textContent = localizeType(typeKey);
            tdType.appendChild(typePill);

            const tdCat = document.createElement('td');
            tdCat.className = 'px-4 py-2.5';
            const catKey = String(entry.category || 'unknown').toLowerCase();
            const catPill = document.createElement('span');
            catPill.className = 'inline-flex rounded-md border px-2 py-0.5 text-[11px] font-semibold ' + categoryBadgeClass(catKey);
            catPill.textContent = i18n[activeLanguage].categories[catKey] || entry.category;
            tdCat.appendChild(catPill);

            const tdPower = document.createElement('td');
            tdPower.className = 'px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300';
            tdPower.textContent = entry.power === null || entry.power === undefined ? '—' : String(entry.power);

            const tdAcc = document.createElement('td');
            tdAcc.className = 'px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300';
            tdAcc.textContent = entry.accuracy === null || entry.accuracy === undefined ? '—' : `${entry.accuracy}%`;

            const tdPp = document.createElement('td');
            tdPp.className = 'px-4 py-2.5 text-right font-mono text-xs text-slate-700 dark:text-slate-300';
            tdPp.textContent = entry.pp === null || entry.pp === undefined ? '—' : `${entry.pp} / ${entry.max_pp ?? entry.pp}`;

            const tdContact = document.createElement('td');
            tdContact.className = 'px-4 py-2.5 text-center text-xs text-slate-600 dark:text-slate-400';
            tdContact.textContent = entry.makes_contact === null || entry.makes_contact === undefined
                ? '—'
                : (entry.makes_contact ? i18n[activeLanguage].yes : i18n[activeLanguage].no);

            tr.append(tdMachine, tdName, tdType, tdCat, tdPower, tdAcc, tdPp, tdContact);
            fragment.appendChild(tr);
        });
        tmhmGrid.appendChild(fragment);
    }

    async function selectVersion(nextVersion) {
        if (!nextVersion || !availableVersions.includes(nextVersion)) return;
        activeVersion = nextVersion;
        if (versionInput) versionInput.value = activeVersion;
        if (versionSelect) versionSelect.value = activeVersion;
        setStoredValue(STORAGE_VERSION_KEY, activeVersion);

        versionButtons.forEach((btn) => {
            const active = btn.dataset.versionOption === activeVersion;
            btn.classList.toggle('ring-2', active);
            btn.classList.toggle('ring-offset-2', active);
            btn.classList.toggle('ring-blue-500', active);
            btn.classList.toggle('dark:ring-offset-slate-900', active);
            btn.classList.toggle('scale-[1.02]', active);
            btn.classList.toggle('opacity-80', !active);
        });

        // Update hrefs of currently rendered Pokémon cards without parsing URL objects.
        if (grid) {
            const encodedVersion = encodeURIComponent(activeVersion);
            grid.querySelectorAll('.pokemon-card').forEach((card) => {
                card.href = `details.php?id=${card.dataset.pokemonId}&version=${encodedVersion}`;
            });
        }

        updateUrlState();

        if (!tmhmCache.has(activeVersion)) {
            if (activeTab === 'tmhm') {
                tmhmTableContainer?.classList.add('hidden');
                tmhmEmptyMessage?.classList.add('hidden');
                tmhmFilterEmptyMessage?.classList.add('hidden');
                tmhmLoadingBanner?.classList.remove('hidden');
            }
            try {
                const res = await fetch(`api.php?action=tmhm&version=${encodeURIComponent(activeVersion)}`);
                const payload = await res.json();
                if (payload && payload.ok && Array.isArray(payload.items)) {
                    tmhmCache.set(activeVersion, payload.items);
                } else {
                    tmhmCache.set(activeVersion, []);
                }
            } catch (e) {
                tmhmCache.set(activeVersion, []);
            } finally {
                tmhmLoadingBanner?.classList.add('hidden');
            }
        }
        renderTmhmTable();
    }

    function syncTabUI() {
        tabButtons.forEach((btn) => {
            const isActive = btn.dataset.tab === activeTab;
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
            btn.classList.toggle('bg-blue-600', isActive);
            btn.classList.toggle('text-white', isActive);
            btn.classList.toggle('shadow-sm', isActive);
            btn.classList.toggle('text-slate-600', !isActive);
            btn.classList.toggle('dark:text-slate-300', !isActive);
        });
        pokemonPanel?.classList.toggle('hidden', activeTab !== 'pokemon');
        tmhmPanel?.classList.toggle('hidden', activeTab !== 'tmhm');
        genFiltersRow?.classList.toggle('hidden', activeTab !== 'pokemon');
        if (searchInput) {
            searchInput.placeholder = activeTab === 'tmhm'
                ? i18n[activeLanguage].searchTmhm
                : i18n[activeLanguage].searchPokemon;
        }
    }

    function syncGenUI() {
        genButtons.forEach((btn) => {
            const isActive = btn.dataset.genLabel === activeGen;
            btn.classList.toggle('bg-blue-600', isActive);
            btn.classList.toggle('text-white', isActive);
            btn.classList.toggle('shadow-sm', isActive);
            btn.classList.toggle('bg-slate-100', !isActive);
            btn.classList.toggle('dark:bg-slate-800/80', !isActive);
            btn.classList.toggle('text-slate-700', !isActive);
            btn.classList.toggle('dark:text-slate-300', !isActive);
        });
    }

    // Event bindings
    tabButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const next = btn.dataset.tab || 'pokemon';
            if (next === activeTab) return;
            activeTab = next;
            if (searchInput) {
                searchInput.value = '';
                clearSearchBtn?.classList.add('hidden');
            }
            setStoredValue(STORAGE_TAB_KEY, activeTab);
            syncTabUI();
            if (activeTab === 'pokemon') filterAndRenderPokemon(); else renderTmhmTable();
            updateUrlState();
        });
    });

    genButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeGen = btn.dataset.genLabel || 'all';
            setStoredValue(STORAGE_GEN_KEY, activeGen);
            syncGenUI();
            filterAndRenderPokemon();
            updateUrlState();
        });
    });

    typeFilterSelect?.addEventListener('change', () => {
        activeType = typeFilterSelect.value || 'all';
        if (activeTab === 'pokemon') filterAndRenderPokemon(); else renderTmhmTable();
        updateUrlState();
    });

    let searchDebounce = null;
    searchInput?.addEventListener('input', () => {
        clearSearchBtn?.classList.toggle('hidden', searchInput.value === '');
        window.clearTimeout(searchDebounce);
        searchDebounce = window.setTimeout(() => {
            if (activeTab === 'pokemon') filterAndRenderPokemon(); else renderTmhmTable();
            updateUrlState();
        }, 60);
    });

    clearSearchBtn?.addEventListener('click', () => {
        if (!searchInput) return;
        searchInput.value = '';
        clearSearchBtn.classList.add('hidden');
        searchInput.focus();
        if (activeTab === 'pokemon') filterAndRenderPokemon(); else renderTmhmTable();
        updateUrlState();
    });

    resetFiltersBtn?.addEventListener('click', () => {
        if (searchInput) {
            searchInput.value = '';
            clearSearchBtn?.classList.add('hidden');
        }
        activeGen = 'all';
        activeType = 'all';
        if (typeFilterSelect) typeFilterSelect.value = 'all';
        setStoredValue(STORAGE_GEN_KEY, 'all');
        syncGenUI();
        filterAndRenderPokemon();
        updateUrlState();
    });

    versionSelect?.addEventListener('change', () => {
        selectVersion(versionSelect.value);
    });

    versionButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            selectVersion(btn.dataset.versionOption || '');
        });
    });

    tmhmTypeSwitcher?.querySelectorAll('button[data-tmhm-type]').forEach((btn) => {
        btn.addEventListener('click', () => {
            activeTmhmType = btn.dataset.tmhmType || 'all';
            tmhmTypeSwitcher.querySelectorAll('button[data-tmhm-type]').forEach((item) => {
                const isActive = item.dataset.tmhmType === activeTmhmType;
                item.classList.toggle('bg-blue-600', isActive);
                item.classList.toggle('text-white', isActive);
                item.classList.toggle('shadow-sm', isActive);
                item.classList.toggle('bg-slate-100', !isActive);
                item.classList.toggle('dark:bg-slate-800', !isActive);
                item.classList.toggle('text-slate-700', !isActive);
                item.classList.toggle('dark:text-slate-300', !isActive);
            });
            renderTmhmTable();
        });
    });

    languageSelector?.addEventListener('change', () => {
        const nextLang = languageSelector.value === 'ja' ? 'ja' : 'en';
        setStoredValue(STORAGE_LANGUAGE_KEY, nextLang);
        const url = new URL(window.location.href);
        if (nextLang !== 'en') url.searchParams.set('language', nextLang); else url.searchParams.delete('language');
        window.location.href = url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : '');
    });

    form?.addEventListener('submit', (e) => e.preventDefault());

    // Keyboard shortcuts: "/" focuses search, "Escape" clears search when focused.
    document.addEventListener('keydown', (e) => {
        if (e.key === '/' && document.activeElement !== searchInput && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName || '')) {
            e.preventDefault();
            searchInput?.focus();
        } else if (e.key === 'Escape' && document.activeElement === searchInput && searchInput.value !== '') {
            searchInput.value = '';
            clearSearchBtn?.classList.add('hidden');
            if (activeTab === 'pokemon') filterAndRenderPokemon(); else renderTmhmTable();
            updateUrlState();
        }
    });

    // Infinite scroll for Pokémon grid via IntersectionObserver.
    if (sentinel && 'IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                appendMorePokemon();
            }
        }, { rootMargin: '400px 0px' });
        observer.observe(sentinel);
    }

    // Back-to-top button
    window.addEventListener('scroll', () => {
        backToTopBtn?.classList.toggle('hidden', window.scrollY < 450);
    }, { passive: true });
    backToTopBtn?.addEventListener('click', () => {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    // Save list position & mark history depth before navigating into details.php for instant Back navigation.
    grid?.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const card = e.target?.closest?.('.pokemon-card');
        if (!card) return;
        try {
            sessionStorage.setItem('pkdex:pendingDepth', '1');
            sessionStorage.setItem('pkdex:indexOriginHref', window.location.href);
            sessionStorage.setItem('pkdex:indexLanguage', activeLanguage);
            sessionStorage.setItem('pkdex:indexScrollY', String(window.scrollY));
            sessionStorage.setItem('pkdex:indexRenderedCount', String(renderedCount));
        } catch (err) {}
    });

    // When restored from browser history/bfcache (Back button / Back to Pokédex), sync version/theme & dropdown state.
    window.addEventListener('pageshow', (e) => {
        try { sessionStorage.removeItem('pkdex:pendingDepth'); } catch (err) {}
        if (versionSelect && versionSelect.value !== activeVersion) {
            versionSelect.value = activeVersion;
        }
        if (!e.persisted) return;
        const latestTheme = getStoredValue(STORAGE_THEME_KEY);
        if (latestTheme && latestTheme !== document.documentElement.dataset.theme) {
            applyTheme(latestTheme);
        }
        const latestVersion = getStoredValue(STORAGE_VERSION_KEY);
        if (latestVersion && availableVersions.includes(latestVersion) && latestVersion !== activeVersion) {
            selectVersion(latestVersion);
        }
    });

    // Initial sync (in case localStorage restored a version/gen/tab different from default)
    syncTabUI();
    syncGenUI();
    filterAndRenderPokemon();
    if (activeVersion !== <?= json_encode($selectedVersion, JSON_THROW_ON_ERROR) ?>) {
        selectVersion(activeVersion);
    } else {
        renderTmhmTable();
    }

    // Fallback scroll, pagination & version sync when returning from details without bfcache.
    try {
        if (sessionStorage.getItem('pkdex:restoreScroll') === '1') {
            sessionStorage.removeItem('pkdex:restoreScroll');
            const latestVersion = getStoredValue(STORAGE_VERSION_KEY);
            if (latestVersion && availableVersions.includes(latestVersion) && latestVersion !== activeVersion) {
                selectVersion(latestVersion);
            }
            const savedCount = Number(sessionStorage.getItem('pkdex:indexRenderedCount') || '0');
            const savedScrollY = Number(sessionStorage.getItem('pkdex:indexScrollY') || '0');
            if (savedCount > renderedCount) {
                appendMorePokemon(savedCount);
            }
            if (savedScrollY > 0) {
                window.requestAnimationFrame(() => window.scrollTo(0, savedScrollY));
            }
        }
    } catch (err) {}
})();
</script>
</body>
</html>
