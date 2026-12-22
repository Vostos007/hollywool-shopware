<?php declare(strict_types=1);

namespace Psr\Log {
    interface LoggerInterface { public function warning(string|\Stringable $message, array $context = []): void; }
    class TestLogger implements LoggerInterface { public array $messages = []; public function warning(string|\Stringable $message, array $context = []): void { $this->messages[] = [(string) $message, $context]; } }
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private ?object $customer, private string $channel = 'channel', private string $iso = 'EUR') {}
        public function getCustomer(): ?object { return $this->customer; }
        public function getSalesChannelId(): string { return $this->channel; }
        public function getCurrency(): object { return new class($this->iso) { public function __construct(private string $iso) {} public function getFactor(): float { return 1.0; } public function getIsoCode(): string { return $this->iso; } }; }
    }
}
namespace Twig\Extension { abstract class AbstractExtension {} }
namespace Twig { class TwigFunction { public function __construct(public string $name, public \Closure $callable) {} } }
namespace Hollywool\Engage\Service {
    class BudgetCapService {
        public ?int $remaining = 5;
        public bool $fail = false;
        public array $reads = [];
        public function remainingForCustomer(string $customer, string $channel): ?int {
            $this->reads[] = [$customer, $channel];
            if ($this->fail) {
                throw new \RuntimeException('private allowance details');
            }
            return $this->remaining;
        }
        public function monthlyCustomerUsage(string $customer, string $channel): ?array { return ['used' => 40, 'limit' => 100]; }
    }
}
namespace {
    require __DIR__ . '/../../src/Storefront/Twig/ClubCardExtension.php';
    use Hollywool\Engage\Storefront\Twig\ClubCardExtension;
    use Hollywool\Engage\Service\BudgetCapService;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    $logger = new \Psr\Log\TestLogger();
    $customer = static fn (bool $guest = false, string $channel = 'channel'): object => new class($guest, $channel) {
        public function __construct(private bool $guest, private string $channel) {}
        public function getGuest(): bool { return $this->guest; }
        public function getId(): string { return 'customer'; }
        public function getBoundSalesChannelId(): ?string { return $this->channel; }
        public function getSalesChannelId(): string { return $this->channel; }
    };
    $config = new class {
        public bool $enabled = true;
        public bool $redemption = true;
        public bool $onlyEur = true;
        public function isEnabled(string $channel): bool { return $this->enabled; }
        public function isRedemptionEnabled(string $channel): bool { return $this->redemption; }
        public function eurOnly(string $channel): bool { return $this->onlyEur; }
    };
    $loyalty = new class { public int $calls = 0; public int $available = 250; public function readAvailablePoints(string $id): int { ++$this->calls; return $this->available; } };
    $calculator = new class { public function pointsToMoney(int $p, string $s, float $f): float { return $p / 100 * $f; } };
    $caps = new BudgetCapService();
    $make = static fn ($l, $c, $calc): ClubCardExtension => new ClubCardExtension($caps, $logger, $l, $c, $calc);
    $get = static fn (ClubCardExtension $e, SalesChannelContext $c): array => ($e->getFunctions()[0]->callable)($c);
    $check = static function (bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, "FAIL: $label\n"); exit(1); } };
    $ext = $make(fn () => $loyalty, fn () => $config, fn () => $calculator);
    $value = $get($ext, new SalesChannelContext($customer()));
    $check($value['points'] === 250 && $value['money'] === 2.5 && $value['monthly'] === ['used' => 40, 'limit' => 100], 'member points and monthly limit');
    $config->redemption = false;
    $value = $get($ext, new SalesChannelContext($customer()));
    $check($value['points'] === 250 && $value['money'] === null, 'redemption off keeps points and hides money');
    $config->redemption = true;
    $nonEur = new SalesChannelContext($customer(), 'channel', 'PLN');
    $value = $get($ext, $nonEur);
    $check($value['points'] === 250 && $value['money'] === null, 'EUR-only hides money for a different currency');
    $config->onlyEur = false;
    $check($get($ext, $nonEur)['money'] === 2.5, 'non-EUR equivalent when permitted');
    $loyalty->available = 0;
    $check($get($ext, new SalesChannelContext($customer()))['points'] === 0, 'member without points');
    $calls = $loyalty->calls;
    $check($get($ext, new SalesChannelContext(null)) === [], 'anonymous');
    $check($get($ext, new SalesChannelContext($customer(true))) === [], 'guest');
    $check($get($ext, new SalesChannelContext($customer(false, 'other'))) === [], 'foreign channel');
    $check($loyalty->calls === $calls, 'no balance read for guests or other channel');
    $empty = $get($make(null, null, null), new SalesChannelContext($customer()));
    $check($empty['points'] === null && $empty['monthly']['used'] === 40, 'optional plugin absent');
    $config->enabled = false;
    $check($get($ext, new SalesChannelContext($customer()))['points'] === null, 'disabled plugin');
    $config->enabled = true;
    $fail = $make(static function () { throw new \RuntimeException('private'); }, fn () => $config, fn () => $calculator);
    $check($get($fail, new SalesChannelContext($customer()))['points'] === null, 'exception hides points');
    $check(($logger->messages[0][1]['exception'] ?? null) === \RuntimeException::class
        && !str_contains(json_encode($logger->messages, JSON_THROW_ON_ERROR), 'private'), 'exception logged without details');
    $allowance = $ext->getFunctions()[1]->callable;
    $memberContext = new SalesChannelContext($customer());
    $check($allowance($memberContext) === 5, 'member gets the combined allowance from the cap service');
    $check($allowance(new SalesChannelContext($customer(false, 'other'))) === 5,
        'the club action uses the active channel even when the point card is hidden');
    $check($allowance(new SalesChannelContext(null)) === false
        && $allowance(new SalesChannelContext($customer(true))) === false
        && $caps->reads === [['customer', 'channel'], ['customer', 'channel']], 'only members get allowance reads');
    $caps->remaining = null;
    $check($allowance($memberContext) === null, 'unlimited is represented as null');
    $caps->fail = true;
    $value = $get($ext, $memberContext);
    $check($allowance($memberContext) === false && $value['points'] === 0 && $value['monthly']['used'] === 40,
        'allowance failure disables reward links and leaves the card readable');
    $check(end($logger->messages)[1] === ['exception' => \RuntimeException::class], 'allowance error logs only its class');
    echo "OK club card\n";
}
