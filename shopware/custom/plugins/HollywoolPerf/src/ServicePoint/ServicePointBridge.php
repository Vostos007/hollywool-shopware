<?php declare(strict_types=1);

namespace Hollywool\Perf\ServicePoint;

interface ServicePointBridge
{
    public function publicKey(): ?string;

    /** @return array<string, mixed>|null */
    public function selected(string $customerNumber): ?array;

    /** @param array<string, mixed> $point */
    public function save(string $customerNumber, array $point): void;
}
