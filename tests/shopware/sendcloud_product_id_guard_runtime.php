<?php declare(strict_types=1);

/**
 * Рантайм гейта SendcloudProductIdGuard — без Shopware и без плагина Sendcloud.
 *
 * Оба класса объявлены заглушками ДО require_once гейта: настоящий
 * ProductRepository Sendcloud живёт только на сервере, ProductCollection и
 * Uuid — ядро. Заглушка репозитория пишет полученные id и счётчик вызовов
 * в статические поля, чтобы проверки видели, звали ли родителя вообще.
 */

namespace Sendcloud\Shipping\Entity\Product {
    class ProductRepository
    {
        public static array $receivedIds = [];
        public static int $calls = 0;
        public static ?\Shopware\Core\Content\Product\ProductCollection $nextResult = null;

        public function __construct()
        {
        }

        public function getProducts(array $productIds): \Shopware\Core\Content\Product\ProductCollection
        {
            self::$calls++;
            self::$receivedIds = $productIds;

            return self::$nextResult ?? new \Shopware\Core\Content\Product\ProductCollection();
        }
    }
}

namespace Shopware\Core\Content\Product {
    class ProductCollection implements \Countable
    {
        private array $elements;

        public function __construct(array $elements = [])
        {
            $this->elements = $elements;
        }

        public function getElements(): array
        {
            return $this->elements;
        }

        public function count(): int
        {
            return count($this->elements);
        }
    }
}

namespace Shopware\Core\Framework\Uuid {
    class Uuid
    {
        public static function isValid(string $id): bool
        {
            return preg_match('/^[0-9a-f]{32}$/', $id) === 1;
        }
    }
}

namespace {
    require_once dirname(__DIR__, 2)
        . '/shopware/custom/plugins/HollywoolPerf/src/ServicePoint/SendcloudProductIdGuard.php';

    use Hollywool\Perf\ServicePoint\SendcloudProductIdGuard as Guard;
    use Sendcloud\Shipping\Entity\Product\ProductRepository as StubRepo;

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            fwrite(STDERR, "ПРОВАЛ: $message\n");
            exit(1);
        }
    }

    $guard = new Guard(new StubRepo());

    // --- Смешанный список: лояльность рядом с товаром ----------------------------
    $stub = new StubRepo();
    $guard2 = new Guard($stub);
    $mixed = ['a1b2c3d4e5f60718293a4b5c6d7e8f90', 'hollywool-loyalty-redemption'];
    StubRepo::$receivedIds = [];
    StubRepo::$calls = 0;
    $guard2->getProducts($mixed);
    check(
        StubRepo::$calls === 1,
        'при смешанном списке родитель обязан быть зван ровно один раз',
    );
    check(
        StubRepo::$receivedIds === ['a1b2c3d4e5f60718293a4b5c6d7e8f90'],
        'родитель обязан получить ровно один UUID, строка лояльности отфильтрована, ключи перенормализованы (индекс 0)',
    );

    // --- Все невалидные: пустая коллекция, родителя не звали ----------------------
    StubRepo::$receivedIds = [];
    StubRepo::$calls = 0;
    $out = $guard->getProducts(['hollywool-loyalty-redemption', 'promo-code-stub']);
    check(
        count($out) === 0,
        'список без единого UUID обязан вернуть пустую коллекцию, а не падение criteria',
    );
    check(
        StubRepo::$calls === 0,
        'на пустом остатке родителя звать нельзя: new Criteria([]) у Sendcloud бросает исключение',
    );

    // --- Все валидные: передаются как есть ----------------------------------------
    $valid = ['a1b2c3d4e5f60718293a4b5c6d7e8f90', '0190abcdef0123456789abcdef012345'];
    $marked = new \Shopware\Core\Content\Product\ProductCollection(['kept' => true]);
    StubRepo::$nextResult = $marked;
    StubRepo::$receivedIds = [];
    StubRepo::$calls = 0;
    $out2 = $guard->getProducts($valid);
    check(
        StubRepo::$receivedIds === $valid,
        'валидные UUID обязаны дойти до родителя без изменений и без перенормализации',
    );
    check(
        $out2 === $marked,
        'результат родителя обязан вернуться как есть',
    );

    echo "sendcloud product id guard runtime: OK\n";
}
