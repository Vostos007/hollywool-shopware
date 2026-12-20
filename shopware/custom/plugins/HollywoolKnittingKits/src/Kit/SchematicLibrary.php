<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Garment schematics drawn from the pattern PDFs (scripts/kit_schematics/publish.py writes them to
 * Resources/kit-schematics as <key>.<language>.svg, plus index.json: PDF product number =>
 * key). A kit finds its schematic by its pattern key, a PDF card by its product number. The files
 * hold no stitch charts (paid content) and style themselves with the theme's --hwt-* tokens; a page
 * recolours them with --hws-shade-N. The markup is our own generated file and is inlined as is.
 */
final class SchematicLibrary
{
    private const KEY = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** @var array<string, string>|null */
    private ?array $products = null;

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? \dirname(__DIR__) . '/Resources/kit-schematics';
    }

    public function keyForProductNumber(?string $number): ?string
    {
        if ($number === null || $number === '') {
            return null;
        }
        return $this->productKeys()[$number] ?? null;
    }

    /** @return list<string> */
    public function availableKeys(): array
    {
        $keys = [];
        foreach (@scandir($this->directory) ?: [] as $file) {
            if (!preg_match('/^(' . self::KEY . ')\.[a-z]{2}\.svg\z/', $file, $match)) {
                continue;
            }

            $path = $this->directory . '/' . $file;
            if (is_file($path) && !is_link($path) && $this->readSvg($file) !== null) {
                $keys[] = $match[1];
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** @return array<string, string> */
    private function productKeys(): array
    {
        if ($this->products === null) {
            $raw = @file_get_contents($this->directory . '/index.json');
            $data = \is_string($raw) ? json_decode($raw, true) : null;
            $this->products = \is_array($data['products'] ?? null) ? array_filter($data['products'], 'is_string') : [];
        }

        return $this->products;
    }

    /**
     * The schematic in the page language, else in English, else none.
     *
     * @return array{key: string, language: string, file: string, svg: string}|null
     */
    public function find(?string $key, string $localeCode): ?array
    {
        if ($key === null || !preg_match('/^' . self::KEY . '\z/', $key)) {
            return null;
        }
        $language = strtolower(substr($localeCode, 0, 2));
        foreach (array_unique([$language, 'en']) as $candidate) {
            if (!preg_match('/^[a-z]{2}$/', $candidate)) {
                continue;
            }
            $file = $key . '.' . $candidate . '.svg';
            $svg = $this->readSvg($file);
            if ($svg !== null) {
                return ['key' => $key, 'language' => $candidate, 'file' => $file, 'svg' => $svg];
            }
        }

        return null;
    }

    /**
     * The garment alone (no measurements, no text) for the colour try-on: <key>.sketch.svg, written
     * only for patterns whose whole garment was traced from the PDF drawing. None otherwise.
     */
    public function sketch(?string $key): ?string
    {
        if ($key === null || !preg_match('/^' . self::KEY . '\z/', $key)) {
            return null;
        }

        return $this->readSvg($key . '.sketch.svg');
    }

    private function readSvg(string $file): ?string
    {
        $svg = @file_get_contents($this->directory . '/' . $file);

        return \is_string($svg) && str_starts_with($svg, '<svg ') ? $svg : null;
    }
}
