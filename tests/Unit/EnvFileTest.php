<?php

use Phattarachai\WorktreePrompt\EnvFile;
use Phattarachai\WorktreePrompt\Tests\TestProject;

it('reads quoted, commented and exported values', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "# app\nAPP_NAME=\"My App\"\nexport DB_HOST=127.0.0.1\nDB_DATABASE=shop # local\nMAIL_FROM='a@b.test'\nEMPTY=\n");

    $env = EnvFile::read($file);

    expect($env->get('APP_NAME'))->toBe('My App')
        ->and($env->get('DB_HOST'))->toBe('127.0.0.1')
        ->and($env->get('DB_DATABASE'))->toBe('shop')
        ->and($env->get('MAIL_FROM'))->toBe('a@b.test')
        ->and($env->get('EMPTY'))->toBe('')
        ->and($env->get('MISSING'))->toBeNull();

    unlink($file);
});

it('changes one line and keeps every other line as it was', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "# app\nAPP_URL=http://shop.test\nDB_DATABASE=shop # local\n");

    EnvFile::read($file)->set('DB_DATABASE', 'shop_login')->set('APP_NAME', 'Shop Login')->save();

    expect(file_get_contents($file))->toBe("# app\nAPP_URL=http://shop.test\nDB_DATABASE=shop_login\nAPP_NAME=\"Shop Login\"\n");

    unlink($file);
});

it('changes the last of two lines with the same key, the one that counts', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "DB_DATABASE=old\nDB_DATABASE=shop\n");

    $env = EnvFile::read($file)->set('DB_DATABASE', 'shop_login');

    expect($env->get('DB_DATABASE'))->toBe('shop_login');

    unlink($file);
});

it('reads and replaces a quoted value of several lines as one', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "KEY=\"one\nTWO=\nthree\"\nOPEN=\"never closed\nNEXT=1\n");

    $env = EnvFile::read($file);

    expect($env->all())->toBe(['KEY' => "one\nTWO=\nthree", 'OPEN' => '"never closed', 'NEXT' => '1'])
        ->and($env->set('KEY', "four\nfive")->get('KEY'))->toBe("four\nfive")
        ->and($env->set('KEY', '')->remove('OPEN')->all())->toBe(['KEY' => '', 'NEXT' => '1']);

    unlink($file);
});

it('refuses to save through a symlink', function () {
    $project = project();
    symlink("{$project->path}/.env", "{$project->root}/linked.env");

    EnvFile::read("{$project->root}/linked.env")->set('APP_URL', 'http://other.test')->save();
})->throws(RuntimeException::class, 'is a symlink');

afterEach(fn () => TestProject::cleanUp());
