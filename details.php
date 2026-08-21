<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$repository = new PokemonRepository((new Database($config['db']))->pdo());
$pokemon = $id > 0 ? $repository->getPokemonDetails($id) : null;

$formatLabel = static fn (string $value): string => pkdexFormatGameVersionLabel($value);
$formatPercentage = static function ($value): string {
    if (!is_numeric($value)) {
        return 'Unknown';
    }

    return number_format((float) $value, 2) . '%';
};
$hiddenMachineMoves = [
    'cut',
    'fly',
    'surf',
    'strength',
    'flash',
    'whirlpool',
    'waterfall',
    'rock-smash',
    'dive',
    'defog',
    'rock-climb',
];
$formatMachineType = static function (string $moveName) use ($hiddenMachineMoves): string {
    return in_array(strtolower($moveName), $hiddenMachineMoves, true) ? 'HM' : 'TM';
};
$selectedVersion = isset($_GET['version'])
    ? trim((string) $_GET['version'])
    : (isset($_COOKIE['pkdex_version']) ? trim((string) $_COOKIE['pkdex_version']) : '');
$selectedMethod = isset($_GET['method']) ? trim((string) $_GET['method']) : 'level-up';
$availableMethods = ['level-up', 'machine'];
$allowedVersions = pkdexGameVersions();
$machineMethodAliases = ['machine', 'machine-tm', 'machine-hm', 'tm', 'hm'];

if (in_array($selectedMethod, $machineMethodAliases, true)) {
    $selectedMethod = 'machine';
}

if (!in_array($selectedMethod, $availableMethods, true)) {
    $selectedMethod = 'level-up';
}

$versionGroups = [];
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
    setcookie('pkdex_version', $selectedVersion, [
        'expires' => time() + 31536000,
        'path' => '/',
        'samesite' => 'Lax',
        'httponly' => false,
    ]);
}

$currentMoves = [];
$movesByMethod = [];
if ($selectedVersion !== '' && isset($pokemon['moves'][$selectedVersion])) {
    $movesByMethod = [
        'level-up' => [],
        'machine' => [],
    ];

    foreach ($pokemon['moves'][$selectedVersion] as $move) {
        $method = strtolower((string) $move['method']);

        if ($method === 'machine' || $method === 'machine-tm' || $method === 'machine-hm' || $method === 'tm' || $method === 'hm') {
            $method = 'machine';
        }

        if ($method !== 'level-up' && $method !== 'machine') {
            continue;
        }

        $movesByMethod[$method][] = $move;
    }

    usort(
        $movesByMethod['machine'],
        static function (array $a, array $b) use ($hiddenMachineMoves): int {
            $typeRankA = in_array(strtolower((string) $a['name']), $hiddenMachineMoves, true) ? 0 : 1;
            $typeRankB = in_array(strtolower((string) $b['name']), $hiddenMachineMoves, true) ? 0 : 1;

            if ($typeRankA !== $typeRankB) {
                return $typeRankA <=> $typeRankB;
            }

            return (string) $a['name'] <=> (string) $b['name'];
        }
    );

    $currentMoves = $movesByMethod[$selectedMethod] ?? [];
}

$currentLocations = [];
$hideLocationsForVersions = [
    'legends-za',
    'legends-z-a',
    'pokemon-legends-za',
    'pokemon-legends-z-a',
];
$shouldHideLocations = in_array(strtolower($selectedVersion), $hideLocationsForVersions, true);

if ($selectedVersion !== '' && isset($pokemon['locations'][$selectedVersion])) {
    foreach ($pokemon['locations'][$selectedVersion] as $location) {
        $locationName = (string) ($location['name'] ?? '');
        $locationParts = array_filter(
            array_map('trim', explode(',', $locationName)),
            static fn (string $part): bool => $part !== ''
        );

        if ($locationParts === []) {
            continue;
        }

        foreach ($locationParts as $locationPart) {
            $currentLocations[] = [
                'name' => $locationPart,
                'max_chance' => $location['max_chance'] ?? null,
            ];
        }
    }
}

if ($movesByMethod === []) {
    $movesByMethod = [
        'level-up' => [],
        'machine' => [],
    ];
}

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

