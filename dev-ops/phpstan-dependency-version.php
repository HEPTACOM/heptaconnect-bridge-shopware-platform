<?php

declare(strict_types=1);

$installed = \json_decode((string) \file_get_contents(__DIR__ . '/../vendor/composer/installed.json'), true);
$versions = [];

foreach ($installed['packages'] ?? $installed as $package) {
    $versions[$package['name']] = $package['version_normalized'];
}

$ignoreErrors = [];

if (\version_compare($versions['monolog/monolog'] ?? '0', '2', '>=')) {
    // a level above every Monolog level lets the handler pass no record without verbose output
    $ignoreErrors[] = [
        'message' => '#^Parameter \#1 \$level of method Monolog\\\\Handler\\\\AbstractHandler::setLevel\(\) expects#',
        'path' => __DIR__ . '/../src/Support/CommandsPrintLogsSubscriber.php',
    ];
}

return [
    'parameters' => [
        'ignoreErrors' => $ignoreErrors,
    ],
];
