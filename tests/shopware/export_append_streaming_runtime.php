<?php declare(strict_types=1);

/**
 * Runtime harness: HollywoolExport StreamingProductExportFileHandler.
 *
 * Standalone (no Shopware vendor): core contracts are stubbed below from the
 * LIVE production core 6.7.12.1, sources pinned:
 *   - vendor/shopware/core/Content/ProductExport/Service/ProductExportFileHandlerInterface.php
 *     sha256 b4505ac3406d61198d7403e5ccc1e8da9775e7c16644a0700ea45e076d8889eb (2026-10-10)
 *   - vendor/shopware/core/Content/DependencyInjection/product_export.xml
 *     sha256 bc94098c40d654d15a4487fe02160efe31a6552ea438ddbad8599b9da161a21a (2026-10-10)
 *
 * Live container proof (prod 6.7.12.1, read-only, 2026-10-10):
 *   debug:container --show-hidden ProductExportFileHandler =>
 *   id ...Service\ProductExportFileHandler, Arguments:
 *     Service(shopware.filesystem.private), "export", Service(clock);
 *   usages: ProductExporter, ProductExportPartialGenerationHandler,
 *           ProductExportEventListener, SalesChannel ExportController.
 *
 * Coverage (coordinator checklist):
 *   1. byte equality append/finalize vs reference (core read/concat/write semantics)
 *   2. append streams: file is NEVER read whole (read() must not be called)
 *   3. >64MB file at memory_limit=512M with peak/IO/temp metrics printed
 *   4. negative mutation (dropped prefix) must turn the equality gate red
 *   5. read/write/delete failures never produce a bogus successful XML
 *   6. DI routing really goes through the decorator (concrete-id decorate,
 *      .inner argument, same filesystem, interface alias, signature parity)
 *
 * Prints "ok" (and metric lines) on success; exits non-zero otherwise.
 * Run: php -d memory_limit=512M export_append_streaming_runtime.php [--mutate]
 */

namespace League\Flysystem {
    interface FilesystemOperator
    {
        public function fileExists(string $location): bool;
        public function read(string $location): string;
        public function readStream(string $location);
        public function write(string $location, string $contents): void;
        public function writeStream(string $location, $resource): void;
        public function delete(string $location): void;
        public function move(string $source, string $destination): void;
    }

    class UnableToDeleteFile extends \RuntimeException
    {
    }
}

namespace Shopware\Core\Content\ProductExport {
    class ProductExportEntity
    {
    }
}

namespace Shopware\Core\Content\ProductExport\Struct {
    class ExportBehavior
    {
    }
}

namespace Shopware\Core\Content\ProductExport\Service {
    use Shopware\Core\Content\ProductExport\ProductExportEntity;
    use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;

    // Byte-for-byte signatures of the pinned 6.7.12.1 core interface.
    interface ProductExportFileHandlerInterface
    {
        public function getFilePath(ProductExportEntity $productExport, bool $partialGeneration = false): string;

        public function writeProductExportContent(string $content, string $filePath, bool $append = false): bool;

        public function isValidFile(string $filePath, ExportBehavior $behavior, ProductExportEntity $productExport): bool;

        public function finalizePartialProductExport(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): bool;
    }
}

namespace HwExportTest {
    use League\Flysystem\FilesystemOperator;
    use League\Flysystem\UnableToDeleteFile;
    use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
    use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
    use Shopware\Core\Content\ProductExport\ProductExportEntity;

    define('HWEXP_ROOT', dirname(__DIR__, 2));
    define('HWEXP_DECORATOR_FILE', HWEXP_ROOT . '/shopware/custom/plugins/HollywoolExport/src/Service/StreamingProductExportFileHandler.php');
    define('HWEXP_SERVICES_XML', HWEXP_ROOT . '/shopware/custom/plugins/HollywoolExport/src/Resources/config/services.xml');

    const CORE_DECORATED_ID = 'Shopware\Core\Content\ProductExport\Service\ProductExportFileHandler';
    const CORE_INTERFACE_ID = 'Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface';
    const DECORATOR_ID = 'Hollywool\Export\Service\StreamingProductExportFileHandler';

