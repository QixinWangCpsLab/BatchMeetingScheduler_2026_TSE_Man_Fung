<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

function env_file_values(): array
{
    static $values = null;
    if ($values === null) {
        $loaded = require __DIR__ . '/values.php';
        $values = is_array($loaded) ? $loaded : [];
    }
    return $values;
}

function env_var(string $name): string
{
    $system = getenv($name);
    if ($system !== false) {
        return (string) $system;
    }
    if (isset($_ENV[$name]) && is_string($_ENV[$name])) {
        return $_ENV[$name];
    }
    if (isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
        return $_SERVER[$name];
    }
    $file = env_file_values();
    if (!array_key_exists($name, $file) || $file[$name] === null) {
        return '';
    }
    return (string) $file[$name];
}
