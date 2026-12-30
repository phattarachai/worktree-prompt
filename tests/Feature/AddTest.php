<?php

use Laravel\Prompts\Key;
use Phattarachai\WorktreePrompt\Result;
use Phattarachai\WorktreePrompt\Tests\FakeRunner;
use Phattarachai\WorktreePrompt\Tests\TestProject;

it('branches from origin/main with --no-track, beside the main checkout, and sets it up', function () {
    $project = project();

    [$code, $output] = lwt(['add', 'fix/login-redirect', '-n'], $project->path);
    $path = "{$project->root}/app-login-redirect";

    expect($code)->toBe(0)
        ->and($output)->toContain('git worktree add --no-track -b fix/login-redirect')
        ->and($output)->toContain('new branch fix/login-redirect from origin/main')
        ->and(TestProject::exec($path, ['git', 'symbolic-ref', '--short', 'HEAD']))->toBe('fix/login-redirect')
        ->and(TestProject::exec($path, ['git', 'for-each-ref', '--format=%(upstream)', 'refs/heads/fix/login-redirect']))->toBe('')
        ->and(is_file("{$path}/vendor/autoload.php"))->toBeTrue()
        ->and(is_file("{$path}/.env"))->toBeTrue()
        ->and($output)->toContain('cd '.str_replace(getenv('HOME').'/', '~/', $path));
});

