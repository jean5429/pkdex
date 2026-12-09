<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$db = new Database($config['db']);
$pdo = $db->pdo();

$schemaSql = file_get_contents(__DIR__ . '/database/schema.sql');
if ($schemaSql === false) {
    throw new RuntimeException('Unable to load schema.sql');
}

$pdo->exec($schemaSql);

ensurePokemonJapaneseNameColumn($pdo);
ensureEvolutionMethodColumn($pdo);
ensureGameTmhmMetadataColumns($pdo);
ensureMoveMetadataTable($pdo);
ensurePerformanceIndexes($pdo);

$baseUrl = rtrim((string) $config['pokeapi']['base_url'], '/');
$limit = (int) $config['pokeapi']['limit'];
$offset = (int) $config['pokeapi']['offset'];
$startFrom = max(1, (int) ($config['pokeapi']['start_from'] ?? 1));
$apiOffset = max($offset, $startFrom - 1);

$listUrl = sprintf('%s/pokemon?limit=%d&offset=%d', $baseUrl, $limit, $apiOffset);
$listResponse = apiGet($listUrl);

if (!isset($listResponse['results']) || !is_array($listResponse['results'])) {
    throw new RuntimeException('Invalid list response from PokeAPI');
}

$pokemonStmt = $pdo->prepare(
    'INSERT INTO pokemon (pokemon_id, name, name_japanese, sprite_url, sprite_shiny_url, height, weight, base_experience, male_percentage, female_percentage, egg_groups)
     VALUES (:pokemon_id, :name, :name_japanese, :sprite_url, :sprite_shiny_url, :height, :weight, :base_experience, :male_percentage, :female_percentage, :egg_groups)
     ON DUPLICATE KEY UPDATE
        name = VALUES(name),
        name_japanese = VALUES(name_japanese),
        sprite_url = VALUES(sprite_url),
        sprite_shiny_url = VALUES(sprite_shiny_url),
        height = VALUES(height),
        weight = VALUES(weight),
        base_experience = VALUES(base_experience),
        male_percentage = VALUES(male_percentage),
        female_percentage = VALUES(female_percentage),
        egg_groups = VALUES(egg_groups),
        updated_at = CURRENT_TIMESTAMP'
);

$typeStmt = $pdo->prepare(
    'INSERT INTO pokemon_types (pokemon_id, slot_position, type_name)
     VALUES (:pokemon_id, :slot_position, :type_name)
     ON DUPLICATE KEY UPDATE type_name = VALUES(type_name)'
);

$statStmt = $pdo->prepare(
    'INSERT INTO pokemon_stats (pokemon_id, stat_name, base_value)
     VALUES (:pokemon_id, :stat_name, :base_value)
     ON DUPLICATE KEY UPDATE base_value = VALUES(base_value)'
);

$moveStmt = $pdo->prepare(
    'INSERT INTO pokemon_moves (pokemon_id, move_name, learn_method, level_learned_at, game_version)
     VALUES (:pokemon_id, :move_name, :learn_method, :level_learned_at, :game_version)
     ON DUPLICATE KEY UPDATE move_name = VALUES(move_name)'
);

$locationStmt = $pdo->prepare(
    'INSERT INTO pokemon_locations (pokemon_id, game_version, location_name, max_chance)
     VALUES (:pokemon_id, :game_version, :location_name, :max_chance)
     ON DUPLICATE KEY UPDATE max_chance = VALUES(max_chance)'
);

$gameTmhmStmt = $pdo->prepare(
    'INSERT INTO game_tmhm (
        move_name,
        machine_name,
        game_version,
        move_type,
        move_category,
        move_power,
        move_accuracy,
        move_pp,
        move_max_pp,
        makes_contact
    )
     VALUES (
        :move_name,
        :machine_name,
        :game_version,
        :move_type,
        :move_category,
        :move_power,
        :move_accuracy,
        :move_pp,
        :move_max_pp,
        :makes_contact
    )
     ON DUPLICATE KEY UPDATE
        machine_name = VALUES(machine_name),
        move_type = VALUES(move_type),
        move_category = VALUES(move_category),
        move_power = VALUES(move_power),
        move_accuracy = VALUES(move_accuracy),
        move_pp = VALUES(move_pp),
        move_max_pp = VALUES(move_max_pp),
        makes_contact = VALUES(makes_contact)'
);

