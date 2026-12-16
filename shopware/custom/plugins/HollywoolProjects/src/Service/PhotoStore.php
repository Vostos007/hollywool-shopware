<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Photos go to a private directory outside the web root and are served only through the
 * gallery route after the access check. Every upload is decoded and re-encoded as a JPEG,
 * which drops EXIF and GPS data and anything that is not pixels.
 */
class PhotoStore
{
    public const MAX_BYTES = 8_000_000;
    public const MAX_SIDE = 1600;
    private const ALLOWED = [\IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP];

    public function __construct(private readonly string $projectDir)
    {
    }

    public function directory(): string
    {
        return $this->projectDir . '/var/hollywool-projects';
    }

    public function path(string $fileName): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}\.jpg$/', $fileName)) {
            return null;
        }

        return $this->directory() . '/' . $fileName;
    }

    /** @return array{file:string,width:int,height:int}|null null when the file is not a usable image */
    public function store(UploadedFile $upload): ?array
    {
        if (!$upload->isValid() || $upload->getSize() === false || $upload->getSize() > self::MAX_BYTES || !\function_exists('imagecreatefromstring')) {
            return null;
        }
        $bytes = @file_get_contents($upload->getPathname());
        if ($bytes === false) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !\in_array($info[2], self::ALLOWED, true) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40_000_000) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $targetW = max(1, (int) round($width * $scale));
        $targetH = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetW, $targetH);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetW, $targetH, $width, $height);

        if (!is_dir($this->directory()) && !@mkdir($this->directory(), 0750, true) && !is_dir($this->directory())) {
            return null;
        }
        $file = Uuid::randomHex() . '.jpg';
        $ok = imagejpeg($canvas, $this->directory() . '/' . $file, 85);

        return $ok ? ['file' => $file, 'width' => $targetW, 'height' => $targetH] : null;
    }

    public function remove(string $fileName): void
    {
        $path = $this->path($fileName);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }
}
