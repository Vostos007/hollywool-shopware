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
$modern = method_exists($m, 'fillMissingSpecs');
$propertySpecs = [];
$rawFields = [];
$prepare = function (array $row) use ($m, $db, $class, $modern, &$propertySpecs, &$rawFields): array {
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
    $props = $m->loadSpecsFromPropertyGroups($id);
    $propertySpecs[] = $props;
    $rawFields[] = $fields;
    // Capability, not revision: old findSubstitutes delegates to findSubstituteTiers,
    // whose source merge and candidate backfill differ from fillMissingSpecs.
    if ($modern) {
        $fields = $class->getMethod('fillMissingSpecs')->invoke($m, $fields, $props);
    } elseif (!isset($fields['hollywool_yarn_specs_composition'])
        || !isset($fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm'])
        || !isset($fields['hollywool_yarn_specs_gauge_stitches_max_per_10cm'])) {
        $fields = array_merge($props, $fields);
    }
    $fields['name'] = $row['name'];
    return $fields;
};

$prepared = array_map($prepare, $input);
$results = [];
foreach ($input as $i => $source) {
    $matches = [];
    foreach ($input as $j => $candidate) {
        if ($source['productNumber'] === $candidate['productNumber'] || $candidate['stock'] <= 0) {
            continue;
        }
        $candidateFields = $prepared[$j];
        if (!$modern) {
            // Reproduce the old grading loop on raw candidate fields, not the source merge.
            $candidateFields = $rawFields[$j];
            if ($m->extractInvariants($candidateFields) === null
                || ($m->computeYardage50g($prepared[$i]) > 0 && $m->computeYardage50g($candidateFields) <= 0)) {
                foreach ($propertySpecs[$j] as $key => $value) {
                    $current = $candidateFields[$key] ?? null;
                    if ($current === null || $current === '' || $current === 0 || $current === '0' || $current === 0.0) {
                        $candidateFields[$key] = $value;
                    }
                }
            }
        }
        $verdict = $m->classifyCandidate($prepared[$i], $candidateFields);
        if ($verdict !== null) {
            $matches[] = ['productNumber' => $candidate['productNumber'],
                'rank' => $modern ? $verdict['rank'] : $verdict['score'], 'specs' => $candidateFields];
        }
    }
    usort($matches, static fn(array $a, array $b) => ($a['rank'] <=> $b['rank'])
        ?: strcmp($a['productNumber'], $b['productNumber']));
    $results[] = ['source' => $source['productNumber'], 'conflicts' => $prepared[$i]['conflicts'] ?? [], 'specs' => $prepared[$i],
        'substitutes' => array_slice($matches, 0, 6)];
}
echo json_encode(['summary' => [
    'total' => count($input),
    'with_substitutes' => count(array_filter($results, static fn(array $row) => $row['substitutes'] !== [])),
    'historical_count' => null,
    'scope' => 'offline compatibility; fixture aggregate stock only',
], 'yarns' => $results], JSON_THROW_ON_ERROR);
}