    /**
     * Disk-backed filesystem stub: real streams, real files, so memory
     * measurements reflect streaming behaviour rather than in-memory storage.
     */
    class FakeDiskFilesystem implements FilesystemOperator
    {
        private static int $seq = 0;

        /** @var array<string,string> */
        public array $files = [];
        public bool $failRead = false;
        public bool $failWrite = false;              // adapter-level failure BEFORE any byte
        public bool $failAfterPartialWrite = false;  // torn write: some bytes land, then throw
        public bool $failDelete = false;
        public bool $failMove = false;               // commit failure
        public int $readCalls = 0;
        public int $readStreamCalls = 0;
        public int $writeStreamCalls = 0;
        public int $deleteCalls = 0;
        public int $bytesRead = 0;
        public int $bytesWritten = 0;

        private readonly string $ns;

        public function __construct()
        {
            // Per-instance disk namespace: two filesystems must never share files,
            // otherwise reference-vs-decorator comparison compares a file with itself.
            $this->ns = 'i' . (++self::$seq);
        }

        private function path(string $name): string
        {
            return sys_get_temp_dir() . '/hwexp_' . $this->ns . '_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name) . '.tmp';
        }

        public function fileExists(string $location): bool
        {
            return isset($this->files[$location]) && is_file($this->path($location));
        }

        public function read(string $location): string
        {
            ++$this->readCalls;
            if ($this->failRead || !$this->fileExists($location)) {
                throw new \RuntimeException('UnableToReadFile: ' . $location);
            }
            $data = (string) file_get_contents($this->path($location));
            $this->bytesRead += strlen($data);

            return $data;
        }

        public function readStream(string $location)
        {
            ++$this->readStreamCalls;
            if ($this->failRead || !$this->fileExists($location)) {
                throw new \RuntimeException('UnableToReadFile: ' . $location);
            }
            $fh = fopen($this->path($location), 'rb');
            $this->bytesRead += (int) (fstat($fh)['size'] ?? 0);

            return $fh;
        }

        public function write(string $location, string $contents): void
        {
            if ($this->failWrite) {
                throw new \RuntimeException('UnableToWriteFile: ' . $location);
            }
            file_put_contents($this->path($location), $contents);
            $this->files[$location] = $location;
            $this->bytesWritten += strlen($contents);
        }

        public function writeStream(string $location, $resource): void
        {
            ++$this->writeStreamCalls;
            if ($this->failWrite) {
                throw new \RuntimeException('UnableToWriteFile: ' . $location);
            }
            // Imitates flysystem-local faithfully: DIRECT write into the target
            // (LocalFilesystemAdapter::writeToFile -> @file_put_contents), NOT
            // atomic — a mid-write failure leaves the target torn. The decorator
            // must therefore only ever point this at a TEMP file.
            $out = fopen($this->path($location), 'wb'); // truncates target
            if ($this->failAfterPartialWrite) {
                $chunk = (string) fread($resource, 7);
                fwrite($out, $chunk);
                fclose($out);
                $this->files[$location] = $location;
                throw new \RuntimeException('torn write after ' . strlen($chunk) . ' bytes: ' . $location);
            }
            $n = stream_copy_to_stream($resource, $out);
            fclose($out);
            if ($n === false) {
                throw new \RuntimeException('writeStream copy failed: ' . $location);
            }
            $this->files[$location] = $location;
            $this->bytesWritten += (int) $n;
        }

        public function move(string $source, string $destination): void
        {
            if ($this->failMove) {
                throw new \RuntimeException('UnableToMoveFile: ' . $source . ' -> ' . $destination);
            }
            // Same as flysystem-local: POSIX rename over an existing target is atomic.
            if (!@rename($this->path($source), $this->path($destination))) {
                throw new \RuntimeException('move failed: ' . $source . ' -> ' . $destination);
            }
            unset($this->files[$source]);
            $this->files[$destination] = $destination;
        }

        public function delete(string $location): void
        {
            ++$this->deleteCalls;
            if ($this->failDelete) {
                throw new UnableToDeleteFile('UnableToDeleteFile: ' . $location);
            }
            if (isset($this->files[$location]) && is_file($this->path($location))) {
                unlink($this->path($location));
            }
        }

