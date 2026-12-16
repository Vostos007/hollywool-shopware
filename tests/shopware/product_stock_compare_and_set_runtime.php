<?php declare(strict_types=1);

require __DIR__ . '/../../shopware/vendor/autoload.php';
require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Api/ProductStockApiController.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Hollywool\Perf\Api\ProductStockApiController;
use Symfony\Component\HttpFoundation\Request;

final class FakeConnection extends Connection
{
    /** @param array<string, int> $stocks */
    public function __construct(private array $stocks)
    {
    }

    public function transactional(\Closure $func): mixed
    {
        return $func($this);
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        return $this->stocks[bin2hex($params['id'])] ?? false;
    }
}

final class FakeDriverException extends AbstractException
{
}

final class FakeProductRepository extends EntityRepository
{
    /** @var list<array<string, mixed>> */
    public array $written = [];
    public int $calls = 0;

    public function __construct(
        private int $failuresRemaining = 0,
        private readonly int $failureCode = 1020,
    )
    {
    }

    public function update(array $data, Context $context): EntityWrittenContainerEvent
    {
        ++$this->calls;
        if ($this->failuresRemaining-- > 0) {
            $driverException = new FakeDriverException(
                'Record has changed since last read in table increment; try restarting transaction',
                'HY000',
                $this->failureCode,
            );
            if ($this->failureCode === 1213) {
                throw new DeadlockException($driverException, null);
            }
            throw new DriverException($driverException, null);
        }
        array_push($this->written, ...$data);

        /** @var EntityWrittenContainerEvent */
        return (new ReflectionClass(EntityWrittenContainerEvent::class))->newInstanceWithoutConstructor();
    }
}

function requestFor(array $updates): Request
{
    return Request::create(
        '/api/_action/hollywool/product-stock/compare-and-set',
        'POST',
        [],
        [],
        [],
        [],
        json_encode(['updates' => $updates], JSON_THROW_ON_ERROR)
    );
}

$ids = [];
$stocks = [];
for ($i = 1; $i <= 100; ++$i) {
    $id = sprintf('%032x', $i);
    $ids[] = $id;
    $stocks[$id] = 10;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
        exit(1);
    }
}

$repository = new FakeProductRepository(2);
$controller = new ProductStockApiController(new FakeConnection($stocks), $repository);
$conflict = json_decode($controller->compareAndSet(requestFor([[
    'id' => $ids[0],
    'expectedStock' => 9,
    'stock' => 20,
]]), Context::createDefaultContext())->getContent(), true, flags: JSON_THROW_ON_ERROR);
check($conflict['applied'] === [], 'conflict.applied === []');
check($conflict['conflicts'][0]['actualStock'] === 10, 'conflict.conflicts[0].actualStock === 10');
check($repository->written === [], 'repository.written === [] on conflict');

$updates = array_map(
    static fn (string $id): array => ['id' => $id, 'expectedStock' => 10, 'stock' => 20],
    $ids
);
$result = json_decode(
    $controller->compareAndSet(requestFor($updates), Context::createDefaultContext())->getContent(),
    true,
    flags: JSON_THROW_ON_ERROR
);
check(count($result['applied']) === 100, 'count(result.applied) === 100');
check($result['conflicts'] === [], 'result.conflicts === []');
check($repository->calls === 3, 'repository.calls === 3 (2 retries + 1 success)');
check(count($repository->written) === 100, 'count(repository.written) === 100');

$deadlockRepository = new FakeProductRepository(1, 1213);
$deadlockController = new ProductStockApiController(
    new FakeConnection([$ids[0] => 10]),
    $deadlockRepository,
);
$deadlockResult = json_decode(
    $deadlockController->compareAndSet(requestFor([[
        'id' => $ids[0],
        'expectedStock' => 10,
        'stock' => 20,
    ]]), Context::createDefaultContext())->getContent(),
    true,
    flags: JSON_THROW_ON_ERROR,
);
check($deadlockResult['applied'] === [$ids[0]], 'deadlockResult.applied === [ids[0]]');
check($deadlockRepository->calls === 2, 'deadlockRepository.calls === 2 (1 deadlock retry + 1 success)');

echo "conflict rejected; 100 updates applied after 1020 retries; deadlock retried\n";
