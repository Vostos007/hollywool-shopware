<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

final class ContentPanelNavigableUrl
{
    public static function accept(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
            if (str_contains($trimmed, '..')) {
                return null;
            }

            return $trimmed;
        }

        if (preg_match('#^(mailto:|tel:)#i', $trimmed) === 1) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || !isset($parts['scheme'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);

        return ($scheme === 'http' || $scheme === 'https') ? $trimmed : null;
    }
}