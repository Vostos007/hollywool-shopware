<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

final class NotifyMeCartLink
{
    private const MAX_QUANTITY = 100;

    public function __construct(private readonly string $secret)
    {
    }

    public function build(
        string $baseUrl,
        string $salesChannelId,
        string $productId,
        int $quantity,
        int $expiresAt
    ): string
    {
        $this->validate($salesChannelId, $productId, $quantity, $expiresAt);
        if (!str_starts_with($baseUrl, 'https://')) {
            throw new \InvalidArgumentException('invalid base url');
        }

        $query = http_build_query([
            'salesChannel' => $salesChannelId,
            'product' => $productId,
            'quantity' => $quantity,
            'expires' => $expiresAt,
            'signature' => $this->signature($baseUrl, $salesChannelId, $productId, $quantity, $expiresAt),
        ]);

        return rtrim($baseUrl, '/') . '/hw/notify-me/cart?' . $query;
    }

    /** @return array{productId:string,quantity:int} */
    public function verify(
        array $query,
        int $now,
        string $baseUrl,
        string $salesChannelId
    ): array
    {
        $linkSalesChannelId = (string) ($query['salesChannel'] ?? '');
        $productId = (string) ($query['product'] ?? '');
        $quantity = filter_var($query['quantity'] ?? null, \FILTER_VALIDATE_INT);
        $expiresAt = filter_var($query['expires'] ?? null, \FILTER_VALIDATE_INT);
        $signature = (string) ($query['signature'] ?? '');
        if ($quantity === false || $expiresAt === false) {
            throw new \InvalidArgumentException('invalid link');
        }
        $this->validate($linkSalesChannelId, $productId, $quantity, $expiresAt);
        if (!hash_equals($salesChannelId, $linkSalesChannelId)) {
            throw new \InvalidArgumentException('invalid sales channel');
        }
        if ($expiresAt < $now) {
            throw new \InvalidArgumentException('link expired');
        }
        if (!hash_equals(
            $this->signature($baseUrl, $salesChannelId, $productId, $quantity, $expiresAt),
            $signature
        )) {
            throw new \InvalidArgumentException('invalid signature');
        }

        return ['productId' => $productId, 'quantity' => $quantity];
    }

    private function validate(
        string $salesChannelId,
        string $productId,
        int $quantity,
        int $expiresAt
    ): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $salesChannelId) !== 1) {
            throw new \InvalidArgumentException('invalid sales channel');
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $productId) !== 1) {
            throw new \InvalidArgumentException('invalid product id');
        }
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new \InvalidArgumentException('invalid quantity');
        }
        if ($expiresAt <= 0) {
            throw new \InvalidArgumentException('invalid expiry');
        }
    }

    private function signature(
        string $baseUrl,
        string $salesChannelId,
        string $productId,
        int $quantity,
        int $expiresAt
    ): string
    {
        $payload = rtrim($baseUrl, '/') . ':' . $salesChannelId . ':'
            . $productId . ':' . $quantity . ':' . $expiresAt;

        return hash_hmac('sha256', $payload, $this->secret);
    }
}
