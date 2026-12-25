<?php

use Phattarachai\WorktreePrompt\EnvFile;
use Phattarachai\WorktreePrompt\ProductionServices;
use Phattarachai\WorktreePrompt\Tests\FakeServer;
use Phattarachai\WorktreePrompt\Tests\TestProject;

/**
 * A live app's main checkout whose .env has these lines too, and a worktree lwt has added to it.
 *
 * @param  list<string>  $arguments
 * @return array{0: TestProject, 1: string, 2: EnvFile, 3: string} project, worktree, its .env, what lwt printed
 */
function besideLive(string $env, array $arguments = [], string $app = 'production'): array
{
    $project = project();
    $project->write('.env', "APP_ENV={$app}\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=keeper\nDB_PASSWORD=db-login\n{$env}");
    FakeServer::start('99.1');
    usePath(postgresTools("{$project->root}/tools", '99.1').':'.getenv('PATH'));

    [, $output] = lwt(['add', 'feat/x', '-n', ...$arguments], $project->path);

    return [$project, "{$project->root}/app-x", EnvFile::read("{$project->root}/app-x/.env"), $output];
}

const LIVE_KEY = 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

it('moves queue, cache, session, broadcasting and mail to drivers inside the worktree', function (string $live, array $expected) {
    [, , $env] = besideLive($live);

    expect(array_intersect_key($env->all(), array_flip(preg_grep('/^(QUEUE|CACHE|SESSION|BROADCAST|MAIL)_/', array_keys($env->all())) ?: [])))->toBe($expected);
})->with([
    'today\'s names' => [
        "QUEUE_CONNECTION=redis\nCACHE_STORE=redis\nSESSION_DRIVER=database\nBROADCAST_CONNECTION=reverb\nMAIL_MAILER=smtp\n",
        ['QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file', 'BROADCAST_CONNECTION' => 'null', 'MAIL_MAILER' => 'log'],
    ],
    'older names' => [
        "QUEUE_DRIVER=sqs\nCACHE_DRIVER=memcached\nSESSION_DRIVER=redis\nBROADCAST_DRIVER=pusher\nMAIL_DRIVER=ses\n",
        ['QUEUE_DRIVER' => 'sync', 'CACHE_DRIVER' => 'file', 'SESSION_DRIVER' => 'file', 'BROADCAST_DRIVER' => 'null', 'MAIL_DRIVER' => 'log'],
    ],
    'both, and drivers that are fine already' => [
        "CACHE_DRIVER=redis\nCACHE_STORE=array\nQUEUE_CONNECTION=sync\nSESSION_DRIVER=cookie\nBROADCAST_CONNECTION=log\nMAIL_MAILER=array\n",
        ['CACHE_DRIVER' => 'file', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'cookie', 'BROADCAST_CONNECTION' => 'log', 'MAIL_MAILER' => 'array'],
    ],
    'none, where config/ decides' => [
        '',
        ['QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file', 'BROADCAST_CONNECTION' => 'null', 'MAIL_MAILER' => 'log'],
    ],
]);

it('leaves no way to production\'s Redis', function (string $live, array $expected) {
    [, , $env] = besideLive($live);

    expect(array_intersect_key($env->all(), $expected))->toBe($expected);
})->with([
    'a host' => ["REDIS_HOST=127.0.0.1\nREDIS_PASSWORD=live\nREDIS_DB=3\n", ['REDIS_HOST' => ProductionServices::NO_REDIS, 'REDIS_PASSWORD' => '', 'REDIS_DB' => '3']],
    'no host, which means this machine' => ['', ['REDIS_HOST' => ProductionServices::NO_REDIS]],
    'a URL, and a second connection' => ["REDIS_URL=redis://127.0.0.1:6379\nCACHE_REDIS_HOST=10.0.0.5\n", ['REDIS_URL' => '', 'CACHE_REDIS_HOST' => ProductionServices::NO_REDIS, 'REDIS_HOST' => ProductionServices::NO_REDIS]],
]);

