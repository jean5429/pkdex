<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$action = isset($_GET['action']) ? trim((string) $_GET['action']) : '';

if ($action !== 'tmhm') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unsupported action.'], JSON_THROW_ON_ERROR);
    exit;
}

$requestedVersion = isset($_GET['version']) ? trim((string) $_GET['version']) : '';
$normalizedVersion = pkdexNormalizeGameVersion($requestedVersion);
$allowedVersions = pkdexGameVersions();

if ($normalizedVersion === '' || !in_array($normalizedVersion, $allowedVersions, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid game version.'], JSON_THROW_ON_ERROR);
    exit;
}

try {
    $repository = new PokemonRepository((new Database($config['db']))->pdo());
    $items = $repository->listGameTmHm($normalizedVersion);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Database unavailable.'], JSON_THROW_ON_ERROR);
    exit;
}

header('Cache-Control: public, max-age=300');
echo json_encode([
    'ok' => true,
    'version' => $normalizedVersion,
    'count' => count($items),
    'items' => $items,
], JSON_THROW_ON_ERROR);
