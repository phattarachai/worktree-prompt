<?php

namespace Phattarachai\WorktreePrompt;

/**
 * Takes a worktree's copy of a production `.env` off production. Where the main checkout is the live app, a plain
 * copy runs every artisan command of the worktree as production, on production's database.
 */
final readonly class ProductionEnv
{
    /**
     * A database that isn't there, so that whatever needs one fails and says why. Not an empty name: Postgres takes
     * that for the database named after the user, which is often the app's own.
     */
    public const string NO_DATABASE = 'no_database_in_this_worktree';

    /** @var list<string> an address in one of these wins over DB_DATABASE */
    private const array URLS = ['DB_URL', 'DATABASE_URL'];

    private ?Database $source;

    public function __construct(private EnvFile $main, private string $mainPath, private Runner $runner)
    {
        $values = $main->all();

        foreach (self::URLS as $key) {
            if (($values[$key] ?? '') !== '') {
                $values[$key] = '';
            }
        }

        $this->source = Database::fromValues($values, $mainPath, $runner);
    }

    public static function is(EnvFile $env): bool
    {
        return $env->get('APP_ENV') === 'production';
    }

    /**
     * Make this `.env` a local one: on the database `$testing` (.env.testing) names when it is on the same server,
     * else on none. A database of the worktree's own is kept.
     */
    public function leave(EnvFile $env, EnvFile $testing, string $path): void
    {
        $env->set('APP_ENV', 'local');

        foreach (self::URLS as $key) {
            if (($env->get($key) ?? '') !== '') {
                $env->set($key, '');
            }
        }

        if ($this->opensMain($env)) {
            $this->useTests($env, $testing) || $this->useNone($env, $path);
        }

        $env->save();
    }

    /**
     * Whose database a worktree set up by leave() is on; null when it has one of its own.
     */
    public function describe(EnvFile $env, EnvFile $testing, ?Database $current): ?string
    {
        if ($env->get('DB_CONNECTION') === self::NO_DATABASE || $env->get($this->key()) === self::NO_DATABASE) {
            return 'none — production\'s is never shared; --db=empty or --db=copy makes one';
        }

        return $current !== null && $current->database === $this->testsDatabase($testing)?->database
            ? "{$current->describe()} — the tests' database, shared by every checkout; production's is never shared"
            : null;
    }

    private function opensMain(EnvFile $env): bool
    {
        $key = $this->key();
        $value = $env->get($key);

        // Without DB_CONNECTION, config/database.php decides what the name means.
        if (($env->get('DB_CONNECTION') ?? '') === '') {
            return $value !== null && $value === $this->main->get($key);
        }

        $current = Database::fromValues($env->all(), $this->mainPath, $this->runner);

        if ($this->source === null || $current === null) {
            return true;
        }

        // A relative SQLite path, or none, is a file inside the worktree.
        return $current->isSameAs($this->source) && (! $current->isSqlite() || str_starts_with((string) $value, '/'));
    }

    private function useTests(EnvFile $env, EnvFile $testing): bool
    {
        $tests = $this->testsDatabase($testing);

        if ($tests === null) {
            return false;
        }

        $env->set($this->key(), $tests->database);

        // The app's user may have no rights there.
        foreach ($this->source?->databaseKey === null ? ['DB_USERNAME', 'DB_PASSWORD'] : [] as $key) {
            if ($testing->get($key) !== null) {
                $env->set($key, (string) $testing->get($key));
            }
        }

        return true;
    }

    private function useNone(EnvFile $env, string $path): void
    {
        match (true) {
            $this->source === null => $env->set('DB_CONNECTION', self::NO_DATABASE),
            $this->source->isSqlite() && ($env->get('DB_CONNECTION') ?? '') !== '' => $env->set($this->key(), "{$path}/database/database.sqlite"),
            default => $env->set($this->key(), self::NO_DATABASE),
        };
    }

    /**
     * The database .env.testing names, when this `.env` reaches it by changing the name: same driver, same server.
     */
    private function testsDatabase(EnvFile $testing): ?Database
    {
        $values = $testing->all() + ['DB_CONNECTION' => (string) $this->main->get('DB_CONNECTION')];
        $name = $values[$this->key()] ?? '';

        if ($this->source === null || $this->source->isSqlite() || $name === '' || $name === $this->source->database) {
            return null;
        }

        $tests = Database::fromValues($values, $this->mainPath, $this->runner);

        return $tests !== null && $tests->isSameAs($this->source->named($name)) && $tests->driver === $this->source->driver ? $tests : null;
    }

    /**
     * The `.env` key that decides the database.
     */
    public function key(): string
    {
        return $this->source->databaseKey ?? 'DB_DATABASE';
    }

    /**
     * The `.env` keys of the database login: a connection with a name of its own may read GOLD_PASSWORD beside GOLD_DATABASE.
     *
     * @return list<string>
     */
    public function passwordKeys(): array
    {
        return ['DB_PASSWORD', (string) preg_replace('/[^_]+$/', 'PASSWORD', $this->key())];
    }
}
