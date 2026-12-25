<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\GeoIp;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * A visitor's country only counts when the native country route returns it: that route
 * filters active countries to the ones allowed for this sales channel, which is exactly the
 * list the cart and the checkout offer. Shared by the card's shipping quote and the automatic
 * delivery country, so both agree on what "a country we sell to" means.
 */
class SalesCountryLookup
{
    public function __construct(private readonly AbstractCountryRoute $countryRoute)
    {
    }

    public function byIso(string $iso, SalesChannelContext $context): ?CountryEntity
    {
        $countries = $this->countryRoute->load(new Request(), new Criteria(), $context)->getCountries();
        foreach ($countries as $country) {
            // A country bound to the channel for pattern PDFs only (shippingAvailable=false, owner 24.12)
            // is not a delivery country: switching a visitor's context to it would show the whole shop
            // tax-free and quote a tariff that does not exist.
            if (!$country->getShippingAvailable()) {
                continue;
            }
            if (strtoupper((string) $country->getIso()) === strtoupper($iso)) {
                return $country;
            }
        }

        return null;
    }
}
