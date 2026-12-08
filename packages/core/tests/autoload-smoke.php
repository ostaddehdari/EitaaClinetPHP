<?php

declare(strict_types=1);

$loader = require dirname(__DIR__) . '/vendor/autoload.php';
$namespace = 'Ostaddehdari\\EitaaClient\\';
$sourceDirectories = $loader->getPrefixesPsr4()[$namespace] ?? [];

if (array_map('realpath', $sourceDirectories) !== [realpath(dirname(__DIR__) . '/src')]) {
    fwrite(STDERR, "Composer did not map the core namespace to src/.\n");
    exit(1);
}

echo "Core PSR-4 smoke test passed.\n";