$allTypes = array_keys($typeChart);
$effectiveness = [];
if ($pokemon !== null) {
    foreach ($allTypes as $attackingType) {
        $multiplier = 1.0;
        foreach ($pokemon['types'] as $defendingType) {
            $defendingKey = strtolower((string) $defendingType);
            $multiplier *= $typeChart[$attackingType][$defendingKey] ?? 1.0;
        }
        if ($multiplier !== 1.0) {
            $effectiveness[$attackingType] = $multiplier;
        }
    }
}

$weaknesses = array_filter($effectiveness, static fn (float $value): bool => $value > 1.0);
$resistances = array_filter($effectiveness, static fn (float $value): bool => $value < 1.0 && $value > 0.0);

$statLabels = [
    'hp' => 'HP',
    'attack' => 'Atk',
    'defense' => 'Def',
    'special-attack' => 'S.Atk',
    'special-defense' => 'S.Def',
    'speed' => 'Spd',
];

$statColors = [
    'speed' => 'bg-amber-500',
];

$typeColors = [
    'fire' => 'bg-orange-400',
    'water' => 'bg-blue-400',
    'ground' => 'bg-yellow-600',
    'rock' => 'bg-yellow-700',
    'grass' => 'bg-green-500',
    'bug' => 'bg-lime-500',
    'fairy' => 'bg-pink-400',
    'ice' => 'bg-cyan-300',
    'steel' => 'bg-slate-300 !text-black',
    'electric' => 'bg-yellow-400 !text-black',
    'fighting' => 'bg-red-500',
    'poison' => 'bg-purple-500',
    'flying' => 'bg-indigo-400',
    'psychic' => 'bg-fuchsia-400',
    'ghost' => 'bg-violet-500',
    'dragon' => 'bg-indigo-600',
    'dark' => 'bg-neutral-600',
    'normal' => 'bg-zinc-400 !text-black',
];

$artworkBaseUrl = 'https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/other/official-artwork/';
$officialArtworkUrl = $artworkBaseUrl . ($pokemon !== null ? (int) $pokemon['pokemon_id'] : 0) . '.png';
$officialArtworkShinyUrl = $artworkBaseUrl . 'shiny/' . ($pokemon !== null ? (int) $pokemon['pokemon_id'] : 0) . '.png';


$evolutionStages = [];
$evolutionRoot = null;
if ($pokemon !== null && $pokemon['evolution_chain'] !== []) {
    foreach ($pokemon['evolution_chain'] as $stage) {
        $depth = (int) ($stage['stage_depth'] ?? 0);
        $toPokemonId = (int) ($stage['to_pokemon_id'] ?? 0);
        if ($toPokemonId <= 0) {
            continue;
        }

        if (!isset($evolutionStages[$depth])) {
            $evolutionStages[$depth] = [];
        }

        $evolutionStages[$depth][$toPokemonId] = [
            'to_pokemon_id' => $toPokemonId,
            'name' => (string) ($stage['name'] ?? ''),
            'sprite_url' => (string) ($stage['sprite_url'] ?? ''),
            'evolution_method' => $stage['evolution_method'] ?? null,
            'min_level' => $stage['min_level'] ?? null,
        ];

        if ($depth === 0 && $evolutionRoot === null) {
            $evolutionRoot = $toPokemonId;
        }
    }

    ksort($evolutionStages);
}

