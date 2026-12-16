<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Removes the "Theme by TC-Innovations" credit injected by FreeTheme One.
 * Plugin-level Twig override does not win against the App's theme/tcinn.html.twig,
 * so we strip the credit at the response layer instead.
 */
class StripThemeCreditSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['stripCredit', -30],
        ];
    }

    public function stripCredit(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        if (!$response->isSuccessful() || !str_contains((string) $response->headers->get('content-type'), 'text/html')) {
            return;
        }

        $content = $response->getContent();
        if (!\is_string($content) || $content === '') {
            return;
        }

        $updated = preg_replace(
            '/\\s*Theme by <a[^>]*tc-innovations[^>]*>[^<]*<\\/a>/i',
            '',
            $content,
            1
        );

        if (!\is_string($updated) || $updated === $content) {
            return;
        }

        $response->setContent($updated);
        $response->headers->remove('Content-Length');
    }
}