        public function content(string $location): string
        {
            if (!$this->fileExists($location)) {
                return '<absent>';
            }

            return (string) file_get_contents($this->path($location));
        }
    }

    /** Exact reference of the pinned 6.7.12.1 core handler (read/concat/write). */
    class ReferenceHandler implements ProductExportFileHandlerInterface
    {
        public function __construct(
            private readonly FilesystemOperator $fileSystem,
            private readonly string $exportDirectory = 'export',
        ) {
        }

        public function getFilePath(ProductExportEntity $productExport, bool $partialGeneration = false): string
        {
            return $this->exportDirectory . '/file.xml';
        }

        public function isValidFile(string $filePath, ExportBehavior $behavior, ProductExportEntity $productExport): bool
        {
            return true;
        }

        public function writeProductExportContent(string $content, string $filePath, bool $append = false): bool
        {
            if ($this->fileSystem->fileExists($filePath) && !$append) {
                $this->fileSystem->delete($filePath);
            }

            $existingContent = '';
            if ($append && $this->fileSystem->fileExists($filePath)) {
                $existingContent = $this->fileSystem->read($filePath);
            }

            $this->fileSystem->write($filePath, $existingContent . $content);

            return true;
        }

        public function finalizePartialProductExport(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): bool
        {
            if ($this->fileSystem->fileExists($partialFilePath) && $this->fileSystem->fileExists($finalFilePath)) {
                $this->fileSystem->delete($finalFilePath);
            }

            $content = $this->fileSystem->read($partialFilePath);

            try {
                $this->fileSystem->delete($partialFilePath);
            } catch (UnableToDeleteFile) {
                return false;
            }

            $this->fileSystem->write($finalFilePath, $headerContent . $content . $footerContent);

            return true;
        }
    }

    /** Records delegation of passthrough methods. */
    class RecordingInnerHandler implements ProductExportFileHandlerInterface
    {
        public int $getFilePathCalls = 0;
        public int $isValidFileCalls = 0;

        public function __construct(private readonly string $answer = 'export/from-inner.xml')
        {
        }

        public function getFilePath(ProductExportEntity $productExport, bool $partialGeneration = false): string
        {
            ++$this->getFilePathCalls;

            return $this->answer;
        }

        public function isValidFile(string $filePath, ExportBehavior $behavior, ProductExportEntity $productExport): bool
        {
            ++$this->isValidFileCalls;

            return true;
        }

        public function writeProductExportContent(string $content, string $filePath, bool $append = false): bool
        {
            return true;
        }

        public function finalizePartialProductExport(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): bool
        {
            return true;
        }
    }

    final class Check
    {
        public static function truthy(bool $cond, string $what): void
        {
            if (!$cond) {
                fwrite(STDERR, "FAIL: {$what}\n");
                exit(1);
            }
            echo "ok: {$what}\n";
        }

        public static function same(string $expected, string $actual, string $what): void
        {
            self::truthy($expected === $actual, $what . ($expected === $actual ? '' : sprintf(' (expected %d bytes, got %d bytes)', strlen($expected), strlen($actual))));
        }
    }

    function makeDecorator(FilesystemOperator $fs, string $class = DECORATOR_ID): object
    {
        return new $class(new ReferenceHandler($fs), $fs);
    }

