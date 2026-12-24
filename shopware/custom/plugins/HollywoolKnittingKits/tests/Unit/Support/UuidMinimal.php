<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Uuid;

/** Minimal Uuid::isValid for plugin self-tests without full Shopware vendor. */
final class Uuid
{
    public static function isValid(?string $id): bool
    {
        if ($id === null || $id === '') {
            return false;
        }

        return (bool) preg_match(
            '/^[0-9a-f]{32}$/i',
            str_replace('-', '', $id),
        );
    }

    public static function fromHexToBytesList(array $ids): array
    {
        return array_map(hex2bin(...), $ids);
    }

    public static function randomHex(): string
    {
        return bin2hex(random_bytes(16));
    }
}
