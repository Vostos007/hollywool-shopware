<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Import;

use DomainException;
use InvalidArgumentException;

/**
 * Internal PDF intake boundary. Inputs are mapped from native Shopware entities
 * by a trusted adapter, not from a request. No file URL or path is accepted here.
 */
final readonly class PatternImportPreflight
{
    public function __construct(private int $maxBytes = 67_108_864)
    {
        if ($this->maxBytes < 9 || $this->maxBytes === PHP_INT_MAX) {
            throw new InvalidArgumentException('invalid_pdf_size_limit');
        }
    }

    /**
     * @param array{kind: string, type: string, parent: bool} $product
     * @param list<array{id: string, mime: ?string, private: bool}> $downloads Native rows belonging to this exact product/version.
     * @return 'not_a_pattern_parent'|'selection_required'|'download_not_bound'|'not_private_pdf'|'ready'
     */
    public function select(array $product, array $downloads, ?string $selectedDownloadId): string
    {
        if ($product['kind'] !== 'pattern' || $product['type'] !== 'digital' || !$product['parent']) {
            return 'not_a_pattern_parent';
        }

        // No guessing from the language of the storefront, file name or list order.
        if ($selectedDownloadId === null || $selectedDownloadId === '') {
            return 'selection_required';
        }

        $selected = null;
        foreach ($downloads as $download) {
            if ($download['id'] !== $selectedDownloadId) {
                continue;
            }
            if ($selected !== null) {
                return 'download_not_bound';
            }
            $selected = $download;
        }
        if ($selected === null) {
            return 'download_not_bound';
        }
        if ($selected['private'] !== true || $selected['mime'] !== 'application/pdf') {
            return 'not_private_pdf';
        }

        return 'ready';
    }

    /**
     * @param array{kind: string, type: string, parent: bool} $product
     * @param list<array{id: string, mime: ?string, private: bool}> $downloads
     * @param callable(string): resource $openPrivate Open a fresh native private stream for the selected download ID.
     * @return array{status: string, sha256?: string, size?: int}
     */
    public function inspect(array $product, array $downloads, string $selectedDownloadId, callable $openPrivate): array
    {
        $status = $this->select($product, $downloads, $selectedDownloadId);
        if ($status !== 'ready') {
            return ['status' => $status];
        }

        $stream = $openPrivate($selectedDownloadId);
        try {
            return ['status' => 'fingerprinted'] + $this->fingerprint($stream);
        } finally {
            if (\is_resource($stream) && get_resource_type($stream) === 'stream') {
                fclose($stream);
            }
        }
    }

    /**
     * This does not validate PDF structure, discover charts or publish.
     *
     * @param resource $stream
     * @return array{sha256: string, size: int}
     */
    private function fingerprint(mixed $stream): array
    {
        if (!\is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new DomainException('invalid_stream');
        }

        $hash = hash_init('sha256');
        $size = 0;
        $header = '';
        while (!feof($stream)) {
            $chunk = @fread($stream, min(65536, $this->maxBytes - $size + 1));
            if ($chunk === false || ($chunk === '' && !feof($stream))) {
                throw new DomainException('pdf_read_failed');
            }

            $size += \strlen($chunk);
            if ($size > $this->maxBytes) {
                throw new DomainException('pdf_size_limit');
            }

            if (\strlen($header) < 9) {
                $header .= substr($chunk, 0, 9 - \strlen($header));
                if (\strlen($header) === 9 && !preg_match('/\A%PDF-(1\.[0-7]|2\.0)[\r\n]\z/', $header)) {
                    throw new DomainException('invalid_pdf_header');
                }
            }

            hash_update($hash, $chunk);
        }

        if (\strlen($header) < 9) {
            throw new DomainException('invalid_pdf_header');
        }

        return ['sha256' => hash_final($hash), 'size' => $size];
    }
}