    /** Byte-equality suite. Returns true if EVERY case matched reference bytes/behaviour. */
    function runEqualitySuite(string $decoratorClass): bool
    {
        $cases = [
            'append_existing' => function (FakeDiskFilesystem $fs, object $h): void {
                $fs->write('export/f.xml', 'EXISTING-PREFIX-AAA');
                $h->writeProductExportContent('CHUNK-BBB', 'export/f.xml', true);
            },
            'append_fresh' => function (FakeDiskFilesystem $fs, object $h): void {
                $h->writeProductExportContent('CHUNK', 'export/f.xml', true);
            },
            'overwrite_existing' => function (FakeDiskFilesystem $fs, object $h): void {
                $fs->write('export/f.xml', 'OLD-DATA');
                $h->writeProductExportContent('NEW', 'export/f.xml', false);
            },
            'overwrite_fresh' => function (FakeDiskFilesystem $fs, object $h): void {
                $h->writeProductExportContent('NEW', 'export/f.xml', false);
            },
            'finalize_basic' => function (FakeDiskFilesystem $fs, object $h): void {
                $fs->write('export/f.xml.partial', 'BODY-BYTES');
                $h->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<header>', '<footer>');
            },
            'finalize_replaces_existing_final' => function (FakeDiskFilesystem $fs, object $h): void {
                $fs->write('export/f.xml.partial', 'BODY');
                $fs->write('export/f.xml', 'STALE');
                $h->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
            },
            'finalize_missing_partial_throws' => function (FakeDiskFilesystem $fs, object $h): void {
                $h->finalizePartialProductExport('export/absent.partial', 'export/f.xml', '<h>', '<f>');
            },
        ];

        foreach ($cases as $name => $fn) {
            $ref = new FakeDiskFilesystem();
            $dec = new FakeDiskFilesystem();
            $refResult = null;
            $decResult = null;
            $refThrew = null;
            $decThrew = null;
            try {
                $refResult = $fn($ref, new ReferenceHandler($ref));
            } catch (\Throwable $e) {
                $refThrew = get_class($e);
            }
            try {
                $decResult = $fn($dec, makeDecorator($dec, $decoratorClass));
            } catch (\Throwable $e) {
                $decThrew = get_class($e);
            }
            if (($refThrew !== null) !== ($decThrew !== null)) {
                fwrite(STDERR, "FAIL [{$name}]: throw mismatch ref=" . ($refThrew ?? 'null') . ' dec=' . ($decThrew ?? 'null') . "\n");

                return false;
            }
            if ($refThrew !== null && $refThrew !== $decThrew) {
                fwrite(STDERR, "FAIL [{$name}]: exception class mismatch: {$refThrew} vs {$decThrew}\n");

                return false;
            }
            if ($refThrew === null && $refResult !== $decResult) {
                fwrite(STDERR, "FAIL [{$name}]: return mismatch: " . var_export($refResult, true) . ' vs ' . var_export($decResult, true) . "\n");

                return false;
            }
            foreach (['export/f.xml', 'export/f.xml.partial'] as $probe) {
                if ($ref->content($probe) !== $dec->content($probe)) {
                    fwrite(STDERR, "FAIL [{$name}]: byte mismatch for {$probe}: ref=" . strlen($ref->content($probe)) . 'B dec=' . strlen($dec->content($probe)) . "B\n");

                    return false;
                }
            }
            echo "ok: equality[{$name}]" . ($refThrew !== null ? " (both threw {$refThrew})" : '') . "\n";
        }

        // delete-partial failure: BOTH must return false; per the contract the
        // commit already succeeded, so the final is complete and the partial survives.
        $ref = new FakeDiskFilesystem();
        $ref->failDelete = true;
        $ref->write('export/f.xml.partial', 'BODY');
        $refOk = (new ReferenceHandler($ref))->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');

        $dec = new FakeDiskFilesystem();
        $dec->failDelete = true;
        $dec->write('export/f.xml.partial', 'BODY');
        $decOk = makeDecorator($dec)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');

        if ($refOk !== false || $decOk !== false) {
            fwrite(STDERR, "FAIL: delete-failure must return false (ref=" . var_export($refOk, true) . ' dec=' . var_export($decOk, true) . ")\n");

            return false;
        }
        // NOTE: reference (core) semantics differ from the decorator contract on
        // this path — the core deletes the partial BEFORE writing the final, so
        // the reference leaves NO final; the decorator commits first and leaves a
        // COMPLETE final. Both return false; decorator's final is valid and full.
        Check::truthy($dec->content('export/f.xml') === '<h>BODY<f>', 'delete-failure: decorator leaves a COMPLETE final (committed before delete)');
        Check::truthy($dec->fileExists('export/f.xml.partial'), 'delete-failure: decorator keeps partial for idempotent retry');
        echo "ok: equality[finalize_delete_fail] (both false; decorator final complete per contract)\n";

        return true;
    }

