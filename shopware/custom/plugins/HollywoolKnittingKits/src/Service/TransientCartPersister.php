<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Service;

use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Used only by the candidate calculation graph; never writes the real cart. */
final class TransientCartPersister extends AbstractCartPersister
{
    public function getDecorated(): AbstractCartPersister { throw new \LogicException('No persistent delegate'); }
    public function exists(string $token, SalesChannelContext $context): bool { return false; }
    public function load(string $token, SalesChannelContext $context): Cart { throw CartException::tokenNotFound($token); }
    public function save(Cart $cart, SalesChannelContext $context): void {}
    public function delete(string $token, SalesChannelContext $context): void {}
    public function replace(string $oldToken, string $newToken, SalesChannelContext $context): void {}
}
