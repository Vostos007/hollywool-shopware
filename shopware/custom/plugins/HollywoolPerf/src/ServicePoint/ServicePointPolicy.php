<?php declare(strict_types=1);

namespace Hollywool\Perf\ServicePoint;

final class ServicePointPolicy
{
    private const MAX_POINTS = 24;

    private const POINT_FIELDS = [
        'code',
        'is_active',
        'shop_type',
        'general_shop_type',
        'carrier_name',
        'distance',
        'formatted_opening_times',
    ];

    /** @param array<string, mixed> $query */
    public function searchAddress(array $query, ?string $fallback): string
    {
        if (array_diff(array_keys($query), ['address']) !== []) {
            throw new \DomainException('invalid search parameters');
        }

        $address = $query['address'] ?? $fallback;
        if (!is_string($address)) {
            throw new \DomainException('invalid address');
        }

        $address = trim(preg_replace('/\s+/u', ' ', $address) ?? '');
        if (mb_strlen($address) < 2 || mb_strlen($address) > 120) {
            throw new \DomainException('invalid address');
        }

        return $address;
    }

    public function country(string $country): string
    {
        $country = strtoupper(trim($country));
        if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new \DomainException('invalid country');
        }

        return $country;
    }

    /**
     * @param array<mixed> $rawPoints
     * @return array<string, array<string, mixed>>
     */
    public function normalizePoints(array $rawPoints, string $country): array
    {
        if (!array_is_list($rawPoints)) {
            throw new \DomainException('invalid upstream response');
        }

        $country = $this->country($country);
        $points = [];

        foreach ($rawPoints as $rawPoint) {
            $point = is_array($rawPoint) ? $this->normalizePoint($rawPoint, $country) : null;
            if ($point === null) {
                continue;
            }

            $points[(string) $point['id']] = $point;
            if (count($points) >= self::MAX_POINTS) {
                break;
            }
        }

        if ($rawPoints !== [] && $points === []) {
            throw new \DomainException('invalid upstream response');
        }

        return $points;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, array<string, mixed>> $sessionPoints
     * @return array<string, mixed>
     */
    public function selection(array $payload, string $csrfHeader, ?string $sessionCsrf, array $sessionPoints): array
    {
        if ($sessionCsrf === null || $csrfHeader === '' || !hash_equals($sessionCsrf, $csrfHeader)) {
            throw new \DomainException('invalid session token');
        }

        if (array_keys($payload) !== ['servicePointId']) {
            throw new \DomainException('invalid selection');
        }

        $id = $payload['servicePointId'];
        if ((!is_int($id) && !is_string($id)) || preg_match('/^[1-9][0-9]*$/D', (string) $id) !== 1) {
            throw new \DomainException('invalid selection');
        }

        $point = $sessionPoints[(string) $id] ?? null;
        if (!is_array($point)) {
            throw new \DomainException('invalid selection');
        }

        return $point;
    }

    /** Ticket 09: DHL Packstation/Filiale for Germany; UPS Access Point stays everywhere else. */
    public function carrier(string $country): string
    {
        return strtoupper($country) === 'DE' ? 'dhl' : 'ups';
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private function normalizePoint(array $raw, string $country): ?array
    {
        $carrier = $this->carrier($country);
        $id = $raw['id'] ?? null;
        if ((!is_int($id) && !is_string($id)) || preg_match('/^[1-9][0-9]*$/D', (string) $id) !== 1) {
            return null;
        }

        $required = [];
        foreach (['name', 'street', 'postal_code', 'city', 'carrier', 'country'] as $field) {
            $value = $raw[$field] ?? null;
            if (!is_scalar($value) || trim((string) $value) === '') {
                return null;
            }
            $required[$field] = trim((string) $value);
        }

        if (strtolower($required['carrier']) !== $carrier || strtoupper($required['country']) !== $country) {
            return null;
        }

        $latitude = $raw['latitude'] ?? null;
        $longitude = $raw['longitude'] ?? null;
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }
        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        $point = [
            'id' => (int) $id,
            'name' => $required['name'],
            'street' => $required['street'],
            'house_number' => is_scalar($raw['house_number'] ?? null) ? trim((string) $raw['house_number']) : '',
            'postal_code' => $required['postal_code'],
            'city' => $required['city'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'carrier' => $carrier,
            'country' => $country,
            'to_post_number' => '',
        ];

        foreach (self::POINT_FIELDS as $field) {
            $value = $raw[$field] ?? null;
            if (is_scalar($value) || is_array($value) || $value === null) {
                $point[$field] = $value;
            }
        }

        return $point;
    }
}
