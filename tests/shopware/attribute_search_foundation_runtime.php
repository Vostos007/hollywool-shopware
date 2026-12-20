<?php declare(strict_types=1);

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Shopware\Core\System\Language {
    interface LanguageLoaderInterface
    {
        public function loadLanguages(): array;
    }
}

namespace Shopware\Elasticsearch\Framework\Indexing\Event {
    final class ElasticsearchIndexConfigEvent
    {
        public function __construct(private array $config, private readonly object $definition)
        {
        }

        public function getConfig(): array
        {
            return $this->config;
        }

        public function setConfig(array $config): void
        {
            $this->config = $config;
        }

        public function getDefinition(): object
        {
            return $this->definition;
        }
    }
}

namespace {
    use Hollywool\Perf\Search\AttributeSearchDictionaryLoader;
    use Hollywool\Perf\Search\ProductPropertySynonymSubscriber;
    use Shopware\Core\System\Language\LanguageLoaderInterface;
    use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexConfigEvent;

    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Search/AttributeSearchDictionaryLoader.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Search/ProductPropertySynonymSubscriber.php';

    function expect(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function expectDomainFailure(callable $callback, string $message): void
    {
        try {
            $callback();
        } catch (\DomainException) {
            return;
        }

        throw new \RuntimeException($message);
    }

    final class FakeLanguageLoader implements LanguageLoaderInterface
    {
        public function loadLanguages(): array
        {
            return [
                'en-id' => ['id' => 'en-id', 'code' => 'en-GB'],
                'en-us-id' => ['id' => 'en-us-id', 'code' => 'en-US', 'parentCode' => 'en-GB'],
                'fr-id' => ['id' => 'fr-id', 'code' => 'fr-FR'],
            ];
        }
    }

    final class FakeEntityDefinition
    {
        public function __construct(private readonly string $entityName)
        {
        }

        public function getEntityName(): string
        {
            return $this->entityName;
        }
    }

    final class FakeElasticsearchDefinition
    {
        public function __construct(private readonly string $entityName)
        {
        }

        public function getEntityDefinition(): FakeEntityDefinition
        {
            return new FakeEntityDefinition($this->entityName);
        }
    }

    $directory = sys_get_temp_dir() . '/hollywool-attribute-search-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);

    $empty = ['schema' => 1, 'field' => 'properties.name', 'synonyms' => []];
    foreach (['brand.json', 'category.json', 'color.json', 'material.json', 'model.json', 'purpose.json', 'season.json', 'weight.json'] as $file) {
        file_put_contents($directory . '/' . $file, json_encode($empty, \JSON_THROW_ON_ERROR));
    }

    file_put_contents($directory . '/material.json', json_encode([
        'schema' => 1,
        'field' => 'properties.name',
        'synonyms' => [
            'en-GB' => [['Cotton', 'cotton yarn']],
            'de-DE' => [['Baumwolle', 'Baumwollgarn']],
        ],
    ], \JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/model.json', json_encode([
        'schema' => 1,
        'field' => 'name',
        'synonyms' => ['en-GB' => [['Swing', 'свинг']]],
    ], \JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/purpose.json', json_encode([
        'schema' => 1,
        'field' => 'categories.name',
        'synonyms' => ['en-GB' => [['sock yarn', 'yarn for socks']]],
    ], \JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/brand.json', json_encode([
        'schema' => 1,
        'field' => 'manufacturer.name',
        'synonyms' => ['en-GB' => [['KnitPro', 'Knit Pro']]],
    ], \JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/color.json', json_encode([
        'schema' => 1,
        'field' => 'options.name',
        'synonyms' => ['en-GB' => [['gold', 'or']]],
    ], \JSON_THROW_ON_ERROR));

    $loader = new AttributeSearchDictionaryLoader($directory);
    expect($loader->load() === [
        'manufacturer.name' => [
            'en-GB' => ['knitpro, knit pro'],
        ],
        'options.name' => [
            'en-GB' => ['gold, or'],
        ],
        'properties.name' => [
            'en-GB' => ['cotton, cotton yarn'],
            'de-DE' => ['baumwolle, baumwollgarn'],
        ],
        'name' => [
            'en-GB' => ['swing, свинг'],
        ],
        'categories.name' => [
            'en-GB' => ['sock yarn, yarn for socks'],
        ],
    ], 'dictionary rules must normalize, deduplicate, and stay locale-scoped');

    file_put_contents($directory . '/material.json', json_encode([
        'schema' => 1,
        'field' => 'properties.name',
        'synonyms' => ['en-GB' => [['cotton, wool', 'cotton']]],
    ], \JSON_THROW_ON_ERROR));
    expectDomainFailure($loader->load(...), 'reserved synonym syntax must be rejected');

    file_put_contents($directory . '/material.json', json_encode([
        'schema' => 1,
        'field' => 'properties.name',
        'synonyms' => ['en-GB' => [['Cotton', 'cotton yarn']]],
    ], \JSON_THROW_ON_ERROR));

    $config = [
        'settings' => [
            'analysis' => [
                'analyzer' => [
                    'sw_english_analyzer' => [
                        'type' => 'custom',
                        'tokenizer' => 'whitespace',
                        'filter' => ['lowercase', 'sw_english_stop_filter'],
                    ],
                    'sw_whitespace_analyzer' => [
                        'type' => 'custom',
                        'tokenizer' => 'whitespace',
                        'filter' => ['lowercase'],
                    ],
                    'sw_english_technical_term_search_analyzer' => [
                        'type' => 'custom',
                        'tokenizer' => 'whitespace',
                        'filter' => ['sw_word_delimiter_filter', 'lowercase', 'sw_english_stop_filter'],
                    ],
                ],
                'filter' => [],
            ],
        ],
        'mappings' => [
            'properties' => [
                'name' => [
                    'properties' => [
                        'en-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer', 'search_analyzer' => 'sw_english_technical_term_search_analyzer']]],
                        'en-us-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer', 'search_analyzer' => 'sw_english_technical_term_search_analyzer']]],
                        'fr-id' => ['fields' => ['search' => ['analyzer' => 'sw_whitespace_analyzer']]],
                    ],
                ],
                'categories' => [
                    'properties' => [
                        'name' => [
                            'properties' => [
                                'en-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'en-us-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'fr-id' => ['fields' => ['search' => ['analyzer' => 'sw_whitespace_analyzer']]],
                            ],
                        ],
                    ],
                ],
                'properties' => [
                    'properties' => [
                        'name' => [
                            'properties' => [
                                'en-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'en-us-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'fr-id' => ['fields' => ['search' => ['analyzer' => 'sw_whitespace_analyzer']]],
                            ],
                        ],
                    ],
                ],
                'manufacturer' => [
                    'properties' => [
                        'name' => [
                            'properties' => [
                                'en-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'en-us-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'fr-id' => ['fields' => ['search' => ['analyzer' => 'sw_whitespace_analyzer']]],
                            ],
                        ],
                    ],
                ],
                'options' => [
                    'properties' => [
                        'name' => [
                            'properties' => [
                                'en-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'en-us-id' => ['fields' => ['search' => ['analyzer' => 'sw_english_analyzer']]],
                                'fr-id' => ['fields' => ['search' => ['analyzer' => 'sw_whitespace_analyzer']]],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $subscriber = new ProductPropertySynonymSubscriber($loader, new FakeLanguageLoader());
    $event = new ElasticsearchIndexConfigEvent($config, new FakeElasticsearchDefinition('product'));
    $subscriber->onIndexConfig($event);
    $result = $event->getConfig();

    $englishField = $result['mappings']['properties']['properties']['properties']['name']['properties']['en-id']['fields']['search'];
    $inheritedEnglishField = $result['mappings']['properties']['properties']['properties']['name']['properties']['en-us-id']['fields']['search'];
    $frenchField = $result['mappings']['properties']['properties']['properties']['name']['properties']['fr-id']['fields']['search'];
    expect($englishField['analyzer'] === 'sw_english_analyzer', 'index analyzer must stay unchanged');
    $englishCategoryField = $result['mappings']['properties']['categories']['properties']['name']['properties']['en-id']['fields']['search'];
    $englishManufacturerField = $result['mappings']['properties']['manufacturer']['properties']['name']['properties']['en-id']['fields']['search'];
    $englishOptionField = $result['mappings']['properties']['options']['properties']['name']['properties']['en-id']['fields']['search'];
    $englishNameField = $result['mappings']['properties']['name']['properties']['en-id']['fields']['search'];
    foreach ([
        'categories_name' => [$englishCategoryField, ['lowercase', 'hollywool_synonyms_categories_name_en_gb', 'sw_english_stop_filter']],
        'manufacturer_name' => [$englishManufacturerField, ['lowercase', 'hollywool_synonyms_manufacturer_name_en_gb', 'sw_english_stop_filter']],
        'name' => [$englishNameField, ['lowercase', 'hollywool_synonyms_name_en_gb', 'sw_word_delimiter_filter', 'sw_english_stop_filter']],
        'options_name' => [$englishOptionField, ['lowercase', 'hollywool_synonyms_options_name_en_gb', 'sw_english_stop_filter']],
        'properties_name' => [$englishField, ['lowercase', 'hollywool_synonyms_properties_name_en_gb', 'sw_english_stop_filter']],
    ] as $suffix => [$field, $expectedFilters]) {
        expect($field['analyzer'] === 'sw_english_analyzer', sprintf('%s index analyzer must stay unchanged', $suffix));
        expect(
            $result['settings']['analysis']['analyzer']['hollywool_search_' . $suffix . '_en_gb']['filter']
                === $expectedFilters,
            sprintf('%s synonyms must run before the English stop filter', $suffix)
        );
    }
    expect($englishField['search_analyzer'] === 'hollywool_search_properties_name_en_gb', 'English property search must use its locale analyzer');
    expect($inheritedEnglishField['search_analyzer'] === 'hollywool_search_properties_name_en_us', 'child locale must inherit parent rules with its own analyzer');
    expect($englishCategoryField['search_analyzer'] === 'hollywool_search_categories_name_en_gb', 'English category search must use its locale analyzer');
    expect($englishManufacturerField['search_analyzer'] === 'hollywool_search_manufacturer_name_en_gb', 'English manufacturer search must use its locale analyzer');
    expect($englishOptionField['search_analyzer'] === 'hollywool_search_options_name_en_gb', 'English option search must use its locale analyzer');
    expect($englishNameField['search_analyzer'] === 'hollywool_search_name_en_gb', 'English product name search must use its locale analyzer');
    expect(
        $result['settings']['analysis']['analyzer']['hollywool_search_name_en_gb']['filter']
            === ['lowercase', 'hollywool_synonyms_name_en_gb', 'sw_word_delimiter_filter', 'sw_english_stop_filter'],
        'product name synonyms must run before the word-delimiter filter'
    );
    expect(!isset($frenchField['search_analyzer']), 'locale without rules must stay unchanged');
    expect(
        $result['settings']['analysis']['filter']['hollywool_synonyms_properties_name_en_gb']['synonyms'] === ['cotton, cotton yarn'],
        'OpenSearch synonym filter must receive the validated English rule'
    );
    expect(
        $result['settings']['analysis']['analyzer']['hollywool_search_properties_name_en_us']['filter']
            === ['lowercase', 'hollywool_synonyms_properties_name_en_gb', 'sw_english_stop_filter'],
        'child locale analyzer must reuse the validated parent-locale rules'
    );
    expect(
        $result['settings']['analysis']['analyzer']['hollywool_search_properties_name_en_gb']['filter']
            === ['lowercase', 'hollywool_synonyms_properties_name_en_gb', 'sw_english_stop_filter'],
        'property synonyms must run before the stop filter'
    );
    expect(
        $result['settings']['analysis']['filter']['hollywool_synonyms_categories_name_en_gb']['synonyms']
            === ['sock yarn, yarn for socks'],
        'category synonym rules must stay separate from property rules'
    );
    expect(
        $result['settings']['analysis']['filter']['hollywool_synonyms_manufacturer_name_en_gb']['synonyms']
            === ['knitpro, knit pro'],
        'manufacturer synonym rules must stay separate from other rules'
    );
    expect(
        $result['settings']['analysis']['filter']['hollywool_synonyms_options_name_en_gb']['synonyms']
            === ['gold, or'],
        'variant-option synonym rules must stay separate from other rules'
    );
    expect(
        $result['settings']['analysis']['analyzer']['hollywool_search_options_name_en_gb']['filter']
            === ['lowercase', 'hollywool_synonyms_options_name_en_gb', 'sw_english_stop_filter'],
        'variant-option synonyms must run before the English stop filter'
    );

    $nonProduct = new ElasticsearchIndexConfigEvent($config, new FakeElasticsearchDefinition('category'));
    $subscriber->onIndexConfig($nonProduct);
    expect($nonProduct->getConfig() === $config, 'non-product indices must stay untouched');

    foreach (glob($directory . '/*.json') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);

    echo "attribute-search foundation runtime: ok\n";
}
