<?php declare(strict_types=1);
namespace Doctrine\DBAL {
    class Connection {
        public int $queries = 0;
        public array $rows = [];
        public function fetchAllAssociative($sql, $params): array {
            ++$this->queries;
            return $this->rows;
        }
    }
}
namespace {
require $argv[1] ?? dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';
$class = new ReflectionClass(\Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher::class);
$m = $class->newInstanceWithoutConstructor();
$db = new \Doctrine\DBAL\Connection();
$class->getProperty('connection')->setValue($m, $db);
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$prepare = function (array $row) use ($m, $db, $class): array {
    $id = md5(json_encode($row));
    $db->rows = [];
    foreach ($row['properties'] as $group => $values) {
        foreach ($values as $value) {
            $db->rows[] = ['product_id' => $id, 'group_name' => $group, 'option_value' => $value];
        }
    }
    $fields = [];
    foreach ($row['specs'] as $key => $value) {
        $fields['hollywool_yarn_specs_' . $key] = $value;
    }
    $fields = $class->getMethod('fillMissingSpecs')->invoke($m, $fields, $m->loadSpecsFromPropertyGroups($id));
    $fields['name'] = $row['name'];
    return $fields;
};
if (isset($input['pool'])) {
    $m->loadSpecsFromPropertyGroupsBatch($input['pool']);
    foreach ($input['pool'] as $id) { $m->loadSpecsFromPropertyGroups($id); }
    echo json_encode($db->queries);
} else {
    $out = [];
    foreach ($input as [$a, $b]) { $out[] = $m->classifyCandidate($prepare($a), $prepare($b)); }
    echo json_encode($out, JSON_THROW_ON_ERROR);
}
}