$moveMetadataStmt = $pdo->prepare(
    'INSERT INTO move_metadata (
        move_name,
        move_type,
        move_category,
        move_power,
        move_accuracy,
        move_pp,
        move_max_pp,
        makes_contact
    )
     VALUES (
        :move_name,
        :move_type,
        :move_category,
        :move_power,
        :move_accuracy,
        :move_pp,
        :move_max_pp,
        :makes_contact
    )
     ON DUPLICATE KEY UPDATE
        move_type = VALUES(move_type),
        move_category = VALUES(move_category),
        move_power = VALUES(move_power),
        move_accuracy = VALUES(move_accuracy),
        move_pp = VALUES(move_pp),
        move_max_pp = VALUES(move_max_pp),
        makes_contact = VALUES(makes_contact)'
);

$deleteTypesStmt = $pdo->prepare('DELETE FROM pokemon_types WHERE pokemon_id = :pokemon_id');
$deleteStatsStmt = $pdo->prepare('DELETE FROM pokemon_stats WHERE pokemon_id = :pokemon_id');
$deleteMovesStmt = $pdo->prepare('DELETE FROM pokemon_moves WHERE pokemon_id = :pokemon_id');
$deleteLocationsStmt = $pdo->prepare('DELETE FROM pokemon_locations WHERE pokemon_id = :pokemon_id');
$evolutionDeleteStmt = $pdo->prepare('DELETE FROM pokemon_evolutions WHERE evolution_chain_id = :chain_id');
$evolutionInsertStmt = $pdo->prepare(
    'INSERT INTO pokemon_evolutions (evolution_chain_id, from_pokemon_id, to_pokemon_id, stage_depth, min_level, trigger_name, evolution_method)
     VALUES (:evolution_chain_id, :from_pokemon_id, :to_pokemon_id, :stage_depth, :min_level, :trigger_name, :evolution_method)
     ON DUPLICATE KEY UPDATE
        stage_depth = VALUES(stage_depth),
        min_level = VALUES(min_level),
        trigger_name = VALUES(trigger_name),
        evolution_method = VALUES(evolution_method)'
);

$total = count($listResponse['results']);
$processed = 0;
$pendingEvolutionChains = [];
$persistedMoves = [];
$machineItemCache = [];

echo sprintf("Starting sync from Pokédex #%d (API offset %d) with limit %d.\n", $startFrom, $apiOffset, $limit);

