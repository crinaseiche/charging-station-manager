<?php

declare(strict_types=1);

// Used only by PHPStan (phpstan-doctrine) to read the Doctrine mapping of the entities.
// It boots the kernel in the test environment; no database connection is opened.

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env', 'test');

$kernel = new Kernel('test', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
