<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Reviews default to the page language (owner decision 03.10: the same review
 * must not appear four times in a row - once per translation - and the counter
 * must not count all four).
 *
 * The core ProductReviewLoader already provides the whole mechanism: the
 * request parameter `language=filter-language` becomes an
 * EqualsFilter('languageId', context language), and the languageMatrix
 * aggregation yields totalReviewsInCurrentLanguage. What the core lacks is a
 * default: without the parameter every storefront review surface shows all
 * translations at once. This subscriber arms the parameter for the two
 * storefront surfaces that render reviews - the PDP (the CMS
 * product-description-reviews element hands the main request to the loader)
 * and the frontend.product.reviews AJAX list. An explicit buyer choice always
 * wins: the plugin's review.html.twig override submits `language=all` for
 * "all languages", so an explicit opt-out is distinguishable from "no choice
 * yet" and the fuse does not re-arm itself over it.
 *
 * Rollback: unregister this service - the core falls back to showing every
 * translation. No review data is touched.
 */
class ReviewLanguageDefaultSubscriber implements EventSubscriberInterface
{
    public const LANGUAGE_PARAMETER = 'language';
    public const FILTER_LANGUAGE = 'filter-language';
    public const ALL_LANGUAGES = 'all';
    private const REVIEW_ROUTES = ['frontend.detail.page', 'frontend.product.reviews'];

    public static function getSubscribedEvents(): array
    {
        // Default priority 0 runs after RouterListener (32): the route name
        // must already be resolved when this fires.
        return [KernelEvents::REQUEST => 'onKernelRequest'];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        // Main request AND sub-request alike: after a logged-in shopper saves a
        // review (or hits validation errors) Shopware forwards to
        // frontend.product.reviews as a SUB-request, and the native form posts
        // no language choice - without arming here the AJAX-replaced list
        // would show every translation again (returned PR thread). The route
        // check below is the only scoping this fuse needs.
        $request = $event->getRequest();
        if (!\in_array((string) $request->attributes->get('_route'), self::REVIEW_ROUTES, true)) {
            return;
        }

        // Explicit buyer choice: `filter-language` (toggle on) or `all`
        // (toggle off). Both pass through untouched; only an absent parameter
        // is the "no choice yet" state the fuse answers with the default.
        $explicit = $request->query->get(self::LANGUAGE_PARAMETER)
            ?? $request->request->get(self::LANGUAGE_PARAMETER);
        if (\is_string($explicit) && $explicit !== '') {
            return;
        }

        // The query bag is read first by the core RequestParamHelper, so one
        // bag serves the initial PDP GET and the AJAX POST pagination alike.
        $request->query->set(self::LANGUAGE_PARAMETER, self::FILTER_LANGUAGE);
    }
}
