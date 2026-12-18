<?php

declare(strict_types=1);

$autoload = defined('BASE_PATH') ? BASE_PATH . '/vendor/autoload.php' : dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
}
require $autoload;

// Module classes, also when the module is symlinked into a project.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Clesson\\MCPElemental\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

// Page and PageController only if no project provides them (standalone run).
spl_autoload_register(static function (string $class): void {
    $path = __DIR__ . '/stubs/' . $class . '.php';
    if (in_array($class, ['Page', 'PageController'], true) && is_file($path)) {
        require_once $path;
    }
});

require dirname($autoload) . '/silverstripe/framework/tests/bootstrap.php';
