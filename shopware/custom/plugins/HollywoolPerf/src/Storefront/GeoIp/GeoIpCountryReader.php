<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\GeoIp;

use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves a visitor's ISO-3166 country from DB-IP Country Lite (CC-BY 4.0) —
 * attribution in footer via FooterAttributionSubscriber.
 * Graceful no-op when mmdb is missing or IP is private/unknown.
 *
 * Two callers share this reader: the checkout country preselect and the locale
 * suggestion endpoint. One copy means a change to the database path cannot fix
 * one caller and leave the other reading a file that is no longer there.
 */
class GeoIpCountryReader implements VisitorCountrySource
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
    ) {
    }

    public function fromRequest(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        // Only the address the request actually arrived from. CF-Connecting-IP used
        // to be read ahead of it, but no proxy in front of the shop sends that
        // header. A header no trusted proxy sends is a header anyone can send, and
        // it let a visitor assign themselves any country. getClientIp() already honours Symfony's
        // trusted_proxies; if Cloudflare is ever put in front, its subnets go there
        // rather than a hand-read header.
        $ip = $request->getClientIp();
        if (!$ip || $ip === '127.0.0.1' || $ip === '::1') {
            return null;
        }

        return $this->lookupIso($ip);
    }

    public function countryIso(Request $request): ?string
    {
        return $this->fromRequest($request);
    }

    public function lookupIso(string $ip): ?string
    {
        $dbPath = $this->projectDir . '/var/geoip/GeoLite2-Country.mmdb';
        if (!file_exists($dbPath)) {
            return null;
        }
        try {
            $reader = new Reader($dbPath);
            $record = $reader->country($ip);
            return $record->country->isoCode;
        } catch (AddressNotFoundException | \InvalidArgumentException) {
            // An address the database does not know is an everyday event, not a fault.
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('hollywool.geoip.lookup_failed', ['exception' => $e]);

            return null;
        }
    }
}
