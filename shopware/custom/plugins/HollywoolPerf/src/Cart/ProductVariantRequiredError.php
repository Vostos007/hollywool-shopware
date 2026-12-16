<?php declare(strict_types=1);

namespace Hollywool\Perf\Cart;

use Shopware\Core\Checkout\Cart\Error\Error;

final class ProductVariantRequiredError extends Error
{
    public const ERROR_CODE = 'PRODUCT_VARIANT_REQUIRED';

    public function __construct(
        private readonly string $productId,
        private readonly string $name,
    ) {
        parent::__construct(\sprintf('Please select a variant of "%s" before adding it to the cart.', $name));
    }

    public function getId(): string
    {
        return self::ERROR_CODE . '-' . $this->productId;
    }

    public function getMessageKey(): string
    {
        return 'product-variant-required';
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
        return ['name' => $this->name];
    }
}
