<?php declare(strict_types=1);

namespace Hollywool\Perf\Search;

use OpenSearchDSL\BuilderInterface;
use Shopware\Core\Framework\Context;
use Shopware\Elasticsearch\AbstractFieldQueryBuilder;
use Shopware\Elasticsearch\Product\SearchFieldConfig;
use Shopware\Elasticsearch\ResolvedField;

/**
 * Decorates Shopware's OpenSearch FieldQueryBuilder chain (outermost, priority 50)
 * so `.ngram` match queries require all sliding `min_gram` terms via `bool.must`
 * of exact `term` queries, while preserving exact, prefix, fuzzy (`AUTO:5,10`),
 * and explain behavior.
 */
final class StrictNgramFieldQueryBuilder extends AbstractFieldQueryBuilder
{
    public function __construct(
        private readonly AbstractFieldQueryBuilder $inner,
        private readonly int $minGram = 4,
    ) {
    }

    public function getDecorated(): AbstractFieldQueryBuilder
    {
        return $this->inner;
    }

    public function build(
        ResolvedField $field,
        string $token,
        SearchFieldConfig $config,
        Context $context,
    ): ?BuilderInterface {
        $query = $this->inner->build($field, $token, $config, $context);

        if ($query === null) {
            return null;
        }

        return new StrictNgramQuery($query, $this->minGram);
    }
}
