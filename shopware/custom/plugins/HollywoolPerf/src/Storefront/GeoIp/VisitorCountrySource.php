<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\GeoIp;

use Symfony\Component\HttpFoundation\Request;

/**
 * Where the visitor connects from, as an ISO-3166 alpha-2 code, or null when unknown.
 *
 * The shop's source is the GeoIP database (GeoIpCountryReader). The interface exists so the
 * automatic delivery country can be tested and run on a local stand with a fixed answer,
 * without a database and without reading anything the client may set (header, query, cookie).
 */
interface VisitorCountrySource
{
    public function countryIso(Request $request): ?string;
}