it('fetches first, and checks out a branch that only exists on origin tracking it', function () {
    $project = project();
    $project->pushFromElsewhere('feat/export', 'export.txt', "pdf\n");

    [$code, $output] = lwt(['add', 'feat/export', '-n', "--path={$project->root}/export"], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain('git fetch --all --prune')
        ->and($output)->toContain('feat/export, tracking origin/feat/export')
        ->and(file_get_contents("{$project->root}/export/export.txt"))->toBe("pdf\n")
        ->and(TestProject::exec($project->path, ['git', 'for-each-ref', '--format=%(upstream:short)', 'refs/heads/feat/export']))->toBe('origin/feat/export');
});

it('branches from the --base given', function () {
    $project = project();
    $project->pushFromElsewhere('develop', 'develop.txt', "dev\n");

    [$code] = lwt(['add', 'feat/on-develop', '-n', '--base=origin/develop'], $project->path);

    expect($code)->toBe(0)
        ->and(file_exists("{$project->root}/app-on-develop/develop.txt"))->toBeTrue();
});

it('branches from origin when another remote sorts before it, with or without origin/HEAD', function (bool $hasOriginHead) {
    $project = project();
    $project->olderRemote('gitlab');
    $project->git('remote', 'set-head', 'gitlab', 'main');
    $hasOriginHead || $project->git('remote', 'set-head', 'origin', '--delete');

    [$code, $output] = lwt(['add', 'feat/two-remotes', '-n', '--no-fetch'], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain('new branch feat/two-remotes from origin/main')
        ->and(file_exists("{$project->root}/app-two-remotes/current.txt"))->toBeTrue();
})->with(['origin/HEAD set' => true, 'no origin/HEAD' => false]);

it('does not branch from another remote when the default branch of origin is unknown', function () {
    $project = project();
    $project->olderRemote('gitlab');
    $project->git('push', '--quiet', 'origin', 'main:develop');
    $project->git('remote', 'set-head', 'origin', '--delete');
    $project->git('update-ref', '-d', 'refs/remotes/origin/main');

    [$code, $output] = lwt(['add', 'feat/unknown-default', '-n', '--no-fetch'], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain('new branch feat/unknown-default from main')
        ->and(file_exists("{$project->root}/app-unknown-default/current.txt"))->toBeTrue();
});

it('branches from the only remote there is, whatever its name', function () {
    $project = project();
    $project->git('remote', 'rename', 'origin', 'upstream');

    [$code, $output] = lwt(['add', 'feat/no-origin', '-n', '--no-fetch'], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain('new branch feat/no-origin from upstream/main');
});

it('tracks origin for a branch that several remotes have', function () {
    $project = project();
    $project->olderRemote('gitlab');
    $project->git('push', '--quiet', 'gitlab', 'main:feat/shared');
    $project->git('push', '--quiet', 'origin', 'main:feat/shared');

    [$code, $output] = lwt(['add', 'feat/shared', '-n', '--no-fetch'], $project->path);

    expect($code)->toBe(0)
        ->and($output)->toContain('feat/shared, tracking origin/feat/shared');
});

it('refuses a branch checked out in another worktree, and a folder that is in use', function () {
    $project = project();
    $project->worktree('feat/busy');
    mkdir("{$project->root}/taken");
    file_put_contents("{$project->root}/taken/file", 'x');

    [$busy, $busyOutput] = lwt(['add', 'feat/busy', '-n'], $project->path);
    [$taken, $takenOutput] = lwt(['add', 'feat/new', '-n', "--path={$project->root}/taken"], $project->path);

    expect($busy)->toBe(1)
        ->and($busyOutput)->toContain('already checked out at')
        ->and($taken)->toBe(1)
        ->and($takenOutput)->toContain('already exists and isn\'t empty');
});

it('warns about a failing post-checkout hook, sets the worktree up anyway and exits 0', function () {
    $project = project();
    $project->postCheckoutHook(3);

    [$code, $output] = lwt(['add', 'feat/hooked', '-n'], $project->path);
    $path = "{$project->root}/app-hooked";

    expect($code)->toBe(0)
        ->and($output)->toContain('sync: hook went wrong')
        ->and($output)->toContain('! The post-checkout hook failed (exit 3)')
        ->and($output)->toContain('new branch feat/hooked from origin/main')
        ->and(is_file("{$path}/vendor/autoload.php"))->toBeTrue()
        ->and(is_file("{$path}/.env"))->toBeTrue();
});

it('still exits non-zero when the setup after a failing hook fails', function () {
    $project = project();
    $project->postCheckoutHook(3);
    $runner = new FakeRunner(fakes: ['composer' => fn () => new Result(1, '', 'composer went wrong')]);

    [$code, $output] = lwt(['add', 'feat/hooked', '-n', '--vendor=install'], $project->path, $runner);

    expect($code)->toBe(1)
        ->and($output)->toContain('! The post-checkout hook failed (exit 3)')
        ->and($output)->toContain('composer install failed');
});

it('does not take a real git worktree add failure for a hook failure', function () {
    $project = project();
    $project->write('.gitattributes', "README.md filter=broken\n");
    $project->git('add', '--all');
    $project->git('commit', '--quiet', '-m', 'Filter');
    $project->git('push', '--quiet', 'origin', 'main');
    $project->git('config', 'filter.broken.smudge', 'false');
    $project->git('config', 'filter.broken.required', 'true');
    $project->postCheckoutHook(3);

    [$code, $output] = lwt(['add', 'feat/broken', '-n', '--no-fetch'], $project->path);

    expect($code)->not->toBe(0)
        ->and($output)->not->toContain('post-checkout')
        ->and(is_dir("{$project->root}/app-broken"))->toBeFalse();
});

it('needs a branch name without a terminal', function () {
    $project = project();

    [$code, $output] = lwt(['add', '-n'], $project->path);

    expect($code)->toBe(1)->and($output)->toContain('lwt add <branch>');
});

it('asks for the branch, base, folder and setup when there is a terminal', function () {
    $project = project();

    answer([
        'fix/typo', Key::ENTER,     // Branch
        Key::ENTER,                 // Branch from: origin/main
        Key::ENTER,                 // Folder: ../app-typo
        Key::ENTER,                 // Database: shared
        Key::ENTER,                 // APP_URL: http://app-typo.test
        Key::ENTER,                 // node_modules: skip
    ]);

    [$code, $output] = lwt(['add', '--no-fetch'], $project->path);
    $path = "{$project->root}/app-typo";

    expect($code)->toBe(0)
        ->and($output)->toContain('new branch fix/typo from origin/main')
        ->and(file_get_contents("{$path}/.env"))->toContain('APP_URL=http://app-typo.test')
        ->and(file_get_contents("{$path}/.env"))->toContain('SESSION_DOMAIN=app-typo.test');
});
