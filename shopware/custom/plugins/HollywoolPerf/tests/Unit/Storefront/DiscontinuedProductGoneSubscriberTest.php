<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront;

use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\Subscriber\DiscontinuedProductGoneSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Unit tests for the /detail/{productId} leak fix in
 * DiscontinuedProductGoneSubscriber.
 *
 * Shopware resolves /detail/{id} by id and answers 200 with a working buy
 * button even for a retired product. The subscriber must downgrade that to 410
 * (empty body), while leaving a live product on the same route at 200.
 */
class DiscontinuedProductGoneSubscriberTest extends TestCase
{
    private function subscriber(mixed $activeRow): DiscontinuedProductGoneSubscriber
    {
        $conn = $this->createMock(Connection::class);
        // productIsRetired() reads `active` via fetchOne; return one canned value.
        $conn->method('fetchOne')->willReturn($activeRow);

        return new DiscontinuedProductGoneSubscriber($conn, new NullLogger());
    }

    private function detailEvent(int $status, ?string $productId, bool $main = true): ResponseEvent
    {
        $request = new Request();
        $request->attributes->set('_route', 'frontend.detail.page');
        if ($productId !== null) {
            $request->attributes->set('productId', $productId);
        }

        return new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            $main ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST,
            new Response('<html>product page with buy button</html>', $status)
        );
    }

    public function test_retired_product_on_detail_route_is_410_with_empty_body(): void
    {
        $subscriber = $this->subscriber('0'); // active = 0 -> retired
        $event = $this->detailEvent(200, '10ad6ad27de25997a522b8a79c814f15');

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(410, $event->getResponse()->getStatusCode());
        $this->assertSame('', $event->getResponse()->getContent(), 'buy button must be gone, not just the status');
    }

    public function test_live_product_on_detail_route_stays_200(): void
    {
        $subscriber = $this->subscriber('1'); // active = 1 -> live
        $event = $this->detailEvent(200, '10ad6ad27de25997a522b8a79c814f15');

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(200, $event->getResponse()->getStatusCode());
        $this->assertNotSame('', $event->getResponse()->getContent());
    }

    public function test_hyphenated_uuid_productid_is_normalised(): void
    {
        $subscriber = $this->subscriber('0');
        $event = $this->detailEvent(200, '10ad6ad2-7d25-4997-a522-b8a79c814f15');

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(410, $event->getResponse()->getStatusCode());
    }

    public function test_detail_route_without_productid_is_left_alone(): void
    {
        $subscriber = $this->subscriber('0');
        $event = $this->detailEvent(200, null);

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(200, $event->getResponse()->getStatusCode());
    }

    public function test_non_detail_route_200_is_left_alone(): void
    {
        $subscriber = $this->subscriber('0');
        $request = new Request();
        $request->attributes->set('_route', 'frontend.checkout.cart.page');
        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', 200)
        );

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(200, $event->getResponse()->getStatusCode());
    }

    public function test_sub_request_is_skipped(): void
    {
        $subscriber = $this->subscriber('0');
        $event = $this->detailEvent(200, '10ad6ad27de25997a522b8a79c814f15', false);

        $subscriber->markRetiredProductUrlsAsGone($event);

        $this->assertSame(200, $event->getResponse()->getStatusCode());
    }
}
