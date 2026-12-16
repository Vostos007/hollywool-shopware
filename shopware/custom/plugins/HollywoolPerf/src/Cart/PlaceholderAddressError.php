<?php declare(strict_types=1);

namespace Hollywool\Perf\Cart;

use Shopware\Core\Checkout\Cart\Error\Error;

final class PlaceholderAddressError extends Error
{
    public const ERROR_CODE = 'PLACEHOLDER_ADDRESS';

    public function __construct()
    {
        parent::__construct('The billing or delivery address is still a sign-up placeholder.');
    }

    public function getId(): string
    {
        return self::ERROR_CODE;
    }

    public function getMessageKey(): string
    {
        return 'placeholder-address';
    }

    public function getLevel(): int
    {
        return self::LEVEL_ERROR;
    }

    public function blockOrder(): bool
    {
        return true;
    }

    public function getParameters(): array
    {
        return [];
    }
}
