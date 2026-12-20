<?php declare(strict_types=1);

/**
 * Self-test for StrictNgramFieldQueryBuilder and StrictNgramQuery.
 *
 * Exercises the real Shopware 6.7 OpenSearch decorator chain
 * (StrictNgram -> Explain -> Nested -> Translated -> FieldQueryBuilder)
 * when vendor autoload is available, and verifies:
 *  - Without StrictNgramFieldQueryBuilder, `.ngram` emits a single `match` clause.
 *  - With StrictNgramFieldQueryBuilder, `.ngram` is rewritten to `bool.must` of exact
 *    `term` queries for every sliding `min_gram` gram (top-level, translated, and nested).
 *  - Fuzzy (`AUTO:5,10` + `prefix_length`), exact, and prefix clauses for real typos like
 *    `semiprecous` remain completely intact.
 *  - ExplainFieldQueryBuilder still observes NestedQuery and attaches `inner_hits` + `_name`.
 *  - Null inner results pass through cleanly.
 *
 * Run: php tests/Unit/Search/StrictNgramFieldQueryBuilderSelfTest.php
 *      exit 0 ok, 1 failed, 77 no Shopware vendor autoload.
 */

use OpenSearchDSL\BuilderInterface;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Elasticsearch\AbstractFieldQueryBuilder;
use Shopware\Elasticsearch\ExplainFieldQueryBuilder;
use Shopware\Elasticsearch\FieldQueryBuilder;
use Shopware\Elasticsearch\NestedFieldQueryBuilder;
use Shopware\Elasticsearch\Product\SearchFieldConfig;
use Shopware\Elasticsearch\ResolvedField;
use Shopware\Elasticsearch\TranslatedFieldQueryBuilder;
use Shopware\Elasticsearch\TranslatedResolvedField;

function check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$autoload = getenv('SHOPWARE_VENDOR_AUTOLOAD') ?: '/var/lib/orca/Dev/shopware-update-stand-1010/shop/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "SKIP: no Shopware vendor autoload at {$autoload}\n");
    exit(77);
}
require $autoload;

$pluginRoot = dirname(__DIR__, 3);
require_once $pluginRoot . '/src/Search/StrictNgramQuery.php';
require_once $pluginRoot . '/src/Search/StrictNgramFieldQueryBuilder.php';

use Hollywool\Perf\Search\StrictNgramFieldQueryBuilder;

$context = Context::createDefaultContext();
$langId = $context->getLanguageId();
$nameField = new ResolvedField(new StringField('name', 'name'), null);
$nameConfig = new SearchFieldConfig('name', 700, true, false, true, false);

$base = new FieldQueryBuilder();

// 1. Negative check: core FieldQueryBuilder emits `match` on `.ngram` (same-position OR in Lucene)
$rawQuery = $base->build($nameField, 'zzqvnotfound', $nameConfig, $context);
check($rawQuery !== null, 'base FieldQueryBuilder returns a query');
$rawArray = $rawQuery->toArray();
$hasRawNgramMatch = false;
foreach ($rawArray['dis_max']['queries'] ?? [] as $q) {
    if (isset($q['match']['name.ngram'])) {
        $hasRawNgramMatch = true;
    }
}
check($hasRawNgramMatch, 'base query contains raw match on name.ngram');

// 2. Full chain: StrictNgram(50) -> Explain(100) -> Nested(200) -> Translated(300) -> FieldQueryBuilder
$storage = new class extends AbstractKeyValueStorage {
    public function has(string $key): bool { return false; }
    public function get(string $key, mixed $default = null): mixed { return $default; }
    public function set(string $key, mixed $value): void {}
    public function remove(string $key): void {}
};
$decorated = new StrictNgramFieldQueryBuilder(
    new ExplainFieldQueryBuilder(
        new NestedFieldQueryBuilder(
            new TranslatedFieldQueryBuilder($base, $storage)
        )
    ),
    4
);

$strictQuery = $decorated->build($nameField, 'zzqvnotfound', $nameConfig, $context);
check($strictQuery !== null, 'decorated builder returns a query');
$strictArray = $strictQuery->toArray();

