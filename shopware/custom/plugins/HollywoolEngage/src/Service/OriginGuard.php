<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * Same site check for the door opening POST: the Origin header must carry the shop
 * host. The origin is parsed completely: only http or https schemes pass, an origin
 * with user info is refused, the host is compared with the request host case
 * insensitively and the port is not compared. A missing or foreign Origin is refused
 * before anything is read or written.
 */
final class OriginGuard
{
    public function allows(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        if (!\is_string($origin) || $origin === '') {
            return false;
        }
        $parts = parse_url($origin);
        if ($parts === false) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = $parts['host'] ?? '';
        if ($host === '') {
            return false;
        }

        return strcasecmp($host, $request->getHost()) === 0;
    }
}
