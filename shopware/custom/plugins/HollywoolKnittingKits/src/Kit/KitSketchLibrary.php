<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Drawn garment sketches of the kits (Resources/kit-sketches/<pattern key>.en.svg): the garment as
 * it looks on the kit photos, its pieces marked data-shade="N" so the page recolours them with the
 * chosen shades (--hws-shade-N, role order), like the schematics. No words in the drawing, hence
 * one file in English for every language. Our own files, inlined as they are.
 */
final class KitSketchLibrary
{
    private readonly SchematicLibrary $files;

    public function __construct(?string $directory = null)
    {
        $this->files = new SchematicLibrary($directory ?? \dirname(__DIR__) . '/Resources/kit-sketches');
    }

    /** @return array{key: string, language: string, file: string, svg: string}|null */
    public function find(?string $patternKey): ?array
    {
        return $this->files->find($patternKey, 'en-GB');
    }
}