    function checkNoFullRead(): void
    {
        $fs = new FakeDiskFilesystem();
        $fs->write('export/big.xml', str_repeat('p', 1024 * 1024));
        $h = makeDecorator($fs);
        $h->writeProductExportContent('TAIL', 'export/big.xml', true);
        Check::truthy($fs->readCalls === 0, 'append never calls read() (no whole-file read)');
        Check::truthy($fs->readStreamCalls === 1, 'append reads via readStream exactly once');
        Check::truthy($fs->content('export/big.xml') === str_repeat('p', 1024 * 1024) . 'TAIL', 'append result bytes correct');
    }

    function checkBigFileAt512M(): void
    {
        $size = 65 * 1024 * 1024; // >64MB
        $fs = new FakeDiskFilesystem();
        $tmp = tempnam(sys_get_temp_dir(), 'hwexp_big_');
        $fh = fopen($tmp, 'wb');
        ftruncate($fh, $size);
        fclose($fh);
        $fs->files['export/huge.xml'] = 'export/huge.xml';
        // place the big file under the fake's path mapping
        $mapper = new \ReflectionMethod($fs, 'path');
        $mapper->setAccessible(true);
        rename($tmp, $mapper->invoke($fs, 'export/huge.xml'));

        $chunk = str_repeat('C', 4 * 1024 * 1024); // 4MB chunk like core continuation
        $h = makeDecorator($fs);
        $h->writeProductExportContent($chunk, 'export/huge.xml', true);

        $peak = memory_get_peak_usage(true);
        $peakMiB = round($peak / 1048576, 2);
        $fileMiB = round($size / 1048576, 2);
        $sizeProbe = fopen($mapper->invoke($fs, 'export/huge.xml'), 'rb');
        $finalSize = (int) (fstat($sizeProbe)['size'] ?? 0);
        fclose($sizeProbe);
        printf(
            "metric: big64 peak=%.2fMiB (file=%sMiB) read_calls=%d read_stream_calls=%d written=%dMiB final_size=%sMiB\n",
            $peakMiB,
            $fileMiB,
            $fs->readCalls,
            $fs->readStreamCalls,
            (int) round($fs->bytesWritten / 1048576),
            round($finalSize / 1048576, 2)
        );
        Check::truthy($fs->readCalls === 0, 'big append never read the whole file into memory');
        Check::truthy($peak < 16 * 1048576, 'peak memory stayed <16MiB while appending 4MiB to a 65MiB file (got ' . $peakMiB . 'MiB)');
        Check::truthy($finalSize === $size + strlen($chunk), '65MiB+4MiB file byte-complete after append');
        unset($chunk);
    }

