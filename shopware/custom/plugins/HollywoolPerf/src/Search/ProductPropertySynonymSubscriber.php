<?php declare(strict_types=1);

namespace Hollywool\Perf\Search;

use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexConfigEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class ProductPropertySynonymSubscriber implements EventSubscriberInterface
{
    private const MAPPING_FIELDS = [
        'categories.name' => 'categories',
        'manufacturer.name' => 'manufacturer',
        'name' => 'name',
        'options.name' => 'options',
        'properties.name' => 'properties',
    ];

    public function __construct(
        private readonly AttributeSearchDictionaryLoader $dictionaryLoader,
        private readonly LanguageLoaderInterface $languageLoader,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ElasticsearchIndexConfigEvent::class => 'onIndexConfig'];
    }

    public function onIndexConfig(ElasticsearchIndexConfigEvent $event): void
    {
        if ($event->getDefinition()->getEntityDefinition()->getEntityName() !== 'product') {
            return;
        }

        $fieldRules = $this->dictionaryLoader->load();
        if ($fieldRules === []) {
            return;
        }

        $config = $event->getConfig();
        $languages = $this->languageLoader->loadLanguages();

        foreach ($fieldRules as $fieldName => $rules) {
            $mappingField = self::MAPPING_FIELDS[$fieldName] ?? null;
            if ($fieldName === 'name') {
                $languageFields = &$config['mappings']['properties']['name']['properties'];
            } else {
                $languageFields = &$config['mappings']['properties'][$mappingField]['properties']['name']['properties'];
            }
            if ($mappingField === null || !\is_array($languageFields ?? null)) {
                throw new \LogicException(sprintf('Shopware mapping is missing for %s', $fieldName));
            }

            foreach ($languages as $languageId => $language) {
                $locale = $language['code'] ?? $language['parentCode'] ?? null;
                if (!\is_string($locale) || !isset($rules[$locale])) {
                    $locale = $language['parentCode'] ?? null;
                    if (!\is_string($locale) || !isset($rules[$locale])) {
                        continue;
                    }
                }

                $field = &$languageFields[$languageId]['fields']['search'];
                if (!\is_array($field ?? null) || !\is_string($field['analyzer'] ?? null)) {
                    throw new \LogicException(sprintf('Shopware %s search field is missing for language %s', $fieldName, $languageId));
                }

                $sourceAnalyzer = $fieldName === 'name' && \is_string($field['search_analyzer'] ?? null)
                    ? $field['search_analyzer']
                    : $field['analyzer'];
                $sourceConfig = $config['settings']['analysis']['analyzer'][$sourceAnalyzer] ?? null;
                if (!\is_array($sourceConfig) || !\is_array($sourceConfig['filter'] ?? null)) {
                    throw new \LogicException(sprintf('Shopware analyzer %s is unavailable', $sourceAnalyzer));
                }

                $filterSuffix = str_replace(['.', '-'], '_', strtolower($fieldName . '_' . $locale));
                $analyzerLocale = \is_string($language['code'] ?? null) ? $language['code'] : $locale;
                $analyzerSuffix = str_replace(['.', '-'], '_', strtolower($fieldName . '_' . $analyzerLocale));
                $filterName = 'hollywool_synonyms_' . $filterSuffix;
                $analyzerName = 'hollywool_search_' . $analyzerSuffix;

                $config['settings']['analysis']['filter'][$filterName] = [
                    'type' => 'synonym_graph',
                    'lenient' => false,
                    'synonyms' => $rules[$locale],
                ];
                $config['settings']['analysis']['analyzer'][$analyzerName] = $sourceConfig;
                $filters = array_values(array_filter(
                    $sourceConfig['filter'],
                    static fn (string $filter): bool => $filter !== 'lowercase'
                ));
                array_unshift($filters, 'lowercase', $filterName);
                $config['settings']['analysis']['analyzer'][$analyzerName]['filter'] = $filters;
                $field['search_analyzer'] = $analyzerName;
                unset($field);
            }
        }

        $event->setConfig($config);
    }
}
