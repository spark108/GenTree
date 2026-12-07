<?php

declare(strict_types=1);

$path = GenTree\Database::path();
$directory = dirname($path);
if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
    throw new RuntimeException('Не удалось создать каталог базы данных.');
}

return [
    'paths' => [
        'migrations' => __DIR__ . '/db/migrations',
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'local',
        'local' => [
            'adapter' => 'sqlite',
            'name' => $path,
            'suffix' => '',
        ],
    ],
];
