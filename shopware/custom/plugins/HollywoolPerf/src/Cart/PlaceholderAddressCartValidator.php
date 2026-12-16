<?php declare(strict_types=1);

namespace Hollywool\Perf\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartValidatorInterface;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The Google sign-up plugin registers customers with '-' as street, zipcode and city;
 * the native AddressValidator does not look at those fields, so the order is blocked here.
 */
final class PlaceholderAddressCartValidator implements CartValidatorInterface
{
    private const PLACEHOLDER = '-';

    public function validate(Cart $cart, ErrorCollection $errors, SalesChannelContext $context): void
    {
        $addresses = [
            $context->getCustomer()?->getActiveBillingAddress(),
            $context->getShippingLocation()->getAddress(),
        ];

        foreach ($addresses as $address) {
            if ($address !== null
                && (trim($address->getStreet()) === self::PLACEHOLDER
                    || trim((string) $address->getZipcode()) === self::PLACEHOLDER)) {
                $errors->add(new PlaceholderAddressError());

                return;
            }
        }
    }
}