    function checkFailureSemantics(): void
    {
        // read failure during append: exception propagates, existing file untouched.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'SAFE');
        $fs->failRead = true;
        $threw = false;
        try {
            makeDecorator($fs)->writeProductExportContent('X', 'export/f.xml', true);
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'append read-failure throws (no silent success)');
        Check::truthy($fs->content('export/f.xml') === 'SAFE', 'append read-failure leaves old XML untouched');

        // write failure BEFORE any byte: temp cleanup, previous XML untouched.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'SAFE');
        $fs->failWrite = true;
        $threw = false;
        try {
            makeDecorator($fs)->writeProductExportContent('X', 'export/f.xml', true);
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'append write-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'SAFE', 'append write-failure leaves old XML untouched');
        Check::truthy(!$fs->fileExists('export/f.xml.hwt'), 'append write-failure cleans up the temp file');

        // TORN WRITE (adapter writes some bytes, then dies — real flysystem-local
        // behaviour): it must hit the TEMP only; the previous valid XML survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'SAFE');
        $fs->failAfterPartialWrite = true;
        $threw = false;
        try {
            makeDecorator($fs)->writeProductExportContent(str_repeat('X', 100), 'export/f.xml', true);
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'append torn-write throws');
        Check::truthy($fs->content('export/f.xml') === 'SAFE', 'append torn-write keeps PREVIOUS valid XML byte-identical');
        Check::truthy(!$fs->fileExists('export/f.xml.hwt'), 'append torn-write cleans up the torn temp file');

        // COMMIT failure (move): staged temp is discarded, previous XML survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'SAFE');
        $fs->failMove = true;
        $threw = false;
        try {
            makeDecorator($fs)->writeProductExportContent('NEW', 'export/f.xml', false);
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'append commit-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'SAFE', 'append commit-failure keeps PREVIOUS valid XML byte-identical');
        Check::truthy(!$fs->fileExists('export/f.xml.hwt'), 'append commit-failure cleans up the temp file');

        // overwrite (append=false) write failure: previous valid XML survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'SAFE-FULL-XML');
        $fs->failWrite = true;
        $threw = false;
        try {
            makeDecorator($fs)->writeProductExportContent('NEW', 'export/f.xml', false);
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'overwrite write-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'SAFE-FULL-XML', 'overwrite write-failure keeps PREVIOUS valid XML byte-identical');

        // finalize: delete failure happens AFTER a successful commit, so the NEW
        // final is complete and valid; the partial survives; retry is idempotent.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml.partial', 'BODY');
        $fs->failDelete = true;
        $result = makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        Check::truthy($result === false, 'finalize delete-failure returns false');
        Check::truthy($fs->content('export/f.xml') === '<h>BODY<f>', 'finalize delete-failure leaves the NEW complete final in place');
        Check::truthy($fs->fileExists('export/f.xml.partial'), 'finalize delete-failure keeps partial');
        $fs->failDelete = false; // retry with a working delete (idempotency proof)
        $result = makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        Check::truthy($result === true, 'finalize retry after delete-failure succeeds (idempotent)');
        Check::truthy(!$fs->fileExists('export/f.xml.partial'), 'finalize retry removes the partial');

        // finalize delete-failure WITH a pre-existing final: the final is replaced
        // by the NEW complete one (commit succeeded first), not corrupted.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml.partial', 'BODY');
        $fs->write('export/f.xml', 'PREVIOUS-VALID-FINAL');
        $fs->failDelete = true;
        $result = makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        Check::truthy($result === false, 'finalize delete-failure (existing final) returns false');
        Check::truthy($fs->content('export/f.xml') === '<h>BODY<f>', 'finalize delete-failure (existing final) leaves NEW complete final');
        Check::truthy($fs->fileExists('export/f.xml.partial'), 'finalize delete-failure (existing final) keeps partial');

        // finalize read failure with a pre-existing valid final: final survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml', 'PREVIOUS-VALID-FINAL');
        $fs->failRead = true;
        $threw = false;
        try {
            makeDecorator($fs)->finalizePartialProductExport('export/gone.partial', 'export/f.xml', '<h>', '<f>');
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'finalize read-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'PREVIOUS-VALID-FINAL', 'finalize read-failure keeps PREVIOUS valid final byte-identical');

        // finalize torn write with a pre-existing valid final: final survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml.partial', 'BODY');
        $fs->write('export/f.xml', 'PREVIOUS-VALID-FINAL');
        $fs->failAfterPartialWrite = true;
        $threw = false;
        try {
            makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'finalize torn-write throws');
        Check::truthy($fs->content('export/f.xml') === 'PREVIOUS-VALID-FINAL', 'finalize torn-write keeps PREVIOUS valid final byte-identical');
        Check::truthy(!$fs->fileExists('export/f.xml.hwt'), 'finalize torn-write cleans up the torn temp file');
        Check::truthy($fs->fileExists('export/f.xml.partial'), 'finalize torn-write keeps partial (not yet committed)');

        // finalize COMMIT failure with a pre-existing valid final: final survives.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml.partial', 'BODY');
        $fs->write('export/f.xml', 'PREVIOUS-VALID-FINAL');
        $fs->failMove = true;
        $threw = false;
        try {
            makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'finalize commit-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'PREVIOUS-VALID-FINAL', 'finalize commit-failure keeps PREVIOUS valid final byte-identical');
        Check::truthy(!$fs->fileExists('export/f.xml.hwt'), 'finalize commit-failure cleans up the temp file');
        Check::truthy($fs->fileExists('export/f.xml.partial'), 'finalize commit-failure keeps partial');

        // finalize write failure (before any byte) with a pre-existing final.
        $fs = new FakeDiskFilesystem();
        $fs->write('export/f.xml.partial', 'BODY');
        $fs->write('export/f.xml', 'PREVIOUS-VALID-FINAL');
        $fs->failWrite = true;
        $threw = false;
        try {
            makeDecorator($fs)->finalizePartialProductExport('export/f.xml.partial', 'export/f.xml', '<h>', '<f>');
        } catch (\Throwable) {
            $threw = true;
        }
        Check::truthy($threw, 'finalize write-failure throws');
        Check::truthy($fs->content('export/f.xml') === 'PREVIOUS-VALID-FINAL', 'finalize write-failure keeps PREVIOUS valid final byte-identical');
    }

    function checkDelegation(): void
    {
        $inner = new RecordingInnerHandler('export/proxied.xml');
        $d = new \Hollywool\Export\Service\StreamingProductExportFileHandler($inner, new FakeDiskFilesystem());
        Check::truthy($d->getFilePath(new ProductExportEntity()) === 'export/proxied.xml', 'getFilePath delegates to decorated handler');
        Check::truthy($d->isValidFile('x', new ExportBehavior(), new ProductExportEntity()) === true, 'isValidFile delegates to decorated handler');
        Check::truthy($inner->getFilePathCalls === 1 && $inner->isValidFileCalls === 1, 'delegation actually reached inner handler');
    }

    function checkDiRouting(): void
    {
        // Pinned core fragment (6.7.12.1 product_export.xml, sha256 bc94098c…): the
        // concrete service the decorator must target, with its filesystem argument.
        $coreXml = <<<'XML'
<container>
  <services>
    <service id="Shopware\Core\Content\ProductExport\Service\ProductExportFileHandler">
      <argument type="service" id="shopware.filesystem.private"/>
      <argument type="string">%product_export.directory%</argument>
      <argument type="service" id="Psr\Clock\ClockInterface"/>
    </service>
  </services>
</container>
XML;

        $xml = simplexml_load_file(HWEXP_SERVICES_XML);
        Check::truthy($xml !== false, 'plugin services.xml parses');

        $core = simplexml_load_string($coreXml);
        Check::truthy($core !== false, 'core fixture parses');
        $coreIds = [];
        $coreFirstArg = [];
        foreach ($core->services->service as $svc) {
            $id = (string) $svc['id'];
            $coreIds[$id] = true;
            if (isset($svc->argument[0])) {
                $coreFirstArg[$id] = [
                    'type' => (string) $svc->argument[0]['type'],
                    'id' => (string) $svc->argument[0]['id'],
                ];
            }
        }

        $decorates = null;
        $decoratorService = null;
        $aliasFound = null;
        foreach ($xml->services->service as $svc) {
            if (isset($svc['decorates'])) {
                $decorates = (string) $svc['decorates'];
                $decoratorService = $svc;
            }
            if ((string) $svc['id'] === CORE_INTERFACE_ID) {
                $aliasFound = (string) $svc['alias'];
            }
        }

        Check::truthy($decorates !== null, 'services.xml declares a decorated service');
        Check::truthy($decorates === CORE_DECORATED_ID, 'decorates targets the CONCRETE core handler id, not the interface');
        Check::truthy(isset($coreIds[$decorates]), 'decorated id exists in the pinned core product_export.xml');
        Check::truthy($coreFirstArg[$decorates]['type'] === 'service' && $coreFirstArg[$decorates]['id'] === 'shopware.filesystem.private', 'core handler is injected with shopware.filesystem.private (injection fact)');

        // Decorator args: [0] = .inner, [1] = same filesystem as core.
        $args = [];
        foreach ($decoratorService->argument as $arg) {
            $args[] = ['type' => (string) $arg['type'], 'id' => (string) $arg['id']];
        }
        Check::truthy(count($args) === 2, 'decorator takes exactly two arguments');
        Check::truthy($args[0]['type'] === 'service' && $args[0]['id'] === DECORATOR_ID . '.inner', 'first argument is the decorated service (.inner)');
        Check::truthy($args[1]['type'] === 'service' && $args[1]['id'] === 'shopware.filesystem.private', 'decorator writes to the SAME filesystem as the core handler');

        Check::truthy($aliasFound === CORE_DECORATED_ID, 'interface alias points at the decorated concrete id (interface adapter)');

        // The decorator class really implements the core interface (in-memory).
        Check::truthy(class_exists(DECORATOR_ID), 'decorator class is loadable');
        Check::truthy(in_array(CORE_INTERFACE_ID, class_implements(DECORATOR_ID), true), 'decorator implements core ProductExportFileHandlerInterface');

        // Signature parity, method by method, against the pinned interface.
        $refIface = new \ReflectionClass(CORE_INTERFACE_ID);
        $refDec = new \ReflectionClass(DECORATOR_ID);
        foreach ($refIface->getMethods() as $m) {
            $dm = $refDec->getMethod($m->getName());
            Check::truthy($dm->getNumberOfParameters() === $m->getNumberOfParameters(), 'signature parity: ' . $m->getName() . ' parameter count');
            foreach ($m->getParameters() as $i => $p) {
                $dp = $dm->getParameters()[$i];
                Check::truthy($dp->getName() === $p->getName(), 'signature parity: ' . $m->getName() . ' param#' . $i . ' name');
                Check::truthy($dp->isDefaultValueAvailable() === $p->isDefaultValueAvailable(), 'signature parity: ' . $m->getName() . ' param#' . $i . ' default');
                Check::truthy($dp->getType()?->__toString() === $p->getType()?->__toString(), 'signature parity: ' . $m->getName() . ' param#' . $i . ' type');
            }
            Check::truthy($dm->getReturnType()?->__toString() === $m->getReturnType()?->__toString(), 'signature parity: ' . $m->getName() . ' return type');
        }

        // Decorator must not type-hint the CONCRETE core class anywhere in its file
        // (2026-10-08 lesson: concrete-class hints on decorated services break
        // container compilation when the decorator replaces the concrete service).
        $src = (string) file_get_contents(HWEXP_DECORATOR_FILE);
        Check::truthy(strpos($src, 'use Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportFileHandler;') === false, 'no concrete-class use/import in decorator source');
    }

    function checkMutationGate(): void
    {
        // Load a mutated copy of the REAL decorator file: class renamed and the
        // prefix copy dropped at BOTH sites. The equality suite MUST go red.
        $src = (string) file_get_contents(HWEXP_DECORATOR_FILE);
        $mutated = str_replace(
            ['class StreamingProductExportFileHandler', 'stream_copy_to_stream($stream, $temp);'],
            ['class StreamingProductExportFileHandlerMutated', '// mutated: prefix dropped'],
            $src
        );
        Check::truthy(
            strpos($mutated, '// mutated: prefix dropped') !== false && strpos($mutated, 'StreamingProductExportFileHandlerMutated') !== false,
            'mutation actually applied to a copy of the real decorator source'
        );
        $tmpFile = tempnam(sys_get_temp_dir(), 'hwexp_mut_') . '.php';
        file_put_contents($tmpFile, $mutated);
        require $tmpFile;
        unlink($tmpFile);

        $red = !runEqualitySuite('Hollywool\Export\Service\StreamingProductExportFileHandlerMutated');
        Check::truthy($red, 'negative mutation (dropped prefix) turns the byte-equality gate RED');
    }

    // ---- main ----
    if (PHP_SAPI !== 'cli') {
        fwrite(STDERR, 'cli only' . PHP_EOL);
        exit(1);
    }
    if (!is_file(HWEXP_DECORATOR_FILE)) {
        fwrite(STDERR, 'decorator file missing: ' . HWEXP_DECORATOR_FILE . PHP_EOL);
        exit(1);
    }
    require HWEXP_DECORATOR_FILE;

    if (in_array('--mutate', $argv ?? [], true)) {
        checkMutationGate();
        echo 'ok' . PHP_EOL;
        exit(0);
    }

    Check::truthy(runEqualitySuite(DECORATOR_ID), 'byte equality append/finalize vs core reference');
    checkNoFullRead();
    checkBigFileAt512M();
    checkFailureSemantics();
    checkDelegation();
    checkDiRouting();

    echo 'ok' . PHP_EOL;
    exit(0);
}
