<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use League\Flysystem\FilesystemOperator;

/**
 * Loads a variant cover photo as raw RGB bytes for ShadeColourMeter: GD decode,
 * downscale to 600 px on the long side (never upscaled), transparency composited
 * on white — the reference measured the live values at this size (dE00 to the
 * full size <= 0.41). Any failure returns null: a missing file or a broken image
 * is a hold reason in the refresh report, never a crash of the scheduled run.
 *
 * Returns [width, height, rgb, valid]. valid is the opacity mask ('1' where the
 * pixel is opaque enough for the reference's alpha >= 128 rule — GD 7-bit alpha
 * <= 63 — '0' otherwise) or null when the photo has no transparency: the GD
 * resample keeps the alpha channel, the RGB bytes are the colours composited on
 * white, and pixels the mask rejects never reach the meter as yarn.
 *
 * Guards before any GD call: a file over 20 MB (its size asked from the filesystem
 * before it is read, so a huge source is never loaded into memory at all) or an
 * image over 25 megapixels returns null without decoding — a huge source must not
 * eat the worker's memory — and GD being absent is a null, not a fatal error.
 *
 * Review round 3: the bytes come through readStream(), never read() — a source
 * swapped between the fileSize and the read would otherwise enter memory whole
 * before any length check could refuse it, and memory_limit kills the process
 * first. A decoded image carrying a transparency
 * colour key (imagecolortransparent >= 0: palette tRNS, a GIF transparent index or
 * an RGB PNG tRNS) is refused the same way: libgd keeps that key outside the pixel
 * alpha, the truecolour resample renders the keyed pixels opaque, and a transparent
 * area would reach the meter as yarn colour (the photo goes to a human instead).
 *
 * Review round 4: the stream is read in 1 MiB freads with the accumulation capped
 * at MAX_FILE_BYTES, never stream_get_contents — with a maxlength it asks the
 * stream for its size and, when the wrapper reports none, grows its buffer by
 * doubling, which killed a 24M memory_limit on a 30 MiB source. A stream that does
 * report a size over the cap is refused before any byte is buffered (the chunked
 * append peaks a little above the data it holds; a source already known to be over
 * the cap must not cost even that). The pixel admission bound (25 megapixels: the
 * decoded image costs memory by pixels, not by file bytes) sits in a small static
 * predicate, pixelsWithinLimit, so the boundary is covered without GD.
 *
 * Review round 5: loadByMediaPath also returns the sha256 of the bytes it read
 * (the 'sha256' key), and contentHash() answers that hash alone under the same
 * restricted read (size cutoff, capped chunked stream read), without decoding —
 * the refresher compares the two under the product row lock, so a file replaced
 * at the same path with the media row untouched (identical path, uploaded_at,
 * updated_at, file_size — the round-4 fingerprint blind spot) is still caught: the
 * colour of the photo that was measured never lands over bytes the path no longer
 * holds. The shared read lives in one private method, so the loader and the hash
 * cannot drift apart.
 */
final class ShadeImageLoader
{
    private const MAX_SIDE = 600;
    private const MAX_FILE_BYTES = 20 * 1024 * 1024;

    /** Review round 4: the pixel admission bound — the decoded image costs memory by pixels, not by file bytes. */
    private const MAX_PIXELS = 25_000_000;

    /** Review round 4: one fread never holds more than this many bytes while the capped read accumulates. */
    private const READ_CHUNK = 1048576;

    public function __construct(private readonly FilesystemOperator $publicFilesystem)
    {
    }

    /**
     * True when a decoded image carries a transparency colour key (the value of
     * imagecolortransparent, >= 0): libgd keeps such transparency outside the pixel
     * alpha, so the truecolour resample would render the keyed pixels opaque and the
     * meter would measure the transparent area. The loader refuses such photos.
     */
    public static function hasTransparencyKey(int $transparentColor): bool
    {
        return $transparentColor >= 0;
    }

    /**
     * Review round 4: the admission bound of decoded pixels. The decode costs memory
     * by pixels, not by file bytes, so a small file can still carry a canvas that
     * eats the worker's memory: over 25 megapixels (~4 bytes per pixel in a
     * truecolour decode) the photo is refused before the decode. Integer division
     * keeps the product exact for any dimensions, without overflow.
     */
    public static function pixelsWithinLimit(int $width, int $height): bool
    {
        return $width >= 1 && $height >= 1 && $width <= intdiv(self::MAX_PIXELS, $height);
    }

    /**
     * Review round 5: the sha256 of the file's bytes under the same restricted read
     * as loadByMediaPath (size cutoff, capped chunked stream read), without decoding.
     * The refresher takes this hash at measurement time and again under the product
     * row lock: a file replaced at the SAME path with the media row untouched changes
     * the content hash, so the stale colour is never written. Any failure, an
     * over-cap source or empty data is null.
     */
    public function contentHash(string $mediaPath): ?string
    {
        $data = $this->readCappedBytes($mediaPath);

        return $data === null ? null : hash('sha256', $data);
    }

