<?php declare(strict_types=1);

/** Minimal PSR-4 autoloader for the vendored Twig engine (src only, no deps). */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Twig\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/vendor/twig/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// symfony/deprecation-contracts (twig's only dependency) is a single function.
if (!\function_exists('trigger_deprecation')) {
    function trigger_deprecation(string $package, string $version, string $message, ...$args): void
    {
        // deprecations are irrelevant for the render harness
    }
}