it('empties what looks like a credential, and prints its name but never its value', function (string $line) {
    [, , $env, $output] = besideLive("{$line}\n");
    [$key, $value] = explode('=', $line, 2);

    expect($env->get($key))->toBe('')
        ->and($output)->toContain("emptied production's credentials: {$key}\n")
        ->and($output)->not->toContain(trim($value, '"'));
})->with([
    'STRIPE_SECRET=sk_live_1', 'OPENAI_API_KEY=sk-live-2', 'OPENAI_APIKEY=sk-live-3', 'CHAT_BOT_TOKEN=123:live', 'SHOP_API_TOKENS=one-live,two-live',
    'ERROR_LARAVEL_DSN=https://live@errors.example.com/1', 'LOG_SLACK_WEBHOOK_URL=https://hooks.example.com/live', 'MAIL_PASSWORD=mail-live',
    'DASHBOARD_PASSWORD_HASH="$2y$04$live"', 'SITE_SESSION_COOKIE=uid-live', 'GOOGLE_APPLICATION_CREDENTIALS=/etc/live.json', 'PIN_PASSWORD=123456987',
    'DB_REPORTS_PASSWORD=reports-live', 'FEED_URL=https://feed.example.com/rss?passkey=live', 'RSS_URL=https://feed.example.com/all/0a1b2c3d4e5f60718293a4b5live', 'PROXY=http://user:live@proxy.example.com',
]);

it('leaves settings that only sound like a credential', function (string $line) {
    [, , $env, $output] = besideLive("{$line}\n");
    [$key, $value] = explode('=', $line, 2);

    expect($env->get($key))->toBe($value)
        ->and($output)->not->toContain($key);
})->with([
    'MAX_TOKENS=4096', 'TOKEN_TTL=60', 'SESSION_SECURE_COOKIE=true', 'SESSION_COOKIE=shop_session', 'REDIS_PASSWORD=null', 'KEYCLOAK_REALM=shop',
    'GOOGLE_CLIENT_ID=shop-client', 'SHOP_URL=https://shop.example.com/a?page=2', 'DOCS_URL=https://docs.example.com/how-to-set-up-a-worktree-in-2026', 'STRIPE_SECRET=',
]);

it('gives an S3 client a key pair that is not valid, since an empty one makes it look for others', function () {
    [, , $env] = besideLive("AWS_ACCESS_KEY_ID=AKIALIVE\nAWS_SECRET_ACCESS_KEY=live\nAWS_BUCKET=shop\n");

    expect($env->get('AWS_ACCESS_KEY_ID'))->toBe(ProductionServices::NO_CREDENTIAL)
        ->and($env->get('AWS_SECRET_ACCESS_KEY'))->toBe(ProductionServices::NO_CREDENTIAL)
        ->and($env->get('AWS_BUCKET'))->toBe('shop');
});

it('empties a private key that runs over several lines, whole', function () {
    [, $worktree, $env] = besideLive("SIGNING_KEY=\"-----BEGIN PRIVATE KEY-----\nTGl2ZQ==\nbGl2ZQ==\n-----END PRIVATE KEY-----\"\nAFTER=here\n");

    expect($env->get('SIGNING_KEY'))->toBe('')
        ->and($env->get('AFTER'))->toBe('here')
        ->and(file_get_contents("{$worktree}/.env"))->toContain("SIGNING_KEY=\nAFTER=here\n");
});

it('keeps the database login', function () {
    expect(besideLive('')[2]->get('DB_PASSWORD'))->toBe('db-login');
});

it('keeps the login of a connection with a name of its own', function () {
    $project = project();
    $project->write('config/database.php', "<?php\n\nreturn ['connections' => ['gold' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => env('GOLD_DATABASE'), 'password' => env('GOLD_PASSWORD')]]];\n");
    $project->write('.env', "APP_ENV=production\nDB_CONNECTION=gold\nGOLD_DATABASE=shop\nGOLD_PASSWORD=db-login\nSILVER_PASSWORD=live\n");
    FakeServer::start('8.4.9');

    lwt(['add', 'feat/x', '-n'], $project->path);

    expect(file_get_contents("{$project->root}/app-x/.env"))->toContain("GOLD_PASSWORD=db-login\nSILVER_PASSWORD=\n");
});

