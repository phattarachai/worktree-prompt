<?php

use Illuminate\Foundation\Application;

/**
 * Run by Database::customConnection() with the project's folder as the working directory and the `.env` values in
 * LWT_ENV: prints what config/database.php makes of the connection named in the first argument, as JSON on the last
 * line. It evaluates that one file with an env() of its own, so the app doesn't boot, and by changing one key at a
 * time it finds the `.env` key that decides which database the connection opens.
 */
$values = (array) json_decode((string) getenv('LWT_ENV'), true);
$lwtEnv = new ArrayObject($values);

function env(string $key, mixed $default = null): mixed
{
    global $lwtEnv;

    if (! isset($lwtEnv[$key])) {
        return $default instanceof Closure ? $default() : $default;
    }

    return match (strtolower($lwtEnv[$key])) {
        'true', '(true)' => true,
        'false', '(false)' => false,
        'empty', '(empty)' => '',
        'null', '(null)' => null,
        default => $lwtEnv[$key],
    };
}

$root = (string) getcwd();
$name = $_SERVER['argv'][1];
$connection = fn (): array => (array) ((require "{$root}/config/database.php")['connections'][$name] ?? []);

require "{$root}/vendor/autoload.php";

// database_path() and its like need an application.
if (class_exists('Illuminate\Foundation\Application')) {
    new Application($root);
}

$config = $connection();
$databaseKey = null;

foreach (array_keys($values) as $key) {
    $lwtEnv->exchangeArray([...$values, $key => 'lwt_probe']);

    try {
        if (($connection()['database'] ?? null) === 'lwt_probe') {
            $databaseKey = $key;

            break;
        }
    } catch (Throwable) {
        // A value this key can't have: it isn't the database's.
    }
}

// Any of these overrides the host or database below.
$overridden = array_filter([$config['url'] ?? null, $config['read'] ?? null, $config['write'] ?? null]) !== [];

echo "\n".json_encode($overridden ? null : [
    'databaseKey' => $databaseKey,
    ...array_intersect_key($config, array_flip(['driver', 'database', 'host', 'port', 'username', 'password'])),
], JSON_THROW_ON_ERROR);
