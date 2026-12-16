<?php declare(strict_types=1);

namespace Hollywool\Export\Service;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;

/**
 * Streaming decorator over the core ProductExportFileHandler (Shopware 6.7.12.1).
 *
 * Why: the core handler reads the WHOLE existing file into memory on append
 * (writeProductExportContent -> read()) and on finalize
 * (finalizePartialProductExport -> read()); with export files of tens of MB
 * this is a lottery OOM under a normal PHP memory_limit (observed live).
 * This decorator streams both hot paths
 * through readStream and a php://temp staging buffer, keeping memory constant
 * regardless of file size. Byte output is identical to the core handler.
 *
 * WHY THE OWN ATOMIC STAGE (independent review of 6b89b3cd9): flysystem-local
 * (league/flysystem-local LocalFilesystemAdapter, verified on prod 6.7.12.1)
 * implements writeStream/write as a DIRECT @file_put_contents() into the
 * target path — NOT atomic; a failure mid-write (or an abrupt abort) leaves
 * the target truncated/torn. The decorator therefore never writes into the
 * target file at all:
 *
 *   1. stage the full content into a SIBLING TEMP file ("<target>.hwt", same
 *      directory -> same filesystem, via a direct writeStream into the TEMP);
 *   2. commit with flysystem move() -> LocalFilesystemAdapter::move() ->
 *      POSIX rename() — atomic replace of the target on the same filesystem;
 *   3. on ANY staging/commit failure: delete the temp (best-effort, never
 *      masking the original error) and rethrow — the PREVIOUS valid target
 *      file survives byte-identical because it was never touched;
 *   4. finalize deletes the .partial only AFTER a successful commit; a failed
 *      partial deletion returns false while the new final is already complete
 *      and valid — retrying finalize is safe and idempotent;
 *   5. exceptions propagate; true is returned only when the whole operation
 *      completed. No torn output, no bogus success, no up-front deletes.
 *
 * Known limitation (documented, accepted): POSIX rename atomicity holds within
 * one filesystem. Temp is created in the same directory as the target, so the
 * local adapter satisfies this; a remote/multi-filesystem backend where move()
 * degrades to copy+delete would not give the same guarantee — such backends
 * are out of scope for this plugin (prod uses shopware.filesystem.private on
 * local disk).
 *
 * shortcut: temp copy rewrites the file per chunk (I/O x2), fine until a faster
 * reserve-and-patch handler appears upstream.
 */
class StreamingProductExportFileHandler implements ProductExportFileHandlerInterface
{
    private const TEMP_SUFFIX = '.hwt';

    public function __construct(
        private readonly ProductExportFileHandlerInterface $decorated,
        private readonly FilesystemOperator $fileSystem,
    ) {
    }

    public function getFilePath(ProductExportEntity $productExport, bool $partialGeneration = false): string
    {
        return $this->decorated->getFilePath($productExport, $partialGeneration);
    }

    public function isValidFile(string $filePath, ExportBehavior $behavior, ProductExportEntity $productExport): bool
    {
        return $this->decorated->isValidFile($filePath, $behavior, $productExport);
    }

    public function writeProductExportContent(string $content, string $filePath, bool $append = false): bool
    {
        $tempFilePath = $filePath . self::TEMP_SUFFIX;
        $this->deleteQuietly($tempFilePath); // stale temp from an earlier crash

        $temp = fopen('php://temp', 'r+b');
        if ($append && $this->fileSystem->fileExists($filePath)) {
            $stream = $this->fileSystem->readStream($filePath);
            stream_copy_to_stream($stream, $temp);
            fclose($stream);
        }
        fwrite($temp, $content);

        try {
            rewind($temp);
            // Direct write (like the real adapter) — but into the TEMP only.
            $this->fileSystem->writeStream($tempFilePath, $temp);
        } catch (\Throwable $e) {
            fclose($temp);
            $this->deleteQuietly($tempFilePath);
            throw $e;
        }
        fclose($temp);

        // Commit: LocalFilesystemAdapter::move() == POSIX rename, atomic replace.
        try {
            $this->fileSystem->move($tempFilePath, $filePath);
        } catch (\Throwable $e) {
            $this->deleteQuietly($tempFilePath);
            throw $e;
        }

        return true;
    }

    public function finalizePartialProductExport(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): bool
    {
        $tempFilePath = $finalFilePath . self::TEMP_SUFFIX;
        $this->deleteQuietly($tempFilePath); // stale temp from an earlier crash

        $temp = fopen('php://temp', 'r+b');
        fwrite($temp, $headerContent);
        $stream = $this->fileSystem->readStream($partialFilePath);
        stream_copy_to_stream($stream, $temp);
        fclose($stream);
        fwrite($temp, $footerContent);

        try {
            rewind($temp);
            $this->fileSystem->writeStream($tempFilePath, $temp);
        } catch (\Throwable $e) {
            fclose($temp);
            $this->deleteQuietly($tempFilePath);
            throw $e;
        }
        fclose($temp);

        // Commit BEFORE touching the partial: if this succeeds the final is
        // complete; if it fails the previous valid final is still untouched.
        try {
            $this->fileSystem->move($tempFilePath, $finalFilePath);
        } catch (\Throwable $e) {
            $this->deleteQuietly($tempFilePath);
            throw $e;
        }

        try {
            $this->fileSystem->delete($partialFilePath);
        } catch (UnableToDeleteFile) {
            // Final is complete and valid; the partial survives so a retry of
            // finalize is safe and idempotent. False = "not fully finished".
            return false;
        }

        return true;
    }

    /**
     * Best-effort temp cleanup: never masks the original failure.
     */
    private function deleteQuietly(string $filePath): void
    {
        try {
            if ($this->fileSystem->fileExists($filePath)) {
                $this->fileSystem->delete($filePath);
            }
        } catch (\Throwable) {
            // ignore — cleanup is best-effort
        }
    }
}
