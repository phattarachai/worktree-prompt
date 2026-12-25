<?php

use Laravel\Prompts\Key;
use Phattarachai\WorktreePrompt\Connector;
use Phattarachai\WorktreePrompt\Tests\FakeServer;
use Phattarachai\WorktreePrompt\Tests\TestProject;

const PRODUCTION = "APP_ENV=production\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=keeper\nDB_PASSWORD=live\n";

/**
 * A main checkout that is the live app, with this .env.testing committed (null: none).
 */
function live(string $env = PRODUCTION, ?string $testing = "DB_CONNECTION=pgsql\nDB_HOST=localhost\nDB_DATABASE=shop_testing\nDB_USERNAME=tester\n"): TestProject
{
    $project = project();
    $testing === null ? unlink("{$project->path}/.env.testing") : $project->write('.env.testing', $testing);
    $project->git('commit', '--quiet', '-am', 'Change .env.testing');
    $project->git('push', '--quiet');
    $project->write('.env', $env);

    return $project;
}

it('makes the copy of a production .env local, on the tests\' database', function () {
    $project = live();
    FakeServer::start('99.1');

    [$code, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect($code)->toBe(0)
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toBe("APP_ENV=local\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop_testing\nDB_USERNAME=tester\nDB_PASSWORD=live\n")
        ->and(file_get_contents("{$project->path}/.env"))->toBe(PRODUCTION)
        ->and($output)->toContain('this copy says APP_ENV=local')
        ->and($output)->toContain('Everything else in .env is still production\'s')
        ->and($output)->toContain('pgsql shop_testing on 127.0.0.1:5432 — the tests\' database')
        ->and($output)->not->toContain('shared with the main checkout')
        ->and(lwt(['setup', '-n'], "{$project->root}/app-x")[1])->toContain('shop_testing on 127.0.0.1:5432 — the tests\' database');
});

it('leaves it without a database when .env.testing names none it can use', function (?string $testing) {
    $project = live(testing: $testing);
    FakeServer::start('99.1');

    [$code, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect($code)->toBe(0)
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("APP_ENV=local\n")
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("DB_DATABASE=no_database_in_this_worktree\n")
        ->and($output)->toContain('none — production\'s is never shared');
})->with([
    'no .env.testing' => [null],
    'no name in it' => ["DB_CONNECTION=pgsql\n"],
    'production\'s own' => ["DB_CONNECTION=pgsql\nDB_DATABASE=shop\n"],
    'another server' => ["DB_CONNECTION=pgsql\nDB_HOST=10.0.0.5\nDB_DATABASE=shop_testing\n"],
    'another driver' => ["DB_CONNECTION=sqlite\nDB_DATABASE=:memory:\n"],
]);

it('leaves production\'s database however .env names it', function (string $env, string $expected) {
    $project = live($env, null);
    FakeServer::start('99.1');

    lwt(['add', 'feat/x', '-n'], $project->path);

    expect(file_get_contents("{$project->root}/app-x/.env"))->toBe($expected);
})->with([
    'a URL, which wins over the name' => [
        "APP_ENV=\"production\"\nDB_CONNECTION=mysql\nDB_URL=mysql://keeper:live@127.0.0.1/shop\n",
        "APP_ENV=local\nDB_CONNECTION=mysql\nDB_URL=\nDB_DATABASE=no_database_in_this_worktree\n",
    ],
    'a name set twice, of which the last counts' => [
        "APP_ENV=local\nDB_CONNECTION=mysql\nDB_DATABASE=old\nDB_DATABASE=shop\nAPP_ENV=production\n",
        "APP_ENV=local\nDB_CONNECTION=mysql\nDB_DATABASE=old\nDB_DATABASE=no_database_in_this_worktree\nAPP_ENV=local\n",
    ],
    'no DB_CONNECTION, so config/database.php decides' => [
        "APP_ENV=production\nDB_DATABASE=shop\n",
        "APP_ENV=local\nDB_DATABASE=no_database_in_this_worktree\n",
    ],
    'a connection that can\'t be settled' => [
        "APP_ENV=production\nDB_CONNECTION=gold\nGOLD_DATABASE=shop\n",
        "APP_ENV=local\nDB_CONNECTION=no_database_in_this_worktree\nGOLD_DATABASE=shop\n",
    ],
    'a SQLite file inside the worktree, which is its own' => [
        "APP_ENV=production\nDB_CONNECTION=sqlite\nDB_DATABASE=database/shop.sqlite\n",
        "APP_ENV=local\nDB_CONNECTION=sqlite\nDB_DATABASE=database/shop.sqlite\n",
    ],
]);

it('leaves a SQLite file outside the worktree', function () {
    $project = live(testing: null);
    $file = $project->write('live.sqlite', 'data', $project->root);
    $project->write('.env', "APP_ENV=production\nDB_CONNECTION=sqlite\nDB_DATABASE={$file}\n");

    [$code, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect($code)->toBe(0)
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("DB_DATABASE={$project->root}/app-x/database/database.sqlite\n")
        ->and($output)->toContain('its own, not created yet');
});

it('changes the key a connection with a name of its own reads', function () {
    $project = live("APP_ENV=production\nDB_CONNECTION=gold\nGOLD_DATABASE=shop\n", "DB_CONNECTION=gold\nGOLD_DATABASE=shop_testing\n");
    $project->write('config/database.php', "<?php\n\nreturn ['connections' => ['gold' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => env('GOLD_DATABASE')]]];\n");
    FakeServer::start('8.4.9');

    lwt(['add', 'feat/x', '-n'], $project->path);

    expect(file_get_contents("{$project->root}/app-x/.env"))->toBe("APP_ENV=local\nDB_CONNECTION=gold\nGOLD_DATABASE=shop_testing\n");
});

it('still gives the worktree a copy of its own when asked, and migrates that', function () {
    $project = live();
    $server = FakeServer::start('99.1');
    usePath(postgresTools("{$project->root}/tools", '99.1').":{$this->path}");

    [$code, $output] = lwt(['add', 'feat/x', '-n', '--db=copy'], $project->path);

    expect($code)->toBe(0)
        ->and($server->created)->toBe(['shop_x'])
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toBe("APP_ENV=local\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop_x\nDB_USERNAME=keeper\nDB_PASSWORD=live\n")
        ->and(file_get_contents("{$project->root}/app-x/.migrated"))->toEndWith('DB_DATABASE=shop_x')
        ->and($output)->toContain('shop_x on 127.0.0.1:5432 — a copy of shop');
});

it('never falls back to production when a database of its own can\'t be made', function (?string $testing, string $name, string $kept) {
    $project = live(testing: $testing);
    FakeServer::start('99.1');
    Connector::$using = fn () => throw new PDOException('Connection refused');

    [$code, $output] = lwt(['add', 'feat/x', '-n', '--db=empty'], $project->path);

    expect($code)->toBe(1)
        ->and($output)->toContain("Connection refused — {$kept}")
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("DB_DATABASE={$name}\n")
        ->and(file_exists("{$project->root}/app-x/.migrated"))->toBeFalse();
})->with([
    'the tests\' instead' => ["DB_CONNECTION=pgsql\nDB_DATABASE=shop_testing\n", 'shop_testing', 'kept shop_testing'],
    'none instead' => [null, 'no_database_in_this_worktree', 'this worktree has no database'],
]);

it('does not migrate a database it did not make next to a live app', function (string $db) {
    $project = live();
    $server = FakeServer::start('99.1');
    $server->exec('CREATE DATABASE "shop_x"');

    [$code, $output] = lwt(['add', 'feat/x', '-n', "--db={$db}"], $project->path);

    expect($code)->toBe(1)
        ->and($output)->toContain('shop_x already exists and lwt didn\'t make it — not using or migrating it')
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("DB_DATABASE=shop_testing\n")
        ->and(file_exists("{$project->root}/app-x/.migrated"))->toBeFalse();
})->with(['copy', 'empty']);

it('takes a production .env that was already in the worktree off production too', function (string $name, string $expected) {
    $project = live();
    FakeServer::start('99.1');
    $worktree = $project->worktree('feat/x');
    $project->write('.env', str_replace('DB_DATABASE=shop', "DB_DATABASE={$name}", PRODUCTION), $worktree);
    $project->write('bootstrap/cache/config.php', '<?php return [];', $worktree);

    [$code, $output] = lwt(['setup', '-n'], $worktree);

    expect($code)->toBe(0)
        ->and(file_get_contents("{$worktree}/.env"))->toContain("APP_ENV=local\n")
        ->and(file_get_contents("{$worktree}/.env"))->toContain("DB_DATABASE={$expected}\n")
        ->and(file_exists("{$worktree}/bootstrap/cache/config.php"))->toBeFalse()
        ->and($output)->toContain('bootstrap/cache/config.php — removed');
})->with(['production\'s database' => ['shop', 'shop_testing'], 'one of its own' => ['shop_x', 'shop_x']]);

it('does not copy another production .env.* file', function () {
    $project = live();
    FakeServer::start('99.1');
    $project->write('.git/info/exclude', ".env.*\n");
    $project->write('.env.production', PRODUCTION);
    $project->write('.env.local', "LOCAL=1\n");

    [, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect(file_exists("{$project->root}/app-x/.env.production"))->toBeFalse()
        ->and(file_exists("{$project->root}/app-x/.env.local"))->toBeTrue()
        ->and($output)->toContain('.env.production — not copied');
});

it('refuses a symlink to a production .env before it makes the worktree', function () {
    $project = live();

    [$code, $output] = lwt(['add', 'feat/x', '-n', '--env=symlink'], $project->path);

    expect($code)->toBe(1)
        ->and($output)->toContain('would run this worktree as production')
        ->and(is_dir("{$project->root}/app-x"))->toBeFalse();
});

it('never offers production\'s database in the prompt', function () {
    $project = live();
    FakeServer::start('99.1');
    answer([Key::ENTER, Key::ENTER, Key::ENTER, Key::ENTER, Key::ENTER]);

    [, $output] = lwt(['add', 'feat/x', '--no-fetch'], $project->path);

    expect($output)->toContain('Never production\'s shop')
        ->and($output)->not->toContain('Shared — the main checkout\'s')
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain("DB_DATABASE=shop_testing\n");
});

it('copies any other .env as it is', function (string $app) {
    $env = "{$app}DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_URL=pgsql://127.0.0.1/shop\n";
    $project = live($env);
    FakeServer::start('99.1');
    $project->write('.git/info/exclude', ".env.*\n");
    $project->write('.env.production', PRODUCTION);

    [$code, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect($code)->toBe(0)
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toBe($env)
        ->and(file_get_contents("{$project->root}/app-x/.env.production"))->toBe(PRODUCTION)
        ->and($output)->toContain('pgsql shop on 127.0.0.1:5432 — shared with the main checkout');
})->with(['local' => "APP_ENV=local\n", 'staging' => "APP_ENV=staging\n", 'no APP_ENV' => '']);
