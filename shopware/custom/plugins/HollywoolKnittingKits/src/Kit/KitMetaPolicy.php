<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Indexing rules of the kit page. One address per kit: /kit/<key>/ with the slash. The address
 * without the slash redirects to it; the size and the choices are state of the form and point to
 * it with a canonical link. The channel's own robots setting is not overwritten on a read.
 */
final class KitMetaPolicy
{
    /** The path decides, not the route name: both routes share one action and the name is not reliable there. */
    public function needsSlashRedirect(string $path, string $method): bool
    {
        return !str_ends_with($path, '/') && \in_array(strtoupper($method), ['GET', 'HEAD'], true);
    }

    /** @return string|null robots value to set, or null to leave what the channel and HollywoolPerf decide */
    public function robots(bool $isPost): ?string
    {
        return $isPost ? 'noindex,follow' : null;
    }
}