?>
<!DOCTYPE html>
<html lang="en">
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
    <link rel="shortcut icon" href="favicon.svg">
    <title>Pokémon details</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        (function(){
            try {
                var theme = localStorage.getItem('pkdex:theme') || 'dark';
                document.documentElement.dataset.theme = theme;
            } catch (e) {
                document.documentElement.dataset.theme = 'dark';
            }
        })();
    </script>
    <style>
        .page-loading-overlay {
            position: fixed;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(59, 130, 246, 0.16);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            z-index: 50;
            transition: opacity 180ms ease;
        }

        .page-loading-overlay.hidden {
            opacity: 0;
            pointer-events: none;
        }

        .loading-spinner {
            width: 3rem;
            height: 3rem;
            border-radius: 9999px;
            border: 4px solid rgba(255, 255, 255, 0.45);
            border-top-color: rgba(37, 99, 235, 1);
            animation: spin 0.8s linear infinite;
            box-shadow: 0 8px 25px rgba(37, 99, 235, 0.35);
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        :root[data-theme="dark"] { color-scheme: dark; }
        :root[data-theme="light"] { color-scheme: light; }
        body { transition: background-color 160ms ease, color 160ms ease; }
        :root[data-theme="dark"] body { background: #020617 !important; color: #e2e8f0 !important; }
        :root[data-theme="dark"] .bg-white, :root[data-theme="dark"] .bg-zinc-100, :root[data-theme="dark"] .bg-zinc-200, :root[data-theme="dark"] .bg-slate-50, :root[data-theme="dark"] .bg-slate-100 { background-color: #0f172a !important; }
        :root[data-theme="dark"] .border-slate-200, :root[data-theme="dark"] .border-slate-300 { border-color: #334155 !important; }
        :root[data-theme="dark"] .text-slate-900, :root[data-theme="dark"] .text-slate-800, :root[data-theme="dark"] .text-slate-700, :root[data-theme="dark"] .text-slate-600, :root[data-theme="dark"] .text-slate-500 { color: #cbd5e1 !important; }
        :root[data-theme="dark"] .bg-slate-200, :root[data-theme="dark"] .bg-zinc-300 { background-color: #1e293b !important; }
        :root[data-theme="dark"] .hover\:bg-slate-200:hover, :root[data-theme="dark"] .hover\:bg-zinc-400:hover { background-color: #334155 !important; }
        :root[data-theme="dark"] .bg-amber-50 { background-color: #451a03 !important; }
        :root[data-theme="dark"] .text-amber-900 { color: #fde68a !important; }
        :root[data-theme="dark"] .bg-blue-200 { background-color: #1d4ed8 !important; }
        :root[data-theme="dark"] .text-blue-800 { color: #dbeafe !important; }
        .theme-toggle { width: 2.5rem; height: 2.5rem; border-radius: 9999px; border: 1px solid #94a3b8; display:flex; align-items:center; justify-content:center; background:#ffffff; color:#0f172a; }
        :root[data-theme="dark"] .theme-toggle { background:#1e293b; color:#f8fafc; border-color:#475569; }
    </style>
</head>
<body class="min-h-screen bg-zinc-200 text-slate-800">
<div id="page-loading-overlay" class="page-loading-overlay hidden" aria-hidden="true">
    <div class="loading-spinner" role="status" aria-label="Loading"></div>
</div>
<main class="mx-auto max-w-7xl p-4 sm:p-6">
    <div class="mb-4 flex justify-end">
        <button id="theme-toggle" type="button" class="theme-toggle" aria-label="Alternar tema">🌙</button>
    </div>
    <?php if ($pokemon === null): ?>
        <section class="mt-4 rounded-xl border border-red-300 bg-red-50 p-4 text-red-900">
            Pokémon not found in database.
        </section>
    <?php else: ?>
        <header class="text-center">
            <h1 class="text-2xl font-extrabold tracking-tight capitalize sm:text-3xl md:text-5xl"><?= htmlspecialchars((string) $pokemon['name']) ?> <span class="text-blue-600">#<?= (int) $pokemon['pokemon_id'] ?></span></h1>
            <div class="mt-6">
                <a id="back-to-main-list" href="index.php?version=<?= urlencode($selectedVersion) ?>" class="inline-flex w-full items-center justify-center rounded-xl bg-blue-600 px-6 py-3 text-base font-bold text-white shadow sm:w-auto sm:px-8 sm:text-lg">← Back to Main List</a>
            </div>
            <div class="mt-5 flex flex-wrap justify-center gap-3 text-sm font-semibold sm:text-base md:text-xl">
                <?php if ($pokemon['neighbors']['previous'] !== null): ?>
                    <a href="details.php?id=<?= (int) $pokemon['neighbors']['previous']['pokemon_id'] ?>&version=<?= urlencode($selectedVersion) ?>" class="rounded-xl bg-zinc-300 px-5 py-2 hover:bg-zinc-400">← <?= htmlspecialchars($formatLabel((string) $pokemon['neighbors']['previous']['name'])) ?> #<?= (int) $pokemon['neighbors']['previous']['pokemon_id'] ?></a>
                <?php endif; ?>
                <?php if ($pokemon['neighbors']['next'] !== null): ?>
                    <a href="details.php?id=<?= (int) $pokemon['neighbors']['next']['pokemon_id'] ?>&version=<?= urlencode($selectedVersion) ?>" class="rounded-xl bg-zinc-300 px-5 py-2 hover:bg-zinc-400">#<?= (int) $pokemon['neighbors']['next']['pokemon_id'] ?> <?= htmlspecialchars($formatLabel((string) $pokemon['neighbors']['next']['name'])) ?> →</a>
                <?php endif; ?>
            </div>
        </header>

        <section class="mt-8 grid gap-4 sm:gap-6 xl:grid-cols-3">
            <article class="rounded-3xl bg-zinc-100 p-5 sm:p-8">
                <h2 class="text-center text-2xl font-bold">📋 Basic Info</h2>
                <div class="mt-6 grid grid-cols-2 text-center">
                    <p class="text-xl font-semibold">Normal</p>
                    <p class="text-xl font-semibold">Shiny</p>
                </div>
                <div class="mt-4 grid grid-cols-2 items-center gap-2">
                    <img src="<?= htmlspecialchars($officialArtworkUrl) ?>" alt="normal sprite" class="mx-auto h-40 w-40 object-contain md:h-52 md:w-52" loading="lazy">
                    <img src="<?= htmlspecialchars($officialArtworkShinyUrl) ?>" alt="shiny sprite" class="mx-auto h-40 w-40 object-contain md:h-52 md:w-52" loading="lazy">
                </div>
                <h3 class="mt-6 text-center text-2xl font-bold capitalize"><?= htmlspecialchars((string) $pokemon['name']) ?></h3>
                <p class="mt-2 text-center text-base sm:text-lg">Japanese name: <?= htmlspecialchars((string) ($pokemon['name_japanese'] ?: 'Unknown')) ?></p>
                <p class="mt-3 text-center text-base sm:text-xl">Height: <?= number_format(((int) $pokemon['height']) / 10, 2) ?> m | Weight: <?= number_format(((int) $pokemon['weight']) / 10, 2) ?> kg</p>
                <p class="mt-2 text-center text-base sm:text-lg">Gender: ♂ <?= htmlspecialchars($formatPercentage($pokemon['male_percentage'] ?? null)) ?> | ♀ <?= htmlspecialchars($formatPercentage($pokemon['female_percentage'] ?? null)) ?></p>
                <p class="mt-1 text-center text-base sm:text-lg">🥚 Egg Group: <?= htmlspecialchars((string) ($pokemon['egg_groups'] ?: 'Unknown')) ?></p>
                <div class="mt-5 flex flex-wrap justify-center gap-2">
                    <?php foreach ($pokemon['types'] as $type): ?>
                        <?php $typeKey = strtolower((string) $type); ?>
                        <span class="rounded-full px-4 py-1.5 text-lg font-bold text-white <?= $typeColors[$typeKey] ?? 'bg-slate-500' ?>"><?= htmlspecialchars($formatLabel((string) $type)) ?></span>
                    <?php endforeach; ?>
                </div>
            </article>

            <article class="rounded-3xl bg-zinc-100 p-5 sm:p-8">
                <h2 class="text-center text-2xl font-bold">📊 Stats</h2>
                <ul class="mt-6 space-y-3">
                    <?php foreach ($pokemon['stats'] as $stat): ?>
                        <?php
                        $statName = (string) $stat['name'];
                        $value = (int) $stat['value'];
                        $barWidth = min(100, (int) round(($value / 150) * 100));
                        $barColor = $statColors[$statName] ?? 'bg-red-500';
                        ?>
                        <li class="grid grid-cols-[64px_1fr_34px] items-center gap-2 text-base font-semibold sm:gap-3 sm:text-lg md:grid-cols-[90px_1fr_50px] md:text-2xl">
                            <span><?= htmlspecialchars($statLabels[$statName] ?? $formatLabel($statName)) ?>:</span>
                            <div class="h-6 rounded-full bg-slate-300 md:h-7">
                                <div class="h-6 rounded-full <?= $barColor ?> md:h-7" style="width: <?= $barWidth ?>%"></div>
                            </div>
                            <span><?= $value ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <h3 class="mt-8 text-center text-2xl font-bold">Type Effectiveness</h3>
                <div class="mt-6">
                    <p class="text-xl font-bold">Weaknesses:</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <?php foreach ($weaknesses as $type => $multiplier): ?>
                            <span class="rounded-full px-3 py-1 text-lg font-bold text-white <?= $typeColors[$type] ?? 'bg-slate-500' ?>"><?= htmlspecialchars($formatLabel((string) $type)) ?> (<?= rtrim(rtrim(number_format($multiplier, 2), '0'), '.') ?>x)</span>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="mt-5">
                    <p class="text-xl font-bold">Resistances:</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <?php foreach ($resistances as $type => $multiplier): ?>
                            <span class="rounded-full px-3 py-1 text-lg font-bold text-white <?= $typeColors[$type] ?? 'bg-slate-500' ?>"><?= htmlspecialchars($formatLabel((string) $type)) ?> (<?= rtrim(rtrim(number_format($multiplier, 2), '0'), '.') ?>x)</span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </article>

            <article class="rounded-3xl bg-zinc-100 p-5 sm:p-8">
                <h2 class="text-center text-2xl font-bold">🌱 Evolution Tree</h2>
                <?php if ($pokemon['evolution_chain'] === []): ?>
                    <p class="mt-6 text-center text-xl text-slate-600">No evolution chain in database yet. Run <code>php update_database.php</code> to sync species and evolution data.</p>
                <?php else: ?>
                    <div class="mt-6 text-center">
                        <div class="mx-auto w-full max-w-xs md:max-w-sm">
                        <?php if ($evolutionRoot !== null && isset($evolutionStages[0][$evolutionRoot])): ?>
                            <?php $root = $evolutionStages[0][$evolutionRoot]; ?>
                            <div class="mx-auto mb-4 w-fit text-center">
                                <a href="details.php?id=<?= (int) $root['to_pokemon_id'] ?>&version=<?= urlencode($selectedVersion) ?>" class="inline-block transition hover:scale-105" title="View <?= htmlspecialchars($formatLabel((string) $root['name'])) ?> details">
                                    <img src="<?= htmlspecialchars((string) $root['sprite_url']) ?>" alt="<?= htmlspecialchars((string) $root['name']) ?>" class="mx-auto h-20 w-20 md:h-24 md:w-24">
                                    <p class="text-lg capitalize md:text-2xl <?= (int) $root['to_pokemon_id'] === (int) $pokemon['pokemon_id'] ? 'font-bold text-emerald-600' : 'font-medium text-slate-700 hover:text-blue-600' ?>"><?= htmlspecialchars((string) $root['name']) ?></p>
                                </a>
                            </div>
                        <?php endif; ?>

                        <?php foreach ($evolutionStages as $depth => $stageGroup): ?>
                            <?php if ((int) $depth === 0): ?>
                                <?php continue; ?>
                            <?php endif; ?>

                            <?php $isSingleEvolution = count($stageGroup) === 1; ?>
                            <p class="mb-3 text-3xl text-slate-400">↓</p>
                            <div class="mb-4 <?= $isSingleEvolution ? 'flex justify-center' : 'grid grid-cols-1 gap-4 sm:grid-cols-2' ?>">
                                <?php foreach ($stageGroup as $stage): ?>
                                    <?php
                                    $method = trim((string) ($stage['evolution_method'] ?? ''));
                                    if ($method === '' && $stage['min_level'] !== null) {
                                        $method = 'Level ' . (int) $stage['min_level'];
                                    }
                                    ?>
                                    <div class="text-center <?= $isSingleEvolution ? 'w-full max-w-[10rem]' : '' ?>">
                                        <a href="details.php?id=<?= (int) $stage['to_pokemon_id'] ?>&version=<?= urlencode($selectedVersion) ?>" class="inline-block transition hover:scale-105" title="View <?= htmlspecialchars($formatLabel((string) $stage['name'])) ?> details">
                                            <img src="<?= htmlspecialchars((string) $stage['sprite_url']) ?>" alt="<?= htmlspecialchars((string) $stage['name']) ?>" class="mx-auto h-16 w-16 md:h-20 md:w-20">
                                            <p class="text-base capitalize md:text-xl <?= (int) $stage['to_pokemon_id'] === (int) $pokemon['pokemon_id'] ? 'font-bold text-emerald-600' : 'font-medium text-slate-700 hover:text-blue-600' ?>"><?= htmlspecialchars((string) $stage['name']) ?></p>
                                        </a>
                                        <?php if ($method !== ''): ?>
                                            <p class="mt-1 text-sm text-slate-500"><?= htmlspecialchars($method) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </article>
        </section>
        <section class="mt-6 grid gap-4 sm:gap-6 lg:grid-cols-3 lg:items-start">
            <article class="rounded-3xl bg-zinc-100 p-5 lg:col-span-2">
                <h2 class="mb-2 text-2xl font-extrabold">⚔️ Moves</h2>
                <form method="get" class="mt-3">
                    <input type="hidden" name="id" value="<?= (int) $pokemon['pokemon_id'] ?>">
                    <input type="hidden" name="method" value="<?= htmlspecialchars($selectedMethod) ?>">
                    <div class="flex flex-col gap-3 md:flex-row md:items-end">
                        <div class="w-full md:max-w-sm">
                            <label class="text-sm font-semibold text-slate-700">🎮 Select Version:</label>
                            <select id="version" name="version" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                                <?php foreach ($versionGroups as $version): ?>
                                    <option value="<?= htmlspecialchars($version) ?>" <?= $version === $selectedVersion ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($formatLabel((string) $version)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="flex flex-wrap items-center justify-center gap-2 md:ml-auto" id="move-method-switcher">
                            <button type="button" data-method="level-up" class="rounded px-3 py-1 font-semibold transition <?= $selectedMethod === 'level-up' ? 'bg-slate-100 text-slate-900 shadow-sm' : 'text-slate-600 hover:bg-slate-200' ?>">Level Up</button>
                            <button type="button" data-method="machine" class="rounded px-3 py-1 font-semibold transition <?= $selectedMethod === 'machine' ? 'bg-slate-100 text-slate-900 shadow-sm' : 'text-slate-600 hover:bg-slate-200' ?>">TM/HM</button>
                        </div>
                    </div>
                </form>

                <div class="mt-4 overflow-hidden rounded-2xl border border-slate-200">
                    <table class="w-full table-fixed text-[11px] sm:text-xs">
                        <thead>
                        <tr class="bg-slate-100 text-left text-[10px] uppercase tracking-wide text-slate-700 sm:text-xs">
                            <th class="w-[19%] px-2 py-1.5">Move name</th>
                            <th class="w-[12%] px-2 py-1.5">Type</th>
                            <th class="w-[14%] px-2 py-1.5" id="moves-secondary-header"><?= $selectedMethod === 'level-up' ? 'Learned at' : 'Machine' ?></th>
                            <th class="w-[13%] px-2 py-1.5">Category</th>
                            <th class="w-[10%] px-2 py-1.5">Power</th>
                            <th class="w-[11%] px-2 py-1.5">Accuracy</th>
                            <th class="w-[11%] px-2 py-1.5">PP (max)</th>
                            <th class="w-[10%] px-2 py-1.5">Contact</th>
                        </tr>
                        </thead>
                        <tbody id="moves-table-body">
                        <?php if ($currentMoves === []): ?>
                            <tr>
                                <td colspan="8" class="px-2 py-2 text-slate-500">No moves for this method/version combination.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($currentMoves as $move): ?>
                                <tr class="border-t border-slate-200">
                                    <td class="px-2 py-1.5 font-medium capitalize"><?= htmlspecialchars(str_replace('-', ' ', (string) $move['name'])) ?></td>
                                    <?php $moveTypeKey = strtolower((string) ($move['move_type'] ?? '')); ?>
                                    <td class="px-2 py-1.5"><span class="inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-bold lowercase text-white <?= htmlspecialchars($typeColors[$moveTypeKey] ?? 'bg-slate-500') ?>"><?= htmlspecialchars(strtolower((string) ($move['move_type'] ?? 'unknown'))) ?></span></td>
                                    <td class="px-2 py-1.5"><?= $selectedMethod === 'level-up' ? (int) $move['level'] : htmlspecialchars($formatMachineType((string) $move['name'])) ?></td>
                                    <td class="px-2 py-1.5"><?= htmlspecialchars((string) ($move['category'] ?? 'Unknown')) ?></td>
                                    <td class="px-2 py-1.5"><?= isset($move['power']) && $move['power'] !== null ? (int) $move['power'] : '—' ?></td>
                                    <td class="px-2 py-1.5"><?= isset($move['accuracy']) && $move['accuracy'] !== null ? (int) $move['accuracy'] : '—' ?></td>
                                    <td class="px-2 py-1.5"><?= isset($move['pp']) && $move['pp'] !== null ? ((int) $move['pp']) . ' / ' . (int) ($move['max_pp'] ?? $move['pp']) : '—' ?></td>
                                    <td class="px-2 py-1.5"><?php if (!array_key_exists('makes_contact', $move) || $move['makes_contact'] === null): ?>—<?php else: ?><?= $move['makes_contact'] ? 'Yes' : 'No' ?><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </article>

            <?php if (!$shouldHideLocations): ?>
                <article class="rounded-3xl bg-zinc-100 p-6">
                    <h2 class="mb-4 text-center text-3xl font-extrabold">🗺️ Locations</h2>
                    <div class="space-y-2">
                        <?php if ($selectedVersion === ''): ?>
                            <span class="block text-sm text-slate-500">No game version selected.</span>
                        <?php elseif ($currentLocations === []): ?>
                            <span class="block text-sm text-slate-500">No known encounter locations.</span>
                        <?php else: ?>
                            <?php foreach ($currentLocations as $location): ?>
                                <?php if (strpos($location['name'], 'Legends') !== false) continue; ?>
                                <?php if (is_numeric($location['name'])) continue; ?>
                                <span class="inline-flex w-full items-center justify-between gap-2 rounded-lg border border-slate-300 bg-slate-200 px-3 py-2 text-sm font-semibold text-slate-800">
                                    <span><?= htmlspecialchars($formatLabel((string) str_replace('-area', '', (string) $location['name']))) ?></span>
                                    <?php if ($location['max_chance'] !== null): ?>
                                        <span class="rounded-full bg-blue-200 px-2 py-0.5 text-[10px] font-bold text-blue-800"><?= (int) $location['max_chance'] ?>%</span>
                                    <?php endif; ?>
                                </span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<script>
    (() => {
        const loadingOverlay = document.getElementById('page-loading-overlay');
        const backToMainListLink = document.getElementById('back-to-main-list');
        const themeToggle = document.getElementById('theme-toggle');
        const STORAGE_THEME_KEY = 'pkdex:theme';

        const setCookie = (name, value, days = 365) => {
            try {
                const expires = new Date(Date.now() + days * 864e5).toUTCString();
                document.cookie = `${name}=${encodeURIComponent(value)}; expires=${expires}; path=/; SameSite=Lax`;
            } catch (e) {}
        };

        const applyTheme = (theme) => {
            const normalized = theme === 'light' ? 'light' : 'dark';
            document.documentElement.dataset.theme = normalized;
            if (themeToggle) {
                themeToggle.textContent = normalized === 'dark' ? '🌙' : '☀️';
                themeToggle.setAttribute('aria-label', normalized === 'dark' ? 'Mudar para modo claro' : 'Mudar para modo escuro');
            }
        };

        try {
            applyTheme(localStorage.getItem(STORAGE_THEME_KEY) || 'dark');
        } catch (error) {
            applyTheme('dark');
        }

        themeToggle?.addEventListener('click', () => {
            const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(next);
            try {
                localStorage.setItem(STORAGE_THEME_KEY, next);
            } catch (error) {
                // Ignore storage issues.
            }
            setCookie('pkdex_theme', next);
        });

        const showLoadingOverlay = () => {
            if (!loadingOverlay) {
                return;
            }

            loadingOverlay.classList.remove('hidden');
            loadingOverlay.setAttribute('aria-hidden', 'false');
        };

        backToMainListLink?.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }

            showLoadingOverlay();
        });
    })();
</script>
<?php if ($pokemon !== null): ?>
    <script>
        (() => {
            const moveDataByMethod = <?= json_encode($movesByMethod, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const typeColorMap = <?= json_encode($typeColors, JSON_THROW_ON_ERROR) ?>;
            const hiddenMachineMoves = new Set([
                'cut',
                'fly',
                'surf',
                'strength',
                'flash',
                'whirlpool',
                'waterfall',
                'rock-smash',
                'dive',
                'defog',
                'rock-climb',
            ]);
            const moveTableBody = document.getElementById('moves-table-body');
            const secondaryHeader = document.getElementById('moves-secondary-header');
            const methodSwitcher = document.getElementById('move-method-switcher');
            const methodInput = document.querySelector('input[name="method"]');
            const versionSelect = document.getElementById('version');

            if (!moveTableBody || !secondaryHeader || !methodSwitcher || !methodInput) {
                return;
            }

            const renderMoves = (method) => {
                const moves = Array.isArray(moveDataByMethod[method]) ? moveDataByMethod[method] : [];
                secondaryHeader.textContent = method === 'level-up' ? 'Learned at' : 'Machine';
                moveTableBody.innerHTML = '';

                if (moves.length === 0) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 8;
                    cell.className = 'px-2 py-2 text-slate-500';
                    cell.textContent = 'No moves for this method/version combination.';
                    row.appendChild(cell);
                    moveTableBody.appendChild(row);
                    return;
                }

                moves.forEach((move) => {
                    const row = document.createElement('tr');
                    row.className = 'border-t border-slate-200';

                    const moveCell = document.createElement('td');
                    moveCell.className = 'px-2 py-1.5 font-medium capitalize';
                    moveCell.textContent = String(move.name ?? '').replaceAll('-', ' ');

                    const typeCell = document.createElement('td');
                    typeCell.className = 'px-2 py-1.5';
                    const typeBadge = document.createElement('span');
                    const moveType = String(move.move_type ?? 'unknown');
                    const moveTypeKey = moveType.toUpperCase();
                    typeBadge.className = 'inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-bold text-white ' + (typeColorMap[moveTypeKey.toLowerCase()] || 'bg-slate-500');
                    typeBadge.textContent = moveType.toUpperCase();
                    typeCell.appendChild(typeBadge);

                    const detailCell = document.createElement('td');
                    detailCell.className = 'px-2 py-1.5';
                    detailCell.textContent = method === 'level-up'
                        ? String(Number(move.level ?? 0))
                        : (hiddenMachineMoves.has(String(move.name ?? '').toLowerCase()) ? 'HM' : 'TM');

                    const categoryCell = document.createElement('td');
                    categoryCell.className = 'px-2 py-1.5';
                    categoryCell.textContent = String(move.category ?? 'Unknown');

                    const powerCell = document.createElement('td');
                    powerCell.className = 'px-2 py-1.5';
                    powerCell.textContent = move.power === null || move.power === undefined ? '—' : String(Number(move.power));

                    const accuracyCell = document.createElement('td');
                    accuracyCell.className = 'px-2 py-1.5';
                    accuracyCell.textContent = move.accuracy === null || move.accuracy === undefined ? '—' : String(Number(move.accuracy));

                    const ppCell = document.createElement('td');
                    ppCell.className = 'px-2 py-1.5';
                    if (move.pp === null || move.pp === undefined) {
                        ppCell.textContent = '—';
                    } else {
                        const ppValue = Number(move.pp);
                        const maxPpValue = move.max_pp === null || move.max_pp === undefined ? ppValue : Number(move.max_pp);
                        ppCell.textContent = `${ppValue} / ${maxPpValue}`;
                    }

                    const contactCell = document.createElement('td');
                    contactCell.className = 'px-2 py-1.5';
                    if (move.makes_contact === null || move.makes_contact === undefined) {
                        contactCell.textContent = '—';
                    } else {
                        contactCell.textContent = move.makes_contact ? 'Yes' : 'No';
                    }

                    row.appendChild(moveCell);
                    row.appendChild(typeCell);
                    row.appendChild(detailCell);
                    row.appendChild(categoryCell);
                    row.appendChild(powerCell);
                    row.appendChild(accuracyCell);
                    row.appendChild(ppCell);
                    row.appendChild(contactCell);
                    moveTableBody.appendChild(row);
                });
            };

            const setActiveMethod = (method) => {
                methodInput.value = method;
                renderMoves(method);

                methodSwitcher.querySelectorAll('button[data-method]').forEach((button) => {
                    const isActive = button.dataset.method === method;
                    button.classList.toggle('bg-slate-100', isActive);
                    button.classList.toggle('text-slate-900', isActive);
                    button.classList.toggle('shadow-sm', isActive);
                    button.classList.toggle('text-slate-600', !isActive);
                    button.classList.toggle('hover:bg-slate-200', !isActive);
                });
            };

            methodSwitcher.querySelectorAll('button[data-method]').forEach((button) => {
                button.addEventListener('click', () => {
                    setActiveMethod(button.dataset.method || 'level-up');
                });
            });

            versionSelect?.addEventListener('change', () => {
                const nextVersion = versionSelect.value;
                if (nextVersion) {
                    try {
                        localStorage.setItem('pkdex:selectedVersion', nextVersion);
                    } catch (e) {}
                    try {
                        const expires = new Date(Date.now() + 365 * 864e5).toUTCString();
                        document.cookie = `pkdex_version=${encodeURIComponent(nextVersion)}; expires=${expires}; path=/; SameSite=Lax`;
                    } catch (e) {}
                }
                versionSelect.form?.submit();
            });

            setActiveMethod(methodInput.value || 'level-up');
        })();
    </script>
<?php endif; ?>
</body>
</html>