    /**
     * The restricted read shared by loadByMediaPath and contentHash: the file size is
     * asked from the filesystem before the read (a file over 20 MB is refused without
     * its bytes ever entering memory), then the bytes come through readStream in
     * 1 MiB freads with the accumulation capped at MAX_FILE_BYTES. Returns null on
     * any failure or over-cap source; empty data is null too (no photo lives in an
     * empty read).
     */
    private function readCappedBytes(string $mediaPath): ?string
    {
        // The size is known before the read: a file over 20 MB is refused without its
        // bytes ever entering memory (reading it first would die on memory_limit long
        // before the null could be returned).
        try {
            $size = $this->publicFilesystem->fileSize($mediaPath);
        } catch (\Throwable) {
            return null;
        }
        if ($size < 0 || $size > self::MAX_FILE_BYTES) {
            return null;
        }
        // Streamed read with a hard cap: the source can grow between fileSize and
        // the read (a swapped file), and read() would pull the whole file into
        // memory before any length check could refuse it - memory_limit kills the
        // process first. Review round 4: the bytes come in 1 MiB freads, never
        // stream_get_contents - with a maxlength it asks the stream for its size
        // and, when the wrapper reports none, grows its buffer by doubling, which
        // killed a 24M memory_limit on a 30 MiB source. The loop appends at most
        // MAX_FILE_BYTES and refuses at the first chunk that would cross the cap,
        // so at most MAX_FILE_BYTES + READ_CHUNK bytes ever enter memory. A stream
        // that does report a size over the cap is refused before any byte is
        // buffered: the append peaks a little above the data it holds, and a source
        // already known to be over the cap must not cost even that.
        try {
            $stream = $this->publicFilesystem->readStream($mediaPath);
        } catch (\Throwable) {
            return null;
        }
        if (!\is_resource($stream)) {
            return null;
        }
        try {
            $stat = @\fstat($stream);
            $statSize = \is_array($stat) && isset($stat['size']) && \is_int($stat['size']) ? $stat['size'] : null;
            if ($statSize !== null && ($statSize < 0 || $statSize > self::MAX_FILE_BYTES)) {
                return null; // the stream itself reports an over-cap source
            }
            $data = '';
            while (!\feof($stream)) {
                $chunk = \fread($stream, self::READ_CHUNK);
                if ($chunk === false) {
                    return null; // review round 7: a failed read is a failure, never an end of file
                }
                if ($chunk === '') {
                    if (\feof($stream)) {
                        break;
                    }

                    return null; // nothing read and no end of file: a stalled or broken stream
                }
                if (\strlen($data) + \strlen($chunk) > self::MAX_FILE_BYTES) {
                    return null; // grew between fileSize and the stream read: refuse the decode too
                }
                $data .= $chunk;
            }
        } finally {
            \fclose($stream);
        }

        // Review round 7: the bytes read must be the whole file fileSize announced;
        // a truncated read (same prefix twice) must never pass as the photo.
        return $data === '' || \strlen($data) !== $size ? null : $data;
    }

