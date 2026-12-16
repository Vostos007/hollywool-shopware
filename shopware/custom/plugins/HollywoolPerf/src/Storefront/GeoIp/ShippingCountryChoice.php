<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\GeoIp;

/**
 * The guest submitted a delivery country (cart country form or checkout address, both through
 * the native context switch). From then on the context's country is the buyer's, even when it
 * is the sales channel's default: "Germany" picked on purpose is not "Germany" by default, and
 * the card's quote must not steer a buyer who chose it back to the country they connect from
 * (review round 3, finding 1, 07.12).
 *
 * Written by VisitorShippingCountrySubscriber, read by ShippingQuoteController. One flag in the
 * session; nothing about the visitor is stored.
 */
final class ShippingCountryChoice
{
    public const SESSION_KEY = 'hollywool.shipping_country_chosen';
}
