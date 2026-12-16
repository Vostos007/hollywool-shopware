<?php declare(strict_types=1);

namespace Hollywool\Perf\Search;

final class AttributeSearchDictionaryLoader
{
    private const FILES = [
        'brand.json',
        'category.json',
        'color.json',
        'material.json',
        'model.json',
        'purpose.json',
        'season.json',
        'weight.json',
    ];

    private const ALLOWED_FIELDS = [
        'categories.name',
        'manufacturer.name',
        'name',
        'options.name',
        'properties.name',
    ];

    private const MAX_RULES_PER_LOCALE = 500;
    private const MAX_TERMS_PER_GROUP = 16;
    private const MAX_TERM_BYTES = 120;

    public function __construct(private readonly string $directory)
    {
    }

    /** @return array<string, array<string, list<string>>> */
    public function load(): array
    {
        $rules = [];

        foreach (self::FILES as $file) {
            $path = $this->directory . '/' . $file;
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new \DomainException(sprintf('Cannot read attribute-search dictionary: %s', $file));
            }

            try {
                $dictionary = json_decode($contents, true, 32, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \DomainException(sprintf('Invalid attribute-search dictionary JSON: %s', $file), 0, $exception);
            }

            $field = $dictionary['field'] ?? null;
            if (
                !\is_array($dictionary)
                || ($dictionary['schema'] ?? null) !== 1
                || !\is_string($field)
                || !\in_array($field, self::ALLOWED_FIELDS, true)
                || !\is_array($dictionary['synonyms'] ?? null)
            ) {
                throw new \DomainException(sprintf('Invalid attribute-search dictionary schema: %s', $file));
            }

            foreach ($dictionary['synonyms'] as $locale => $groups) {
                if (!\is_string($locale) || preg_match('/^[a-z]{2,3}-[A-Z]{2}$/D', $locale) !== 1 || !\is_array($groups)) {
                    throw new \DomainException(sprintf('Invalid attribute-search locale in %s', $file));
                }

                foreach ($groups as $group) {
                    $rules[$field][$locale][] = $this->buildRule($group, $file, $locale);
                    if (\count($rules[$field][$locale]) > self::MAX_RULES_PER_LOCALE) {
                        throw new \DomainException(sprintf('Too many attribute-search rules for %s', $locale));
                    }
                }
            }
        }

        foreach ($rules as $field => $locales) {
            foreach ($locales as $locale => $localeRules) {
                $rules[$field][$locale] = array_values(array_unique($localeRules));
            }
        }

        return $rules;
    }

    private function buildRule(mixed $group, string $file, string $locale): string
    {
        if (!\is_array($group) || \count($group) < 2 || \count($group) > self::MAX_TERMS_PER_GROUP) {
            throw new \DomainException(sprintf('Invalid synonym group in %s for %s', $file, $locale));
        }

        $terms = [];
        foreach ($group as $term) {
            if (!\is_string($term)) {
                throw new \DomainException(sprintf('Invalid synonym term in %s for %s', $file, $locale));
            }

            $term = mb_strtolower(trim($term));
            if ($term === '' || \strlen($term) > self::MAX_TERM_BYTES || preg_match('/[,\r\n]|=>/', $term) === 1) {
                throw new \DomainException(sprintf('Unsafe synonym term in %s for %s', $file, $locale));
            }

            $terms[] = $term;
        }

        $terms = array_values(array_unique($terms));
        if (\count($terms) < 2) {
            throw new \DomainException(sprintf('Synonym group needs two unique terms in %s for %s', $file, $locale));
        }

        return implode(', ', $terms);
    }
}