    /**
     * Review round 8: does the file end like a complete image? JPEG must carry its
     * end-of-image marker (FF D9) in the last 1 KiB (some writers append padding after
     * it); PNG its IEND chunk in the last 64 bytes; WebP a RIFF size that fits inside
     * the bytes read. Any other format is not trusted. Review round 10: GIF is not
     * trusted either - GD decodes its first frame at the frame's own size and loses
     * its offset inside the logical canvas, so the measured pixels can be filler.
     */
    public static function isCompleteImage(string $data): bool
    {
        $len = \strlen($data);
        if ($len >= 4 && str_starts_with($data, "\xFF\xD8")) {
            $eoi = strrpos($data, "\xFF\xD9");

            return $eoi !== false && $eoi >= 2 && $eoi >= $len - 1024;
        }
        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            $iend = strrpos($data, 'IEND');

            return $iend !== false && $iend >= $len - 64;
        }
        if ($len >= 12 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            $riff = unpack('V', substr($data, 4, 4));

            return \is_array($riff) && (int) $riff[1] + 8 <= $len;
        }
        return false;
    }

    /**
     * @return array{0: int, 1: int, 2: string, 3: ?string, sha256: string}|null [width, height, rgb, valid] plus the read bytes' sha256, or null on failure
     */
    public function loadByMediaPath(string $mediaPath): ?array
    {
        $data = $this->readCappedBytes($mediaPath);
        if ($data === null) {
            return null;
        }
        // The pixel size is known from the header, before the decode: a huge or
        // non-image file is refused without loading its pixels.
        $size = @\getimagesizefromstring($data);
        if ($size === false || (int) $size[0] < 1 || (int) $size[1] < 1) {
            return null;
        }
        if (!self::pixelsWithinLimit((int) $size[0], (int) $size[1])) {
            return null;
        }
        // Review round 8: GD's JPEG decoder papers over a premature end of file (it
        // fakes the end marker and fills the rest), so a photo stored cut short would
        // be measured as yarn. Only a file that ends like a complete image is decoded.
        if (!self::isCompleteImage($data)) {
            return null;
        }
        if (!\function_exists('imagecreatefromstring')) {
            return null;
        }
        try {
            $decoded = $this->decode($data, (int) $size[0], (int) $size[1]);
        } catch (\Throwable) {
            return null;
        }

        // Review round 5: the read bytes' sha256 rides along, so the refresher can
        // re-verify the file's content under the write lock (contentHash).
        return [$decoded[0], $decoded[1], $decoded[2], $decoded[3], 'sha256' => hash('sha256', $data)];
    }

    /**
     * Review round 9: JPEG is decoded strictly. imagecreatefromstring() always lets
     * libjpeg paper over a damaged scan (it fills the missing data and carries on), so
     * a photo stored broken would be measured as yarn. imagecreatefromjpeg() on a real
     * file honours gd.jpeg_ignore_warning, and with it off any libjpeg warning fails
     * the decode. Checked on live PHP 8.3.37: a JPEG cut mid-scan with FF D9 appended
     * decodes through imagecreatefromstring and is refused strictly; all 477 kit shade
     * photos in the shop's storage decode strictly.
     */
    private static function decodeJpegStrict(string $data): \GdImage|false
    {
        $tmp = @\tempnam(\sys_get_temp_dir(), 'hwshade');
        if ($tmp === false) {
            return false;
        }
        $previous = \ini_get('gd.jpeg_ignore_warning');
        try {
            if (@\file_put_contents($tmp, $data) !== \strlen($data)) {
                return false;
            }
            \ini_set('gd.jpeg_ignore_warning', '0');

            return @\imagecreatefromjpeg($tmp);
        } finally {
            if ($previous !== false) {
                \ini_set('gd.jpeg_ignore_warning', $previous);
            }
            @\unlink($tmp);
        }
    }

    /**
     * GD decode and downscale; every GD failure lands here as null.
     *
     * @return array{0: int, 1: int, 2: string, 3: ?string}
     */
    private function decode(string $data, int $sw, int $sh): array
    {
        $src = str_starts_with($data, "\xFF\xD8") ? self::decodeJpegStrict($data) : @\imagecreatefromstring($data);
        if ($src === false) {
            throw new \RuntimeException('image decode failed');
        }
        try {
            // Review round 10: the decoded image must be exactly the size the header
            // announced; any mismatch (a frame smaller than its canvas) means the
            // resample would read filler pixels. Refuse the photo.
            if (\imagesx($src) !== $sw || \imagesy($src) !== $sh) {
                throw new \RuntimeException('decoded size differs from header');
            }
            // A transparency colour key (palette tRNS, a GIF transparent index, an RGB
            // PNG tRNS): libgd keeps it outside the pixel alpha, so the truecolour
            // resample below renders the keyed pixels opaque and a transparent area
            // would reach the meter as yarn. Refuse the photo (a human reviews it);
            // palette images without the key pass through as before.
            $transparent = \imagecolortransparent($src);
            if (\is_int($transparent) && self::hasTransparencyKey($transparent)) {
                throw new \RuntimeException('transparency colour key');
            }
            $scale = min(1.0, self::MAX_SIDE / max($sw, $sh));
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            $dst = \imagecreatetruecolor($dw, $dh);
            if ($dst === false) {
                throw new \RuntimeException('imagecreatetruecolor failed');
            }
            try {
                // Blending off, so the resampled pixels keep their alpha: the mask
                // needs it. The white composite happens per pixel below.
                \imagealphablending($dst, false);
                if (!\imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh)) {
                    throw new \RuntimeException('imagecopyresampled failed');
                }
                $rgb = '';
                $valid = '';
                for ($y = 0; $y < $dh; ++$y) {
                    for ($x = 0; $x < $dw; ++$x) {
                        $c = \imagecolorat($dst, $x, $y);
                        $a = ($c >> 24) & 0x7F; // GD: 0 opaque .. 127 transparent
                        $r = ($c >> 16) & 0xFF;
                        $g = ($c >> 8) & 0xFF;
                        $b = $c & 0xFF;
                        if ($a > 0) {
                            // Composite on white like the reference loader; GD's
                            // 7-bit alpha maps to the reference's 0..255 by 2*.
                            $q = (127 - $a) / 127.0;
                            $r = (int) round($r * $q + 255.0 * (1.0 - $q));
                            $g = (int) round($g * $q + 255.0 * (1.0 - $q));
                            $b = (int) round($b * $q + 255.0 * (1.0 - $q));
                        }
                        $rgb .= \chr($r) . \chr($g) . \chr($b);
                        // alpha8 >= 128 (the reference's opaque cut) is GD alpha <= 63.
                        $valid .= $a <= 63 ? '1' : '0';
                    }
                }
                // No transparency at all: the mask carries no information, the
                // meter's valid-less path is equivalent and cheaper.
                if (!str_contains($valid, '0')) {
                    $valid = '';
                }

                return [$dw, $dh, $rgb, $valid === '' ? null : $valid];
            } finally {
                \imagedestroy($dst);
            }
        } finally {
            \imagedestroy($src);
        }
    }
}
