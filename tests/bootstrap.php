<?php

declare(strict_types=1);

$autoload = getenv('HOFMATIC_AI_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
if (! is_file($autoload)) {
    throw new RuntimeException('Run Composer in the SDK or set HOFMATIC_AI_TEST_AUTOLOAD to a Laravel 13 vendor/autoload.php.');
}

require $autoload;
// A host project's optimized classmap can already contain an older release.
$loader = new Composer\Autoload\ClassLoader;
$loader->addPsr4('Hofmatic\\AI\\', dirname(__DIR__).'/src');
$loader->register(true);
