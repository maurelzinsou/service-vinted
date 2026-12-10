<?php
spl_autoload_register(function ($class) {
    $prefix = 'Vinted\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    $file = __DIR__ . '/' . $relative;
    if (file_exists($file)) {
        require $file;
        return;
    }

        // Compatibilite avec les namespaces historiques du dossier App.
    $legacyRoots = [
        'Vinted\\Migrations\\' => __DIR__ . '/App/Migrations/',
        'Vinted\\Controllers\\' => __DIR__ . '/App/Controllers/',
        'Vinted\\Middleware\\' => __DIR__ . '/App/Middleware/',
        'Vinted\\Notifications\\' => __DIR__ . '/App/Notifications/',
    ];

    foreach ($legacyRoots as $legacyPrefix => $baseDir) {
        if (!str_starts_with($class, $legacyPrefix)) {
            continue;
        }

        $legacyRelative = str_replace('\\', '/', substr($class, strlen($legacyPrefix))) . '.php';
        $file = $baseDir . $legacyRelative;
        if (file_exists($file)) {
            require $file;
            return;
        }
    }
});

include_once __DIR__ . '/config.php';
include_once __DIR__ . '/helpers.php';
include_once __DIR__ . '/../vendor/autoload.php';
