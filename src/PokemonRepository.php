<?php

declare(strict_types=1);

final class PokemonRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function countPokemon(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM pokemon');
        if ($stmt === false) {
            return 0;
        }

        return (int) $stmt->fetchColumn();
    }

    public function getCatalogFingerprint(string $gameVersion = ''): string
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) AS total_count, COALESCE(MAX(updated_at), '') AS last_updated FROM pokemon");
        $row = $stmt !== false ? ($stmt->fetch() ?: []) : [];
        $pokemonCount = (int) ($row['total_count'] ?? 0);
        $lastUpdated = (string) ($row['last_updated'] ?? '');

        $tmhmCount = 0;
        if ($gameVersion !== '') {
            $tmStmt = $this->pdo->prepare('SELECT COUNT(*) FROM game_tmhm WHERE game_version = :game_version');
            $tmStmt->bindValue(':game_version', pkdexNormalizeGameVersion($gameVersion), PDO::PARAM_STR);
            $tmStmt->execute();
            $tmhmCount = (int) $tmStmt->fetchColumn();
        }

        return $pokemonCount . ':' . $lastUpdated . ':' . $tmhmCount;
    }

    /**
     * @param array<int, string> $gameVersions
     * @return array<int, array<string, mixed>>
     */
    public function listPokemon(string $search = '', ?int $limit = null, array $gameVersions = []): array
    {
        $search = trim($search);
        $params = [];
        $conditions = [];

        $sql = 'SELECT p.pokemon_id, p.name, p.name_japanese, p.sprite_url, p.base_experience FROM pokemon p';

        if ($search !== '') {
            $conditions[] = '(p.name LIKE :term OR p.name_japanese LIKE :termJa OR CAST(p.pokemon_id AS CHAR) = :idTerm)';
            $params['term'] = '%' . $search . '%';
            $params['termJa'] = '%' . $search . '%';
            $params['idTerm'] = $search;
        }

        if ($gameVersions !== []) {
            $placeholders = [];
            foreach (array_values($gameVersions) as $index => $version) {
                $key = 'version' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $version;
            }

            $conditions[] = 'EXISTS (
                SELECT 1
                FROM pokemon_moves pm
                WHERE pm.pokemon_id = p.pokemon_id
                AND pm.game_version IN (' . implode(', ', $placeholders) . ')
            )';
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY p.pokemon_id ASC';

        if ($limit !== null) {
            $sql .= ' LIMIT :limit';
        }

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        if ($limit !== null) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        }
        $stmt->execute();

        $pokemon = $stmt->fetchAll();

        if (!is_array($pokemon) || $pokemon === []) {
            return [];
        }

        $isUnfiltered = ($search === '' && $limit === null && $gameVersions === []);
        $typesByPokemon = $isUnfiltered
            ? $this->allTypesGroupedByPokemonId()
            : $this->typesByPokemonIds(array_map(static fn (array $row): int => (int) $row['pokemon_id'], $pokemon));

        foreach ($pokemon as &$item) {
            $item['types'] = $typesByPokemon[(int) $item['pokemon_id']] ?? [];
        }
        unset($item);

        return $pokemon;
    }

    /**
     * @return array<int, array{name:string,machine:string,type:string,number:int,move_type:string,category:string,power:?int,accuracy:?int,pp:?int,max_pp:?int,makes_contact:?bool}>
     */
    public function listGameTmHm(string $gameVersion): array
    {
        $normalizedVersion = pkdexNormalizeGameVersion($gameVersion);

        $stmt = $this->pdo->prepare(
            'SELECT move_name, machine_name, move_type, move_category, move_power, move_accuracy, move_pp, move_max_pp, makes_contact
             FROM game_tmhm
             WHERE game_version = :game_version
             ORDER BY machine_name ASC, move_name ASC'
        );
        $stmt->bindValue(':game_version', $normalizedVersion, PDO::PARAM_STR);
        $stmt->execute();

        $rows = $stmt->fetchAll() ?: [];

        $entries = array_map(
            static function (array $row): array {
                $machine = strtoupper((string) $row['machine_name']);
                preg_match('/(\d+)/', $machine, $matches);
                $number = isset($matches[1]) ? (int) $matches[1] : 0;

                return [
                    'name' => (string) $row['move_name'],
                    'machine' => $machine,
                    'type' => str_starts_with($machine, 'HM') ? 'HM' : 'TM',
                    'number' => $number,
                    'move_type' => isset($row['move_type']) && $row['move_type'] !== null
                        ? ucfirst(strtolower((string) $row['move_type']))
                        : 'Unknown',
                    'category' => isset($row['move_category']) && $row['move_category'] !== null
                        ? ucfirst(strtolower((string) $row['move_category']))
                        : 'Unknown',
                    'power' => isset($row['move_power']) && $row['move_power'] !== null ? (int) $row['move_power'] : null,
                    'accuracy' => isset($row['move_accuracy']) && $row['move_accuracy'] !== null ? (int) $row['move_accuracy'] : null,
                    'pp' => isset($row['move_pp']) && $row['move_pp'] !== null ? (int) $row['move_pp'] : null,
                    'max_pp' => isset($row['move_max_pp']) && $row['move_max_pp'] !== null ? (int) $row['move_max_pp'] : null,
                    'makes_contact' => isset($row['makes_contact']) && $row['makes_contact'] !== null
                        ? (bool) $row['makes_contact']
                        : null,
                ];
            },
            $rows
        );

        usort(
            $entries,
            static function (array $a, array $b): int {
                $typeRankA = $a['type'] === 'HM' ? 0 : 1;
                $typeRankB = $b['type'] === 'HM' ? 0 : 1;

                if ($typeRankA !== $typeRankB) {
                    return $typeRankA <=> $typeRankB;
                }

                if ($a['number'] !== $b['number']) {
                    return $a['number'] <=> $b['number'];
                }

                return $a['name'] <=> $b['name'];
            }
        );

        return $entries;
    }

    /** @return array<int, string> */
    public function listGameVersions(): array
    {
        $stmt = $this->pdo->query(
            'SELECT DISTINCT game_version
             FROM pokemon_moves
             ORDER BY game_version ASC'
        );

        $rows = $stmt === false ? [] : ($stmt->fetchAll() ?: []);

        return array_values(array_unique(array_map(
            static fn (array $row): string => pkdexNormalizeGameVersion((string) $row['game_version']),
            $rows
        )));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPokemonDetails(int $pokemonId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT pokemon_id, name, name_japanese, sprite_url, sprite_shiny_url, height, weight, base_experience, male_percentage, female_percentage, egg_groups, updated_at
             FROM pokemon
             WHERE pokemon_id = :pokemonId'
        );
        $stmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        $pokemon = $stmt->fetch();

        if ($pokemon === false) {
            return null;
        }

        $pokemon['types'] = $this->typesByPokemonId($pokemonId);
        $pokemon['stats'] = $this->statsByPokemonId($pokemonId);
        $pokemon['moves'] = $this->movesByPokemonId($pokemonId);
        $pokemon['locations'] = $this->locationsByPokemonId($pokemonId);
        $pokemon['neighbors'] = $this->neighborsByPokemonId($pokemonId);
        $pokemon['evolution_chain'] = $this->evolutionChainByPokemonId($pokemonId);

        return $pokemon;
    }

    /** @return array<int, array<int, string>> */
    private function allTypesGroupedByPokemonId(): array
    {
        $stmt = $this->pdo->query(
            'SELECT pokemon_id, type_name FROM pokemon_types ORDER BY pokemon_id ASC, slot_position ASC'
        );

        $rows = $stmt === false ? [] : ($stmt->fetchAll() ?: []);
        $grouped = [];

        foreach ($rows as $row) {
            $id = (int) $row['pokemon_id'];
            $grouped[$id][] = (string) $row['type_name'];
        }

        return $grouped;
    }

    /**
     * @param array<int, int> $pokemonIds
     * @return array<int, array<int, string>>
     */
    private function typesByPokemonIds(array $pokemonIds): array
    {
        $pokemonIds = array_values(array_unique(array_filter($pokemonIds, static fn (int $id): bool => $id > 0)));
        if ($pokemonIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($pokemonIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT pokemon_id, type_name
             FROM pokemon_types
             WHERE pokemon_id IN ({$placeholders})
             ORDER BY pokemon_id ASC, slot_position ASC"
        );

        foreach ($pokemonIds as $index => $id) {
            $stmt->bindValue($index + 1, $id, PDO::PARAM_INT);
        }
        $stmt->execute();

        $grouped = [];
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $grouped[(int) $row['pokemon_id']][] = (string) $row['type_name'];
        }

        return $grouped;
    }

    /** @return array<int, string> */
    private function typesByPokemonId(int $pokemonId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT type_name FROM pokemon_types WHERE pokemon_id = :pokemonId ORDER BY slot_position ASC'
        );
        $stmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            static fn (array $row): string => (string) $row['type_name'],
            $stmt->fetchAll() ?: []
        );
    }

    /** @return array<int, array{name:string,value:int}> */
    private function statsByPokemonId(int $pokemonId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT stat_name, base_value FROM pokemon_stats WHERE pokemon_id = :pokemonId ORDER BY id ASC'
        );
        $stmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            static fn (array $row): array => [
                'name' => (string) $row['stat_name'],
                'value' => (int) $row['base_value'],
            ],
            $stmt->fetchAll() ?: []
        );
    }

    /**
     * @return array<string, array<int, array{name:string,method:string,level:int,machine:?string,move_type:string,category:string,power:?int,accuracy:?int,pp:?int,max_pp:?int,makes_contact:?bool}>>
     */
    private function movesByPokemonId(int $pokemonId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT pm.move_name, pm.learn_method, pm.level_learned_at, pm.game_version,
                    mm.move_type, mm.move_category, mm.move_power, mm.move_accuracy,
                    mm.move_pp, mm.move_max_pp, mm.makes_contact
             FROM pokemon_moves pm
             LEFT JOIN move_metadata mm
               ON mm.move_name = pm.move_name
             WHERE pm.pokemon_id = :pokemonId
             ORDER BY pm.game_version ASC, pm.level_learned_at ASC, pm.move_name ASC'
        );
        $stmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll() ?: [];
        if ($rows === []) {
            return [];
        }

        // Batch-fetch TM/HM machine names & fallback metadata for all moves learned by this Pokémon.
        $moveNames = array_values(array_unique(array_map(
            static fn (array $row): string => (string) $row['move_name'],
            $rows
        )));
        $tmhmByVersionAndMove = $this->tmhmLookupForMoves($moveNames);

        $movesByVersion = [];
        $seenKeys = [];

        foreach ($rows as $row) {
            $version = pkdexNormalizeGameVersion((string) $row['game_version']);
            $moveName = (string) $row['move_name'];
            $method = (string) $row['learn_method'];
            $level = (int) $row['level_learned_at'];

            $dedupeKey = $version . '|' . $method . '|' . $level . '|' . $moveName;
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }
            $seenKeys[$dedupeKey] = true;

            $tmhmInfo = $tmhmByVersionAndMove[$version][$moveName] ?? null;

            $rawType = $row['move_type'] ?? ($tmhmInfo['move_type'] ?? null);
            $rawCategory = $row['move_category'] ?? ($tmhmInfo['move_category'] ?? null);
            $rawPower = $row['move_power'] ?? ($tmhmInfo['move_power'] ?? null);
            $rawAccuracy = $row['move_accuracy'] ?? ($tmhmInfo['move_accuracy'] ?? null);
            $rawPp = $row['move_pp'] ?? ($tmhmInfo['move_pp'] ?? null);
            $rawMaxPp = $row['move_max_pp'] ?? ($tmhmInfo['move_max_pp'] ?? null);
            $rawContact = $row['makes_contact'] ?? ($tmhmInfo['makes_contact'] ?? null);

            $movesByVersion[$version] ??= [];
            $movesByVersion[$version][] = [
                'name' => $moveName,
                'method' => $method,
                'level' => $level,
                'machine' => $tmhmInfo['machine_name'] ?? null,
                'move_type' => $rawType !== null ? ucfirst(strtolower((string) $rawType)) : 'Unknown',
                'category' => $rawCategory !== null ? ucfirst(strtolower((string) $rawCategory)) : 'Unknown',
                'power' => $rawPower !== null ? (int) $rawPower : null,
                'accuracy' => $rawAccuracy !== null ? (int) $rawAccuracy : null,
                'pp' => $rawPp !== null ? (int) $rawPp : null,
                'max_pp' => $rawMaxPp !== null ? (int) $rawMaxPp : null,
                'makes_contact' => $rawContact !== null ? (bool) $rawContact : null,
            ];
        }

        return $movesByVersion;
    }

    /**
     * @param array<int, string> $moveNames
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function tmhmLookupForMoves(array $moveNames): array
    {
        if ($moveNames === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($moveNames), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT game_version, move_name, machine_name, move_type, move_category, move_power, move_accuracy, move_pp, move_max_pp, makes_contact
             FROM game_tmhm
             WHERE move_name IN ({$placeholders})
             ORDER BY machine_name ASC"
        );
        foreach ($moveNames as $index => $moveName) {
            $stmt->bindValue($index + 1, $moveName, PDO::PARAM_STR);
        }
        $stmt->execute();

        $lookup = [];
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $version = pkdexNormalizeGameVersion((string) $row['game_version']);
            $moveName = (string) $row['move_name'];
            $machineName = strtoupper((string) $row['machine_name']);

            // Prefer HM over TM if both somehow exist, otherwise keep first sorted machine.
            if (isset($lookup[$version][$moveName])) {
                $existingMachine = (string) $lookup[$version][$moveName]['machine_name'];
                if (str_starts_with($existingMachine, 'HM') || !str_starts_with($machineName, 'HM')) {
                    continue;
                }
            }

            $lookup[$version][$moveName] = [
                'machine_name' => $machineName,
                'move_type' => $row['move_type'],
                'move_category' => $row['move_category'],
                'move_power' => $row['move_power'],
                'move_accuracy' => $row['move_accuracy'],
                'move_pp' => $row['move_pp'],
                'move_max_pp' => $row['move_max_pp'],
                'makes_contact' => $row['makes_contact'],
            ];
        }

        return $lookup;
    }

    /** @return array<string, array<int, array{name:string,max_chance:int|null}>> */
    private function locationsByPokemonId(int $pokemonId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT game_version, location_name, max_chance
             FROM pokemon_locations
             WHERE pokemon_id = :pokemonId
             ORDER BY game_version ASC, location_name ASC'
        );
        $stmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll() ?: [];
        $locationsByVersion = [];

        foreach ($rows as $row) {
            $version = pkdexNormalizeGameVersion((string) $row['game_version']);
            $locationName = (string) $row['location_name'];
            $maxChance = isset($row['max_chance']) ? (int) $row['max_chance'] : null;

            $locationsByVersion[$version] ??= [];

            if (!isset($locationsByVersion[$version][$locationName])) {
                $locationsByVersion[$version][$locationName] = [
                    'name' => $locationName,
                    'max_chance' => $maxChance,
                ];
                continue;
            }

            $existingChance = $locationsByVersion[$version][$locationName]['max_chance'];
            if ($existingChance === null || ($maxChance !== null && $maxChance > $existingChance)) {
                $locationsByVersion[$version][$locationName]['max_chance'] = $maxChance;
            }
        }

        foreach ($locationsByVersion as $version => $locations) {
            $locationsByVersion[$version] = array_values($locations);
        }

        return $locationsByVersion;
    }

    /** @return array{previous:array<string,mixed>|null,next:array<string,mixed>|null} */
    private function neighborsByPokemonId(int $pokemonId): array
    {
        $previousStmt = $this->pdo->prepare(
            'SELECT pokemon_id, name, name_japanese FROM pokemon WHERE pokemon_id < :pokemonId ORDER BY pokemon_id DESC LIMIT 1'
        );
        $previousStmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $previousStmt->execute();

        $nextStmt = $this->pdo->prepare(
            'SELECT pokemon_id, name, name_japanese FROM pokemon WHERE pokemon_id > :pokemonId ORDER BY pokemon_id ASC LIMIT 1'
        );
        $nextStmt->bindValue(':pokemonId', $pokemonId, PDO::PARAM_INT);
        $nextStmt->execute();

        return [
            'previous' => $previousStmt->fetch() ?: null,
            'next' => $nextStmt->fetch() ?: null,
        ];
    }

    /** @return array<int, array<string,mixed>> */
    private function evolutionChainByPokemonId(int $pokemonId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT evolution_chain_id
             FROM pokemon_evolutions
             WHERE to_pokemon_id = :toPokemonId OR from_pokemon_id = :fromPokemonId
             ORDER BY evolution_chain_id ASC
             LIMIT 1'
        );
        $stmt->bindValue(':toPokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->bindValue(':fromPokemonId', $pokemonId, PDO::PARAM_INT);
        $stmt->execute();

        $chainId = $stmt->fetchColumn();
        if ($chainId === false) {
            return [];
        }

        $chainStmt = $this->pdo->prepare(
            'SELECT e.from_pokemon_id, e.to_pokemon_id, e.stage_depth, e.min_level, e.trigger_name, e.evolution_method,
                    p.name, p.name_japanese, p.sprite_url
             FROM pokemon_evolutions e
             INNER JOIN pokemon p ON p.pokemon_id = e.to_pokemon_id
             WHERE e.evolution_chain_id = :chainId
             ORDER BY e.stage_depth ASC, e.to_pokemon_id ASC'
        );
        $chainStmt->bindValue(':chainId', (int) $chainId, PDO::PARAM_INT);
        $chainStmt->execute();

        return $chainStmt->fetchAll() ?: [];
    }
}