foreach ($listResponse['results'] as $item) {
    if (!isset($item['url']) || !is_string($item['url'])) {
        continue;
    }

    try {
        $pokemonData = apiGet($item['url']);
        if (!isset($pokemonData['id']) || !is_int($pokemonData['id'])) {
            continue;
        }

        $pokemonId = $pokemonData['id'];

        $speciesData = [];
        if (isset($pokemonData['species']['url']) && is_string($pokemonData['species']['url'])) {
            $speciesData = apiGet((string) $pokemonData['species']['url']);
        }

        $genderRate = isset($speciesData['gender_rate']) ? (int) $speciesData['gender_rate'] : -1;
        $femalePercentage = ($genderRate >= 0 && $genderRate <= 8) ? round(($genderRate / 8) * 100, 2) : null;
        $malePercentage = $femalePercentage !== null ? round(100 - $femalePercentage, 2) : null;

        $eggGroupNames = [];
        foreach (($speciesData['egg_groups'] ?? []) as $eggGroup) {
            if (!is_array($eggGroup)) {
                continue;
            }

            $eggGroupName = isset($eggGroup['name']) ? (string) $eggGroup['name'] : '';
            if ($eggGroupName !== '') {
                $eggGroupNames[] = $eggGroupName;
            }
        }

        $eggGroups = $eggGroupNames !== [] ? implode(', ', $eggGroupNames) : null;
        $nameJapanese = extractJapanesePokemonName($speciesData);

        // Fetch external move, machine, and encounter data BEFORE opening DB transaction.
        $newMovesToPersist = [];
        foreach (($pokemonData['moves'] ?? []) as $move) {
            $moveName = (string) ($move['move']['name'] ?? '');
            $moveUrl = (string) ($move['move']['url'] ?? '');
            if ($moveName === '' || $moveUrl === '' || isset($persistedMoves[$moveName])) {
                continue;
            }

            $moveData = apiGet($moveUrl);
            $machines = [];
            foreach (($moveData['machines'] ?? []) as $machineData) {
                if (!is_array($machineData)) {
                    continue;
                }

                $machineUrl = isset($machineData['machine']['url']) ? (string) $machineData['machine']['url'] : '';
                $versionGroup = isset($machineData['version_group']['name']) ? (string) $machineData['version_group']['name'] : '';
                if ($machineUrl === '' || $versionGroup === '') {
                    continue;
                }

                if (!isset($machineItemCache[$machineUrl])) {
                    $machineItemCache[$machineUrl] = apiGet($machineUrl);
                }

                $machineDetails = $machineItemCache[$machineUrl];
                $machineName = isset($machineDetails['item']['name']) ? (string) $machineDetails['item']['name'] : '';
                if ($machineName === '' || !preg_match('/^(tm|hm)-?\d+/i', $machineName)) {
                    continue;
                }

                $machines[] = [
                    'machine_name' => strtoupper(str_replace('-', '', $machineName)),
                    'game_version' => $versionGroup,
                ];
            }

            $newMovesToPersist[$moveName] = [
                'data' => $moveData,
                'machines' => $machines,
            ];
        }

        $locationAreasData = apiGet(sprintf('%s/pokemon/%d/encounters', $baseUrl, $pokemonId));

        if ($speciesData !== []) {
            $chainUrl = isset($speciesData['evolution_chain']['url']) ? (string) $speciesData['evolution_chain']['url'] : '';
            $chainId = extractIdFromUrl($chainUrl);
            if ($chainId !== null && !isset($pendingEvolutionChains[$chainId])) {
                $pendingEvolutionChains[$chainId] = $chainUrl;
            }
        }

        $pdo->beginTransaction();

        $pokemonStmt->execute([
            ':pokemon_id' => $pokemonId,
            ':name' => (string) $pokemonData['name'],
            ':name_japanese' => $nameJapanese,
            ':sprite_url' => (string) ($pokemonData['sprites']['front_default'] ?? ''),
            ':sprite_shiny_url' => (string) ($pokemonData['sprites']['front_shiny'] ?? ''),
            ':height' => (int) ($pokemonData['height'] ?? 0),
            ':weight' => (int) ($pokemonData['weight'] ?? 0),
            ':base_experience' => isset($pokemonData['base_experience']) ? (int) $pokemonData['base_experience'] : null,
            ':male_percentage' => $malePercentage,
            ':female_percentage' => $femalePercentage,
            ':egg_groups' => $eggGroups,
        ]);

        $deleteTypesStmt->execute([':pokemon_id' => $pokemonId]);
        foreach (($pokemonData['types'] ?? []) as $type) {
            $typeStmt->execute([
                ':pokemon_id' => $pokemonId,
                ':slot_position' => (int) ($type['slot'] ?? 0),
                ':type_name' => (string) ($type['type']['name'] ?? 'unknown'),
            ]);
        }

        $deleteStatsStmt->execute([':pokemon_id' => $pokemonId]);
        foreach (($pokemonData['stats'] ?? []) as $stat) {
            $statStmt->execute([
                ':pokemon_id' => $pokemonId,
                ':stat_name' => (string) ($stat['stat']['name'] ?? 'unknown'),
                ':base_value' => (int) ($stat['base_stat'] ?? 0),
            ]);
        }

        $deleteMovesStmt->execute([':pokemon_id' => $pokemonId]);
        foreach (($pokemonData['moves'] ?? []) as $move) {
            $moveName = (string) ($move['move']['name'] ?? '');
            if ($moveName === '') {
                continue;
            }

            foreach (($move['version_group_details'] ?? []) as $versionDetail) {
                if (!is_array($versionDetail)) {
                    continue;
                }

                $learnMethod = isset($versionDetail['move_learn_method']['name'])
                    ? (string) $versionDetail['move_learn_method']['name']
                    : '';
                $gameVersion = isset($versionDetail['version_group']['name'])
                    ? (string) $versionDetail['version_group']['name']
                    : '';

                if ($learnMethod === '' || $gameVersion === '') {
                    continue;
                }

                $moveStmt->execute([
                    ':pokemon_id' => $pokemonId,
                    ':move_name' => $moveName,
                    ':learn_method' => $learnMethod,
                    ':level_learned_at' => (int) ($versionDetail['level_learned_at'] ?? 0),
                    ':game_version' => $gameVersion,
                ]);
            }
        }

        foreach ($newMovesToPersist as $moveName => $payload) {
            $moveData = $payload['data'];
            $moveType = isset($moveData['type']['name']) ? (string) $moveData['type']['name'] : null;
            $damageClass = isset($moveData['damage_class']['name']) ? (string) $moveData['damage_class']['name'] : null;
            $power = isset($moveData['power']) && is_numeric($moveData['power']) ? (int) $moveData['power'] : null;
            $accuracy = isset($moveData['accuracy']) && is_numeric($moveData['accuracy']) ? (int) $moveData['accuracy'] : null;
            $pp = isset($moveData['pp']) && is_numeric($moveData['pp']) ? (int) $moveData['pp'] : null;
            $maxPp = $pp !== null ? (int) floor($pp * 8 / 5) : null;
            $makesContact = null;
            if (isset($moveData['flags']) && is_array($moveData['flags'])) {
                $makesContact = false;
                foreach ($moveData['flags'] as $flag) {
                    if (isset($flag['name']) && (string) $flag['name'] === 'contact') {
                        $makesContact = true;
                        break;
                    }
                }
            }

            $moveMetadataStmt->execute([
                ':move_name' => $moveName,
                ':move_type' => $moveType,
                ':move_category' => $damageClass,
                ':move_power' => $power,
                ':move_accuracy' => $accuracy,
                ':move_pp' => $pp,
                ':move_max_pp' => $maxPp,
                ':makes_contact' => $makesContact === null ? null : ($makesContact ? 1 : 0),
            ]);

            foreach ($payload['machines'] as $machineRow) {
                $gameTmhmStmt->execute([
                    ':move_name' => $moveName,
                    ':machine_name' => $machineRow['machine_name'],
                    ':game_version' => $machineRow['game_version'],
                    ':move_type' => $moveType,
                    ':move_category' => $damageClass,
                    ':move_power' => $power,
                    ':move_accuracy' => $accuracy,
                    ':move_pp' => $pp,
                    ':move_max_pp' => $maxPp,
                    ':makes_contact' => $makesContact === null ? null : ($makesContact ? 1 : 0),
                ]);
            }

            $persistedMoves[$moveName] = true;
        }

        $deleteLocationsStmt->execute([':pokemon_id' => $pokemonId]);
        if (is_array($locationAreasData)) {
            foreach ($locationAreasData as $encounterArea) {
                if (!is_array($encounterArea)) {
                    continue;
                }

                $locationName = (string) ($encounterArea['location_area']['name'] ?? 'unknown');
                foreach (($encounterArea['version_details'] ?? []) as $versionDetail) {
                    if (!is_array($versionDetail)) {
                        continue;
                    }

                    $maxChance = null;
                    foreach (($versionDetail['encounter_details'] ?? []) as $encounterDetail) {
                        if (!is_array($encounterDetail)) {
                            continue;
                        }

                        $chance = isset($encounterDetail['chance']) ? (int) $encounterDetail['chance'] : null;
                        if ($chance !== null) {
                            $maxChance = $maxChance === null ? $chance : max($maxChance, $chance);
                        }
                    }

                    $locationStmt->execute([
                        ':pokemon_id' => $pokemonId,
                        ':game_version' => (string) ($versionDetail['version']['name'] ?? 'unknown'),
                        ':location_name' => $locationName,
                        ':max_chance' => $maxChance,
                    ]);
                }
            }
        }

        $pdo->commit();
        $processed++;

        echo sprintf("[%d/%d] Updated #%d %s\n", $processed, $total, $pokemonId, (string) $pokemonData['name']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $failedId = isset($pokemonId) && is_int($pokemonId) ? $pokemonId : 0;
        fwrite(STDERR, sprintf("Failed #%d: %s\n", $failedId, $exception->getMessage()));
    }
}

// Second pass: sync evolution chains after all Pokémon exist in the database
// to prevent foreign-key constraint failures on fresh installs.
if ($pendingEvolutionChains !== []) {
    echo sprintf("Syncing %d evolution chains...\n", count($pendingEvolutionChains));
    $existingIdsStmt = $pdo->query('SELECT pokemon_id FROM pokemon');
    $existingPokemonIds = [];
    if ($existingIdsStmt !== false) {
        foreach (($existingIdsStmt->fetchAll(PDO::FETCH_COLUMN) ?: []) as $existingId) {
            $existingPokemonIds[(int) $existingId] = true;
        }
    }

    $syncedChains = 0;
    foreach ($pendingEvolutionChains as $chainId => $chainUrl) {
        try {
            $chainData = apiGet($chainUrl);
            if (!isset($chainData['chain']) || !is_array($chainData['chain'])) {
                continue;
            }

            $pdo->beginTransaction();
            syncEvolutionChain($chainId, $chainData['chain'], $existingPokemonIds, $evolutionDeleteStmt, $evolutionInsertStmt);
            $pdo->commit();
            $syncedChains++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fwrite(STDERR, sprintf("Failed evolution chain #%d: %s\n", $chainId, $exception->getMessage()));
        }
    }

    echo sprintf("Synchronized %d evolution chains.\n", $syncedChains);
}

echo sprintf("Done. %d Pokémon synchronized.\n", $processed);

function ensureEvolutionMethodColumn(PDO $pdo): void
{
    $stmt = $pdo->query("SHOW COLUMNS FROM pokemon_evolutions LIKE 'evolution_method'");
    $exists = $stmt !== false ? $stmt->fetch() : false;

    if ($exists !== false) {
        return;
    }

    $pdo->exec('ALTER TABLE pokemon_evolutions ADD COLUMN evolution_method VARCHAR(255) DEFAULT NULL AFTER trigger_name');
}

function ensureGameTmhmMetadataColumns(PDO $pdo): void
{
    $columnDefinitions = [
        'move_type' => 'ALTER TABLE game_tmhm ADD COLUMN move_type VARCHAR(20) DEFAULT NULL AFTER game_version',
        'move_category' => 'ALTER TABLE game_tmhm ADD COLUMN move_category VARCHAR(20) DEFAULT NULL AFTER move_type',
        'move_power' => 'ALTER TABLE game_tmhm ADD COLUMN move_power SMALLINT UNSIGNED DEFAULT NULL AFTER move_category',
        'move_accuracy' => 'ALTER TABLE game_tmhm ADD COLUMN move_accuracy SMALLINT UNSIGNED DEFAULT NULL AFTER move_power',
        'move_pp' => 'ALTER TABLE game_tmhm ADD COLUMN move_pp SMALLINT UNSIGNED DEFAULT NULL AFTER move_accuracy',
        'move_max_pp' => 'ALTER TABLE game_tmhm ADD COLUMN move_max_pp SMALLINT UNSIGNED DEFAULT NULL AFTER move_pp',
        'makes_contact' => 'ALTER TABLE game_tmhm ADD COLUMN makes_contact TINYINT(1) DEFAULT NULL AFTER move_max_pp',
    ];

    foreach ($columnDefinitions as $column => $sql) {
        $stmt = $pdo->query(sprintf("SHOW COLUMNS FROM game_tmhm LIKE '%s'", $column));
        $exists = $stmt !== false ? $stmt->fetch() : false;

        if ($exists === false) {
            $pdo->exec($sql);
        }
    }
}

function ensureMoveMetadataTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS move_metadata (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            move_name VARCHAR(100) NOT NULL UNIQUE,
            move_type VARCHAR(20) DEFAULT NULL,
            move_category VARCHAR(20) DEFAULT NULL,
            move_power SMALLINT UNSIGNED DEFAULT NULL,
            move_accuracy SMALLINT UNSIGNED DEFAULT NULL,
            move_pp SMALLINT UNSIGNED DEFAULT NULL,
            move_max_pp SMALLINT UNSIGNED DEFAULT NULL,
            makes_contact TINYINT(1) DEFAULT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
}

function ensurePokemonJapaneseNameColumn(PDO $pdo): void
{
    $stmt = $pdo->query("SHOW COLUMNS FROM pokemon LIKE 'name_japanese'");
    $exists = $stmt !== false ? $stmt->fetch() : false;

    if ($exists !== false) {
        return;
    }

    $pdo->exec('ALTER TABLE pokemon ADD COLUMN name_japanese VARCHAR(100) DEFAULT NULL AFTER name');
}

function ensurePerformanceIndexes(PDO $pdo): void
{
    $indexes = [
        [
            'table' => 'pokemon_moves',
            'name' => 'idx_pokemon_moves_version_pokemon',
            'sql' => 'ALTER TABLE pokemon_moves ADD KEY idx_pokemon_moves_version_pokemon (game_version, pokemon_id)',
        ],
        [
            'table' => 'game_tmhm',
            'name' => 'idx_game_tmhm_version_move',
            'sql' => 'ALTER TABLE game_tmhm ADD KEY idx_game_tmhm_version_move (game_version, move_name)',
        ],
    ];

    foreach ($indexes as $index) {
        $stmt = $pdo->query(sprintf("SHOW INDEX FROM %s WHERE Key_name = '%s'", $index['table'], $index['name']));
        $exists = $stmt !== false ? $stmt->fetch() : false;

        if ($exists === false) {
            $pdo->exec($index['sql']);
        }
    }
}

/**
 * @param array<string, mixed> $speciesData
 */
function extractJapanesePokemonName(array $speciesData): ?string
{
    $languagePreferenceOrder = ['ja-Hrkt', 'ja', 'roomaji'];
    $nameByLanguage = [];

    foreach (($speciesData['names'] ?? []) as $nameEntry) {
        if (!is_array($nameEntry)) {
            continue;
        }

        $language = isset($nameEntry['language']['name']) ? (string) $nameEntry['language']['name'] : '';
        $name = isset($nameEntry['name']) ? trim((string) $nameEntry['name']) : '';

        if ($language === '' || $name === '') {
            continue;
        }

        $nameByLanguage[$language] = $name;
    }

    foreach ($languagePreferenceOrder as $language) {
        if (isset($nameByLanguage[$language])) {
            return $nameByLanguage[$language];
        }
    }

    return null;
}

/**
 * @param array<string, mixed> $chainNode
 * @param array<int, bool> $existingPokemonIds
 */
function syncEvolutionChain(
    int $chainId,
    array $chainNode,
    array $existingPokemonIds,
    PDOStatement $deleteStmt,
    PDOStatement $insertStmt
): void {
    $deleteStmt->execute([':chain_id' => $chainId]);
    traverseChainNode($chainId, $chainNode, null, 0, $existingPokemonIds, $insertStmt);
}

/**
 * @param array<string, mixed> $node
 * @param array<int, bool> $existingPokemonIds
 */
function traverseChainNode(
    int $chainId,
    array $node,
    ?int $fromPokemonId,
    int $depth,
    array $existingPokemonIds,
    PDOStatement $insertStmt
): void {
    $speciesUrl = isset($node['species']['url']) ? (string) $node['species']['url'] : '';
    $toPokemonId = extractIdFromUrl($speciesUrl);

    if ($toPokemonId === null || !isset($existingPokemonIds[$toPokemonId])) {
        return;
    }

    if ($fromPokemonId !== null && !isset($existingPokemonIds[$fromPokemonId])) {
        $fromPokemonId = null;
    }

    $evolutionDetails = (isset($node['evolution_details'][0]) && is_array($node['evolution_details'][0]))
        ? $node['evolution_details'][0]
        : [];

    $minLevel = isset($evolutionDetails['min_level']) ? (int) $evolutionDetails['min_level'] : null;
    $triggerName = isset($evolutionDetails['trigger']['name']) ? (string) $evolutionDetails['trigger']['name'] : null;
    $evolutionMethod = formatEvolutionMethod($evolutionDetails);

    $insertStmt->execute([
        ':evolution_chain_id' => $chainId,
        ':from_pokemon_id' => $fromPokemonId,
        ':to_pokemon_id' => $toPokemonId,
        ':stage_depth' => $depth,
        ':min_level' => $minLevel,
        ':trigger_name' => $triggerName,
        ':evolution_method' => $evolutionMethod,
    ]);

    foreach (($node['evolves_to'] ?? []) as $nextNode) {
        if (!is_array($nextNode)) {
            continue;
        }
        traverseChainNode($chainId, $nextNode, $toPokemonId, $depth + 1, $existingPokemonIds, $insertStmt);
    }
}

/**
 * @param array<string, mixed> $details
 */
function formatEvolutionMethod(array $details): ?string
{
    if ($details === []) {
        return null;
    }

    $parts = [];

    if (isset($details['trigger']['name']) && is_string($details['trigger']['name'])) {
        $trigger = (string) $details['trigger']['name'];
        if ($trigger === 'level-up') {
            $parts[] = 'Level Up';
        } elseif ($trigger !== '') {
            $parts[] = ucwords(str_replace('-', ' ', $trigger));
        }
    }

    if (isset($details['min_level']) && is_numeric($details['min_level'])) {
        $parts[] = 'Level ' . (int) $details['min_level'];
    }

    if (isset($details['item']['name']) && is_string($details['item']['name']) && $details['item']['name'] !== '') {
        $parts[] = 'Use ' . ucwords(str_replace('-', ' ', (string) $details['item']['name']));
    }

    if (isset($details['held_item']['name']) && is_string($details['held_item']['name']) && $details['held_item']['name'] !== '') {
        $parts[] = 'Hold ' . ucwords(str_replace('-', ' ', (string) $details['held_item']['name']));
    }

    if (!empty($details['time_of_day']) && is_string($details['time_of_day'])) {
        $parts[] = 'Time: ' . ucwords($details['time_of_day']);
    }

    if (isset($details['min_happiness']) && is_numeric($details['min_happiness'])) {
        $parts[] = 'Happiness ' . (int) $details['min_happiness'] . '+';
    }

    if (isset($details['location']['name']) && is_string($details['location']['name']) && $details['location']['name'] !== '') {
        $parts[] = 'At ' . ucwords(str_replace('-', ' ', (string) $details['location']['name']));
    }

    if (isset($details['known_move_type']['name']) && is_string($details['known_move_type']['name']) && $details['known_move_type']['name'] !== '') {
        $parts[] = 'Know ' . ucwords(str_replace('-', ' ', (string) $details['known_move_type']['name'])) . ' move';
    }

    if (isset($details['known_move']['name']) && is_string($details['known_move']['name']) && $details['known_move']['name'] !== '') {
        $parts[] = 'Know ' . ucwords(str_replace('-', ' ', (string) $details['known_move']['name']));
    }

    if (isset($details['needs_overworld_rain']) && $details['needs_overworld_rain'] === true) {
        $parts[] = 'During rain';
    }

    if (isset($details['party_species']['name']) && is_string($details['party_species']['name']) && $details['party_species']['name'] !== '') {
        $parts[] = 'Party has ' . ucwords(str_replace('-', ' ', (string) $details['party_species']['name']));
    }

    if (isset($details['party_type']['name']) && is_string($details['party_type']['name']) && $details['party_type']['name'] !== '') {
        $parts[] = 'Party has ' . ucwords(str_replace('-', ' ', (string) $details['party_type']['name'])) . ' type';
    }

    if (isset($details['relative_physical_stats']) && is_numeric($details['relative_physical_stats'])) {
        $statRule = (int) $details['relative_physical_stats'];
        if ($statRule > 0) {
            $parts[] = 'Atk > Def';
        } elseif ($statRule < 0) {
            $parts[] = 'Atk < Def';
        } else {
            $parts[] = 'Atk = Def';
        }
    }

    if (isset($details['gender']) && is_numeric($details['gender'])) {
        $parts[] = (int) $details['gender'] === 1 ? 'Female' : 'Male';
    }

    if (isset($details['turn_upside_down']) && $details['turn_upside_down'] === true) {
        $parts[] = 'Turn device upside down';
    }

    if ($parts === []) {
        return null;
    }

    return implode(', ', array_values(array_unique($parts)));
}

function extractIdFromUrl(string $url): ?int
{
    if ($url === '') {
        return null;
    }

    if (preg_match('#/(\d+)/?$#', $url, $matches) !== 1) {
        return null;
    }

    return (int) $matches[1];
}

/**
 * @return array<string, mixed>
 */
function apiGet(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL client.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'pkdex-db-updater/1.0',
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            $message = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Curl request failed: ' . $message);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Accept: application/json\r\nUser-Agent: pkdex-db-updater/1.0\r\n",
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            $error = error_get_last();
            $message = isset($error['message']) ? (string) $error['message'] : 'unknown error';
            throw new RuntimeException('HTTP request failed without cURL: ' . $message);
        }

        $statusCode = 0;
        foreach ($http_response_header ?? [] as $headerLine) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', (string) $headerLine, $matches) === 1) {
                $statusCode = (int) $matches[1];
                break;
            }
        }
    }

    if ($statusCode < 200 || $statusCode >= 300) {
        throw new RuntimeException(sprintf('Request failed (%d) for %s', $statusCode, $url));
    }

    $decoded = json_decode($response, true);

    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON returned by API');
    }

    return $decoded;
}
