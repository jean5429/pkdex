<?php

declare(strict_types=1);

/**
 * Load key=value pairs from .env files without overriding real environment variables.
 */
(static function (): void {
    $envCandidates = [
        __DIR__ . '/../.env',
        __DIR__ . '/../config/.env',
    ];

    foreach ($envCandidates as $envPath) {
        if (!is_file($envPath) || !is_readable($envPath)) {
            continue;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            continue;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $separatorPos = strpos($trimmed, '=');
            if ($separatorPos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $separatorPos));
            $value = trim(substr($trimmed, $separatorPos + 1));

            if ($key === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }

            if (
                strlen($value) >= 2
                && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            if (getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
    }
})();

$configFile = __DIR__ . '/../config/config.php';

if (!file_exists($configFile)) {
    throw new RuntimeException('Missing config/config.php. Copy config/config.example.php and set your DB values.');
}

/** @var array<string, mixed> $config */
$config = require $configFile;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/GameVersionConfig.php';
require_once __DIR__ . '/PokemonRepository.php';
require_once __DIR__ . '/ViewHelpers.php';