it('makes an APP_KEY of its own, as long as production\'s', function (string $live, int $bytes) {
    [, $worktree, $env, $output] = besideLive("APP_KEY={$live}\n");
    $key = (string) $env->get('APP_KEY');

    expect($key)->toStartWith('base64:')->not->toBe($live)
        ->and(strlen((string) base64_decode(substr($key, 7))))->toBe($bytes)
        ->and(file_get_contents("{$worktree}/.env"))->toContain("\nAPP_KEY={$key}\n")
        ->and($output)->not->toContain($live)
        ->and($output)->not->toContain($key);
})->with(['AES-256' => [LIVE_KEY, 32], 'AES-128' => ['base64:MDEyMzQ1Njc4OWFiY2RlZg==', 16]]);

it('keeps production\'s APP_KEY with a copy of its data, also when set up again', function () {
    [, $worktree, $env, $output] = besideLive('APP_KEY='.LIVE_KEY."\nAPP_PREVIOUS_KEYS=base64:b2xk\nSTRIPE_SECRET=live\n", ['--db=copy']);
    $before = file_get_contents("{$worktree}/.env");
    [$code] = lwt(['setup', '-n'], $worktree);

    expect($env->get('APP_KEY'))->toBe(LIVE_KEY)
        ->and($env->get('APP_PREVIOUS_KEYS'))->toBe('base64:b2xk')
        ->and($env->get('STRIPE_SECRET'))->toBe('')
        ->and($output)->toContain('the copied data may be encrypted with it')
        ->and($code)->toBe(0)
        ->and(file_get_contents("{$worktree}/.env"))->toBe($before);
});

it('makes a new APP_KEY for a new empty database', function () {
    [, $worktree, $env] = besideLive('APP_KEY='.LIVE_KEY."\n", ['--db=empty']);
    $before = file_get_contents("{$worktree}/.env");
    lwt(['setup', '-n'], $worktree);

    expect($env->get('APP_KEY'))->not->toBe(LIVE_KEY)
        ->and(file_get_contents("{$worktree}/.env"))->toBe($before);
});

it('repairs a worktree that is already there, and changes nothing the second time', function () {
    $project = project();
    $live = "DB_CONNECTION=pgsql\nDB_DATABASE=shop\nQUEUE_CONNECTION=redis\nREDIS_HOST=127.0.0.1\nSTRIPE_SECRET=live\nMAP_KEY=live\nAPP_KEY=".LIVE_KEY."\n";
    $project->write('.env', "APP_ENV=production\n{$live}");
    FakeServer::start('99.1');
    $worktree = $project->worktree('feat/x');
    // As the version before this one left it, with a test key someone set since.
    $project->write('.env', "APP_ENV=local\n".str_replace(['DB_DATABASE=shop', 'MAP_KEY=live'], ['DB_DATABASE=shop_x', 'MAP_KEY=test'], $live), $worktree);
    $project->write('bootstrap/cache/config.php', '<?php return [];', $worktree);

    [$code, $output] = lwt(['setup', '-n'], $worktree);
    $repaired = (string) file_get_contents("{$worktree}/.env");
    [, $again] = lwt(['setup', '-n'], $worktree);

    expect($code)->toBe(0)
        ->and($repaired)->toContain("DB_DATABASE=shop_x\nQUEUE_CONNECTION=sync\nREDIS_HOST=no-redis-in-this-worktree.invalid\nSTRIPE_SECRET=\nMAP_KEY=test\n")
        ->and($repaired)->not->toContain(LIVE_KEY)
        ->and($output)->toContain('changed: QUEUE_CONNECTION')
        ->and($output)->toContain('bootstrap/cache/config.php — removed')
        ->and(file_get_contents("{$worktree}/.env"))->toBe($repaired)
        ->and($again)->not->toContain('services, so changed')
        ->and($again)->not->toContain('emptied');
});

