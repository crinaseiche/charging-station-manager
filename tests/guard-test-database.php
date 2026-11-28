<?php

declare(strict_types=1);

// Safety guard for `composer db:migrate-check`, which DROPS and recreates the test database.
// It aborts (exit code 1) unless the database the test environment resolves to is clearly
// a test database, so a configuration mistake can never drop the development database.
// It only reads configuration; no database connection is opened.

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env', 'test');

$kernel = new Kernel('test', true);
$kernel->boot();

$params = $kernel->getContainer()->get('doctrine')->getConnection()->getParams();
$name = $params['dbname'] ?? '';

if (!is_string($name) || !str_ends_with($name, '_test')) {
    fwrite(STDERR, sprintf("ABORT: refusing to drop database \"%s\": its name does not end with \"_test\".\n", is_string($name) ? $name : '?'));
    exit(1);
}

fwrite(STDOUT, sprintf("Guard OK: the database to be dropped and recreated is \"%s\".\n", $name));
