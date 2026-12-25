<?php

namespace Phattarachai\WorktreePrompt;

/**
 * What a worktree's copy of a production `.env` still reaches once ProductionEnv has taken it off the database:
 * Redis, the queue, the cache, mail, and every service it holds a credential for. Only a value that is still the
 * main checkout's is changed, so what someone set for the worktree stays, and a second run finds nothing to do.
 */
final readonly class ProductionServices
{
    /**
     * A name that never resolves (RFC 2606). Another database number would not do: FLUSHDB ignores prefixes, FLUSHALL
     * ignores numbers, there are only 16 of them, and code can open any connection it likes.
     */
    public const string NO_REDIS = 'no-redis-in-this-worktree.invalid';

    /**
     * An S3 or SQS client with an empty key looks for credentials elsewhere on the machine (~/.aws) and may find real ones.
     */
    public const string NO_CREDENTIAL = 'none-in-this-worktree';

    /** @var list<array{keys: list<string>, value: string, fine: list<string>}> the key's names over the years, and the drivers that stay inside the worktree */
    private const array DRIVERS = [
        ['keys' => ['QUEUE_CONNECTION', 'QUEUE_DRIVER'], 'value' => 'sync', 'fine' => ['sync', 'null']],
        ['keys' => ['CACHE_STORE', 'CACHE_DRIVER'], 'value' => 'file', 'fine' => ['file', 'array', 'null']],
        ['keys' => ['SESSION_DRIVER'], 'value' => 'file', 'fine' => ['file', 'array', 'cookie']],
        ['keys' => ['BROADCAST_CONNECTION', 'BROADCAST_DRIVER'], 'value' => 'null', 'fine' => ['null', 'log']],
        ['keys' => ['MAIL_MAILER', 'MAIL_DRIVER'], 'value' => 'log', 'fine' => ['log', 'array']],
    ];

    /** @var list<string> what the copied data is encrypted with */
    private const array APP_KEYS = ['APP_KEY', 'APP_PREVIOUS_KEYS'];

    /** A part of the name that says credential: `STRIPE_SECRET`, `OPENAI_APIKEY`, `SENTRY_LARAVEL_DSN`. */
    private const string CREDENTIAL = '/(?:KEY|SECRET|TOKEN|PASSWORD|PASSWD|PASSPHRASE|PASSKEY|WEBHOOK|CREDENTIAL|BEARER|COOKIE)S?(?:_|$)|(?:^|_)(?:DSN|PASS|PWD|PAT)(?:_|$)/i';

    /** `https://user:password@host`, `https://host/feed?api_key=…` or `https://host/rss/<long code>`, whatever the key is called. */
    private const string CREDENTIAL_IN_URL = '#^[a-z][a-z0-9+.-]*://(?:[^/\s@]*:[^/\s@]*@|\S*[?&][^=&]*(?:key|token|secret|pass|auth|sig)[^=&]*=[^&\s]|[^?\#\s]*/(?=[a-z]*\d)(?=\d*[a-z])[a-z0-9]{20,}(?:[/?\#]|$))#i';

    /**
     * @param  list<string>  $databasePasswords  the keys the worktree logs in to its database with
     */
    public function __construct(private EnvFile $main, private array $databasePasswords) {}

    /**
     * @param  list<string>  $keep  key names, `*` allowed, that stay (or become again) production's
     * @return array{changed: list<string>, emptied: list<string>, restored: list<string>, unused: list<string>} names only: the values are secrets
     */
    public function switchOff(EnvFile $env, array $keep, bool $keepAppKey): array
    {
        $plan = $this->plan();
        $result = ['changed' => [], 'emptied' => [], 'restored' => [], 'unused' => []];

        foreach ($plan as $key => $value) {
            $current = $env->get($key);
            $production = $this->main->get($key);

            if (self::matches($key, $keep)) {
                if ($current === $value) {
                    $production === null ? $env->remove($key) : $env->set($key, $production);
                    $result['restored'][] = $key;
                }
            } elseif ($current === $production && ! ($keepAppKey && in_array($key, self::APP_KEYS, true))) {
                $env->set($key, $value);
                $result[$value === '' ? 'emptied' : 'changed'][] = $key;
            }
        }

        $appKey = (string) $this->main->get('APP_KEY');
        $keepsAppKey = self::matches('APP_KEY', $keep);

        if ($appKey !== '' && $keepsAppKey && $env->get('APP_KEY') !== $appKey) {
            $env->set('APP_KEY', $appKey);
            $result['restored'][] = 'APP_KEY';
        } elseif ($appKey !== '' && ! $keepsAppKey && ! $keepAppKey && $env->get('APP_KEY') === $appKey) {
            $env->set('APP_KEY', self::freshAppKey($appKey));
            $result['changed'][] = 'APP_KEY';
        }

        $names = [...array_keys($plan), 'APP_KEY'];
        $result['unused'] = array_values(array_filter($keep, fn (string $pattern) => array_filter($names, fn (string $key) => fnmatch($pattern, $key)) === []));

        return $result;
    }

    /**
     * For a copy of production's data: its encrypted columns can't be read with another key.
     *
     * @return list<string> the keys that changed
     */
    public function restoreAppKeys(EnvFile $env): array
    {
        $changed = [];

        foreach (self::APP_KEYS as $key) {
            $production = $this->main->get($key);

            if ($production !== null && $production !== $env->get($key)) {
                $env->set($key, $production);
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /**
     * Keys whose value is a path on this machine outside the worktree: a program is no harm, a folder of real files is.
     *
     * @return list<string>
     */
    public static function outsidePaths(EnvFile $env, string $worktree): array
    {
        $home = rtrim((string) getenv('HOME'), '/');
        $outside = [];

        foreach ($env->all() as $key => $value) {
            foreach (str_starts_with($key, 'DB_') ? [] : (array) preg_split('/[,;:]/', $value) as $path) {
                $path = (string) preg_replace('#^(?:~|\$\{HOME\})(?=/)#', $home, trim((string) $path));

                // `/login` is a URL's path: a real one starts with a folder this machine has.
                if (preg_match('#^(/[^/]+)#', $path, $top) !== 1 || ! is_dir($top[1]) || str_starts_with("{$path}/", "{$worktree}/")) {
                    continue;
                }

                if (! is_file($path) || ! is_executable($path)) {
                    $outside[] = $key;

                    break;
                }
            }
        }

        return $outside;
    }

    /**
     * @return array<string, string> key => what a worktree gets in its place
     */
    private function plan(): array
    {
        $production = $this->main->all();
        $plan = [];

        foreach (self::DRIVERS as ['keys' => $keys, 'value' => $value, 'fine' => $fine]) {
            $present = array_values(array_intersect($keys, array_keys($production)));

            // With no key at all, config/ decides, and that may be a live driver.
            foreach ($present === [] ? [$keys[0]] : $present as $key) {
                if (! in_array(strtolower($production[$key] ?? ''), $fine, true)) {
                    $plan[$key] = $value;
                }
            }
        }

        $plan['REDIS_HOST'] = self::NO_REDIS;

        foreach ($production as $key => $value) {
            $replacement = $this->replacement($key, $value);

            if ($replacement !== null && ! isset($plan[$key])) {
                $plan[$key] = $replacement;
            }
        }

        return $plan;
    }

    private function replacement(string $key, string $value): ?string
    {
        if ($value === '' || $key === 'APP_KEY' || in_array($key, $this->databasePasswords, true)) {
            return null;
        }

        if (preg_match('/REDIS(?:_.*)?_(HOSTS?|NODES|SENTINELS?|URL|SOCKET|PATH)$/', $key, $match) === 1) {
            return in_array($match[1], ['URL', 'SOCKET', 'PATH'], true) ? '' : self::NO_REDIS;
        }

        return match (true) {
            ! self::isCredential($key, $value) => null,
            preg_match('/(?:^|_)(?:ACCESS_KEY_ID|SECRET_ACCESS_KEY)$/', $key) === 1 => self::NO_CREDENTIAL,
            default => '',
        };
    }

    private static function isCredential(string $key, string $value): bool
    {
        if (preg_match(self::CREDENTIAL_IN_URL, $value) === 1 || str_contains($value, '-----BEGIN ')) {
            return true;
        }

        // SESSION_COOKIE is the cookie's name; `true` and `null` are switches.
        if ($key === 'SESSION_COOKIE' || in_array(strtolower($value), ['true', 'false', 'null', '(true)', '(false)', '(null)'], true)) {
            return false;
        }

        // MAX_TOKENS=4096 and TOKEN_TTL=60 are settings, X_PASSWORD=123456 is not.
        if (is_numeric($value) && preg_match('/(?:KEY|SECRET|TOKEN|PASSWORD|PASS|PWD)$/', $key) !== 1) {
            return false;
        }

        return preg_match(self::CREDENTIAL, $key) === 1;
    }

    /**
     * As long as production's, which fits the project's cipher.
     */
    private static function freshAppKey(string $production): string
    {
        $bytes = str_starts_with($production, 'base64:') ? strlen((string) base64_decode(substr($production, 7))) : strlen($production);

        return 'base64:'.base64_encode(random_bytes(in_array($bytes, [16, 32], true) ? $bytes : 32));
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matches(string $key, array $patterns): bool
    {
        return array_filter($patterns, fn (string $pattern) => fnmatch($pattern, $key)) !== [];
    }
}
