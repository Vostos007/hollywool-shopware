<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

use Symfony\Component\Yaml\Yaml;

/**
 * Static external-yarn substitute guides (yarn lines not sold in catalog).
 */
final class ExternalYarnAlternativesRegistry
{
    private const DEFAULT_RELATIVE = '/Resources/config/external_yarn_alternatives.yaml';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $guides = null;

    public function __construct(
        private readonly ?string $configPath = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return null;
        }

        $guide = $this->guides()[$slug] ?? null;

        return \is_array($guide) ? $guide : null;
    }

    /**
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_keys($this->guides());
    }

    /**
     * French pages may be read without a translation, but must not be advertised
     * as French in search or in the sitemap. One verdict serves both consumers.
     *
     * @param array<string, mixed> $guide
     * @return array{title: string, description: string, copy: array, indexable: bool}
     */
    public static function localizedContent(array $guide, string $locale): array
    {
        $language = str_starts_with(strtolower($locale), 'fr') ? 'fr' : 'de';
        $meta = \is_array($guide['meta'] ?? null) ? $guide['meta'] : [];
        $copy = \is_array($guide['copy_' . $language] ?? null) ? $guide['copy_' . $language] : [];
        $title = trim((string) ($meta['title_' . $language] ?? ''));
        $description = trim((string) ($meta['description_' . $language] ?? $copy['intro'] ?? ''));
        $indexable = $title !== '' && trim((string) ($copy['intro'] ?? '')) !== '';

        return ['title' => $title, 'description' => $description, 'copy' => $copy, 'indexable' => $indexable];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function guides(): array
    {
        if ($this->guides !== null) {
            return $this->guides;
        }

        $path = $this->configPath ?? $this->defaultConfigPath();
        if (!is_file($path)) {
            $this->guides = [];

            return $this->guides;
        }

        $parsed = Yaml::parseFile($path);
        if (!\is_array($parsed)) {
            $this->guides = [];

            return $this->guides;
        }

        $raw = $parsed['guides'] ?? [];
        if (!\is_array($raw)) {
            $this->guides = [];

            return $this->guides;
        }

        $normalized = [];
        foreach ($raw as $key => $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $entrySlug = strtolower(trim((string) ($entry['slug'] ?? $key)));
            if ($entrySlug === '') {
                continue;
            }
            $normalized[$entrySlug] = $entry;
        }

        $this->guides = $normalized;

        return $this->guides;
    }

    private function defaultConfigPath(): string
    {
        return dirname(__DIR__, 2) . self::DEFAULT_RELATIVE;
    }
}
