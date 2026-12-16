<?php declare(strict_types=1);
require dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';
require dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnClassifier.php';
$matcher = (new ReflectionClass(\Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();
$fields = [];
foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $key => $value) {
    $fields[$key === 'name' ? $key : 'hollywool_yarn_specs_' . $key] = $value;
}
echo json_encode((new \Hollywool\Perf\Storefront\YarnSubstitute\YarnClassifier($matcher))->classify($fields), JSON_THROW_ON_ERROR);