$strictNgramBool = null;
$fuzzyClause = null;
$exactClause = null;
$prefixClause = null;
foreach ($strictArray['dis_max']['queries'] ?? [] as $q) {
    check(!isset($q['match']['name.ngram']), 'no raw match on name.ngram remains');
    if (isset($q['bool']['must'])) {
        $strictNgramBool = $q['bool'];
    }
    if (isset($q['match']['name.search'])) {
        $m = $q['match']['name.search'];
        if (($m['fuzziness'] ?? null) === 0) {
            $exactClause = $m;
        } else {
            $fuzzyClause = $m;
        }
    }
    if (isset($q['match_bool_prefix']['name.search'])) {
        $prefixClause = $q['match_bool_prefix']['name.search'];
    }
}
check($strictNgramBool !== null, 'name.ngram rewritten to bool.must');
$mustTerms = array_map(static fn (array $c): string => (string) ($c['term']['name.ngram']['value'] ?? ''), $strictNgramBool['must']);
check($mustTerms === ['zzqv', 'zqvn', 'qvno', 'vnot', 'notf', 'otfo', 'tfou', 'foun', 'ound'], 'all 9 sliding 4-grams required via bool.must');
check(($strictNgramBool['boost'] ?? null) === 0.4, 'name.ngram preserves boost=0.4');
check($exactClause !== null && ($exactClause['fuzziness'] ?? null) === 0, 'exact match clause preserved');
check($prefixClause !== null, 'prefix match clause preserved');
check($fuzzyClause !== null && ($fuzzyClause['fuzziness'] ?? null) === 'AUTO:5,10', 'fuzzy AUTO:5,10 preserved');

// 3. Real typo (`semiprecous`) keeps fuzzy AUTO:5,10 + prefix_length=3 so Semiprecious still matches
$typoQuery = $decorated->build($nameField, 'semiprecous', $nameConfig, $context);
check($typoQuery !== null, 'semiprecous produces a query');
$typoArray = $typoQuery->toArray();
$typoFuzzy = null;
$typoNgramBool = null;
foreach ($typoArray['dis_max']['queries'] ?? [] as $q) {
    if (isset($q['match']['name.search']) && ($q['match']['name.search']['fuzziness'] ?? null) !== 0) {
        $typoFuzzy = $q['match']['name.search'];
    }
    if (isset($q['bool']['must'])) {
        $typoNgramBool = $q['bool'];
    }
}
check($typoFuzzy !== null && ($typoFuzzy['fuzziness'] ?? null) === 'AUTO:5,10' && ($typoFuzzy['prefix_length'] ?? null) === 3, 'semiprecous retains fuzzy AUTO:5,10 with prefix_length=3');
check($typoNgramBool !== null && \count($typoNgramBool['must']) === 8, 'semiprecous .ngram requires all 8 sliding 4-grams');

// 4. Translated + nested field (`properties.name`) + ELASTICSEARCH_EXPLAIN_MODE:
//    ExplainFieldQueryBuilder must still see NestedQuery and add inner_hits/_name,
//    AND translated nested `.ngram` (`properties.name.<langId>.ngram`) must be rewritten to bool.must.
$explainCtx = Context::createDefaultContext();
$explainCtx->addState(Context::ELASTICSEARCH_EXPLAIN_MODE);
$translatedNestedField = new TranslatedResolvedField(
    new StringField('name', 'name'),
    new TranslatedField('name'),
    'properties'
);
$nestedConfig = new SearchFieldConfig('properties.name', 300, true, false, true, false);
$nestedQuery = $decorated->build($translatedNestedField, 'zzqvnotfound', $nestedConfig, $explainCtx);
check($nestedQuery !== null, 'translated nested field returns query');
$nestedArray = $nestedQuery->toArray();
check(isset($nestedArray['nested']['inner_hits']), 'ExplainFieldQueryBuilder attached inner_hits to NestedQuery');
check(isset($nestedArray['nested']['_name']), 'ExplainFieldQueryBuilder attached _name to NestedQuery');

$expectedNgramField = 'properties.name.' . $langId . '.ngram';
$foundTranslatedNgram = false;
$walk = static function (array $node) use (&$walk, &$foundTranslatedNgram, $expectedNgramField): void {
    if (isset($node['match'][$expectedNgramField])) {
        check(false, "raw match on {$expectedNgramField} must not remain");
    }
    if (isset($node['bool']['must'][0]['term'][$expectedNgramField]['value'])) {
        $foundTranslatedNgram = true;
    }
    foreach ($node as $v) {
        if (\is_array($v)) {
            $walk($v);
        }
    }
};
$walk($nestedArray);
check($foundTranslatedNgram, "translated nested {$expectedNgramField} rewritten to bool.must term queries");

// 5. Null passthrough
$nullInner = new class extends AbstractFieldQueryBuilder {
    public function getDecorated(): AbstractFieldQueryBuilder
    {
        throw new \RuntimeException('unused');
    }

    public function build(ResolvedField $field, string $token, SearchFieldConfig $config, Context $context): ?BuilderInterface
    {
        return null;
    }
};
$nullDecorated = new StrictNgramFieldQueryBuilder($nullInner, 4);
check($nullDecorated->build($nameField, 'zzqvnotfound', $nameConfig, $context) === null, 'null inner result passes through cleanly');

echo "OK: StrictNgramFieldQueryBuilderSelfTest passed\n";
