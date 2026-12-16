<?php declare(strict_types=1);

namespace Hollywool\Perf\Search;

use OpenSearchDSL\BuilderInterface;

/**
 * Rewrites `.ngram` match clauses into a `bool.must` of exact `term` queries
 * for every sliding `$minGram`-length gram of the lowercased query token.
 *
 * Why `bool.must` of `term` instead of `match` with `operator: "and"`:
 * Shopware's `sw_ngram_analyzer` uses a `whitespace` tokenizer followed by an
 * `ngram` token filter (`NGramTokenFilter`), which places every gram from one
 * word at the SAME token position. OpenSearch treats same-position tokens as a
 * synonym disjunction (OR) even when `operator: "and"` is set, so `zzqvnotfound`
 * still matches `Bounding` on the single 4-gram `ound`. Emitting one `term`
 * clause per sliding gram inside `bool.must` bypasses query-time analysis and
 * requires all grams to exist in the `.ngram` inverted index.
 *
 * Exact, prefix, and fuzzy clauses on `.search` / `.exact` remain untouched.
 */
final class StrictNgramQuery implements BuilderInterface
{
    public function __construct(
        private readonly BuilderInterface $inner,
        private readonly int $minGram = 4,
    ) {
    }

    /**
     * @return array<mixed>
     */
    public function toArray(): array
    {
        return self::tightenNgramMatches($this->inner->toArray(), $this->minGram);
    }

    public function getType(): string
    {
        return $this->inner->getType();
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    public static function tightenNgramMatches(array $node, int $minGram = 4): array
    {
        if (isset($node['match']) && \is_array($node['match']) && \count($node['match']) === 1) {
            $fieldName = array_key_first($node['match']);
            $clause = $node['match'][$fieldName];

            if (\is_string($fieldName) && str_ends_with($fieldName, '.ngram')) {
                $rewritten = self::rewriteNgramMatch($fieldName, $clause, $minGram);
                if ($rewritten !== null) {
                    return $rewritten;
                }
            }

            return $node;
        }

        foreach ($node as $key => $value) {
            if (\is_array($value)) {
                $node[$key] = self::tightenNgramMatches($value, $minGram);
            }
        }

        return $node;
    }

    /**
     * @return array<mixed>|null
     */
    private static function rewriteNgramMatch(string $fieldName, mixed $clause, int $minGram): ?array
    {
        if ($minGram < 1) {
            return null;
        }

        $query = null;
        $boost = null;
        if (\is_array($clause)) {
            $query = isset($clause['query']) && \is_scalar($clause['query']) ? (string) $clause['query'] : null;
            if (isset($clause['boost']) && (\is_int($clause['boost']) || \is_float($clause['boost']))) {
                $boost = $clause['boost'];
            }
        } elseif (\is_scalar($clause)) {
            $query = (string) $clause;
        }

        if ($query === null) {
            return null;
        }

        $grams = self::extractGrams($query, $minGram);
        if ($grams === []) {
            return null;
        }

        $must = [];
        foreach ($grams as $gram) {
            $must[] = [
                'term' => [
                    $fieldName => ['value' => $gram],
                ],
            ];
        }

        $bool = ['must' => $must];
        if ($boost !== null) {
            $bool['boost'] = $boost;
        }

        return ['bool' => $bool];
    }

    /**
     * @return list<string>
     */
    public static function extractGrams(string $query, int $minGram = 4): array
    {
        if ($minGram < 1) {
            return [];
        }

        $words = preg_split('/\s+/u', mb_strtolower(trim($query), 'UTF-8'), -1, \PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return [];
        }

        $grams = [];
        foreach ($words as $word) {
            $len = mb_strlen($word, 'UTF-8');
            if ($len < $minGram) {
                continue;
            }
            for ($i = 0; $i <= $len - $minGram; ++$i) {
                $grams[] = mb_substr($word, $i, $minGram, 'UTF-8');
            }
        }

        return array_values(array_unique($grams));
    }
}