it('keeps what --keep names, remembers it, and lets go of it again', function () {
    [, $worktree, $env, $output] = besideLive("STRIPE_SECRET=live\nAWS_ACCESS_KEY_ID=AKIALIVE\nAWS_SECRET_ACCESS_KEY=live\nMAP_KEY=live\n", ['--keep=AWS_*,MAP_KEY,TYPO']);
    $read = fn (string $key) => EnvFile::read("{$worktree}/.env")->get($key);

    expect($env->get('STRIPE_SECRET'))->toBe('')
        ->and($env->get('AWS_ACCESS_KEY_ID'))->toBe('AKIALIVE')
        ->and($env->get('MAP_KEY'))->toBe('live')
        ->and($output)->toContain('Still production\'s, as --keep asked: AWS_*, MAP_KEY, TYPO')
        ->and($output)->toContain('--keep names nothing lwt would have changed: TYPO');

    lwt(['setup', '-n'], $worktree);
    expect($read('MAP_KEY'))->toBe('live');

    lwt(['setup', '-n', '--keep=STRIPE_SECRET,REDIS_HOST'], $worktree);
    expect($read('STRIPE_SECRET'))->toBe('live')
        ->and($read('REDIS_HOST'))->toBeNull()
        ->and($read('MAP_KEY'))->toBe('');

    lwt(['setup', '-n', '--keep='], $worktree);
    expect($read('STRIPE_SECRET'))->toBe('')
        ->and($read('REDIS_HOST'))->toBe(ProductionServices::NO_REDIS);
});

it('warns about paths outside the worktree, and leaves them', function () {
    $project = project();
    $real = "{$project->root}/real";
    mkdir($real);
    $program = tools("{$project->root}/bin", ['ffmpeg' => 'exit 0']).'/ffmpeg';
    $env = "WORK_DIR={$real}\nMEDIA_DIRS=storage/a:{$real}/b\nHOME_DIR=~/anything\nFFMPEG={$program}\nLOGIN_PATH=/no-such-folder/login\nSESSION_PATH=/\nOWN_DIR={$project->root}/app-x/storage\n";
    $project->write('.env', "APP_ENV=production\nDB_CONNECTION=sqlite\n{$env}");

    [$code, $output] = lwt(['add', 'feat/x', '-n'], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain("does it for real: WORK_DIR, MEDIA_DIRS, HOME_DIR\n")
        ->and(file_get_contents("{$project->root}/app-x/.env"))->toContain($env);
});

it('changes nothing, and says nothing, where the main checkout is not production', function (string $app) {
    $env = "APP_ENV={$app}\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=keeper\nDB_PASSWORD=db-login\n";
    $services = 'APP_KEY='.LIVE_KEY."\nQUEUE_CONNECTION=redis\nCACHE_DRIVER=redis\nREDIS_HOST=127.0.0.1\nREDIS_URL=redis://u:p@127.0.0.1\nMAIL_MAILER=smtp\nSTRIPE_SECRET=live\nWORK_DIR=/tmp\n"
        ."AWS_ACCESS_KEY_ID=AKIALIVE\nSIGNING_KEY=\"-----BEGIN PRIVATE KEY-----\nTGl2ZQ==\n-----END PRIVATE KEY-----\"\n";

    [$project, $worktree, , $output] = besideLive($services, app: $app);
    [, $again] = lwt(['setup', '-n', '--keep=STRIPE_SECRET'], $worktree);

    expect(file_get_contents("{$worktree}/.env"))->toBe($env.$services)
        ->and(file_get_contents("{$project->path}/.env"))->toBe($env.$services)
        ->and($output.$again)->not->toMatch('/production|--keep|outside this worktree/')
        ->and($output)->toContain('shared with the main checkout');
})->with(['local', 'staging', 'testing']);

it('changes only what it is asked to in a development .env', function () {
    [$project, $worktree] = besideLive("APP_URL=http://shop.test\nSTRIPE_SECRET=live\nREDIS_HOST=127.0.0.1\n", ['--url=http://x.test', '--db=empty'], 'local');
    $main = (string) file_get_contents("{$project->path}/.env");

    expect(file_get_contents("{$worktree}/.env"))->toBe(str_replace(['DB_DATABASE=shop', 'http://shop.test'], ['DB_DATABASE=shop_x', 'http://x.test'], $main));
});
