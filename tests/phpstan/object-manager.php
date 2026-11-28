<?php

declare(strict_types=1);

// Lets phpstan-doctrine read the real ORM mappings (DQL / repository checks).
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/../../vendor/autoload.php';

new Dotenv()->bootEnv(__DIR__.'/../../.env');

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
