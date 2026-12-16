<?php declare(strict_types=1);

// Offline boundary: exercise the actual matcher without a repository or a connection.
require_once $argv[1] ?? dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';

use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;

$matcher = (new ReflectionClass(YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();
$pairs = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($pairs as [$source, $candidate]) {
    $out[] = $matcher->classifyCandidate($source, $candidate);
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
