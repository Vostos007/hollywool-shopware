<?php declare(strict_types=1);

// Minimal stand-ins for the framework classes the engage skeleton touches, so the
// self-test runs in a bare `php` with no Shopware vendor. Every class is guarded by
// class_exists: when the real autoloader is around, the real classes win.
// Nothing here talks to a database or the network.

namespace {
    // New wallet services need the same class discovery as the plugin autoloader.
    spl_autoload_register(static function (string $class): void {
        $files = [
            'Hollywool\\Engage\\Service\\CoinService' => 'Service/CoinService.php',
            'Hollywool\\Engage\\Service\\EnergyService' => 'Service/EnergyService.php',
            'Hollywool\\Engage\\Storefront\\Controller\\WalletController' => 'Storefront/Controller/WalletController.php',
        ];
        if (isset($files[$class])) {
            require_once dirname(__DIR__, 2) . '/src/' . $files[$class];
        }
    });
}

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        /** Records every statement; the self-test reads them back. */
        class Connection
        {
            /** @var list<array{0:string,1:array<string,mixed>}> */
            public array $statements = [];

            public function executeStatement(string $sql, array $params = [], array $types = []): int
            {
                $this->statements[] = [$sql, $params];

                return 1;
            }

            public function transactional(\Closure $operation): mixed
            {
                return $operation($this);
            }

            public function fetchOne(string $sql, array $params = [], array $types = []): mixed
            {
                return false;
            }

            /** @return array<string, mixed>|false */
            public function fetchAssociative(string $sql, array $params = [], array $types = []): array|false
            {
                return false;
            }

            /** @return list<array<string, mixed>> */
            public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array
            {
                return [];
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Doctrine {
    if (!class_exists(RetryableTransaction::class)) {
        final class RetryableTransaction
        {
            public static function retryable(\Doctrine\DBAL\Connection $connection, \Closure $operation): mixed
            {
                return $connection->transactional($operation);
            }
        }
    }
}

namespace Psr\Log {
    if (!interface_exists(LoggerInterface::class)) {
        // The psr/log 3 contract: one method per level plus log().
        interface LoggerInterface
        {
            public function emergency(string|\Stringable $message, array $context = []): void;

            public function alert(string|\Stringable $message, array $context = []): void;

            public function critical(string|\Stringable $message, array $context = []): void;

            public function error(string|\Stringable $message, array $context = []): void;

            public function warning(string|\Stringable $message, array $context = []): void;

            public function notice(string|\Stringable $message, array $context = []): void;

            public function info(string|\Stringable $message, array $context = []): void;

            public function debug(string|\Stringable $message, array $context = []): void;

            public function log(mixed $level, string|\Stringable $message, array $context = []): void;
        }
    }

    if (!class_exists(NullLogger::class)) {
        class NullLogger implements LoggerInterface
        {
            public function emergency(string|\Stringable $message, array $context = []): void
            {
            }

            public function alert(string|\Stringable $message, array $context = []): void
            {
            }

            public function critical(string|\Stringable $message, array $context = []): void
            {
            }

            public function error(string|\Stringable $message, array $context = []): void
            {
            }

            public function warning(string|\Stringable $message, array $context = []): void
            {
            }

            public function notice(string|\Stringable $message, array $context = []): void
            {
            }

            public function info(string|\Stringable $message, array $context = []): void
            {
            }

            public function debug(string|\Stringable $message, array $context = []): void
            {
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
            }
        }
    }
}

namespace Shopware\Core {
    if (!class_exists(Defaults::class)) {
        class Defaults
        {
            public const STORAGE_DATE_TIME_FORMAT = 'Y-m-d H:i:s.v';

            public const LIVE_VERSION = 'ffffffffffffffffffffffffffffffff';
        }
    }

    if (!class_exists(PlatformRequest::class)) {
        class PlatformRequest
        {
            public const ATTRIBUTE_ROUTE_SCOPE = '_routeScope';
            public const ATTRIBUTE_NO_STORE = '_noStore';
        }
    }
}

namespace Shopware\Core\Framework\Api\Context {
    if (!class_exists(ContextSource::class)) {
        class ContextSource
        {
        }
    }
}

namespace Shopware\Core\Framework {
    use Shopware\Core\Framework\Api\Context\ContextSource;

    if (!class_exists(Context::class)) {
        class Context
        {
            public static function createDefaultContext(?ContextSource $source = null): static
            {
                return new self();
            }

            public static function createCLIContext(?ContextSource $source = null): static
            {
                return new self();
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    if (!class_exists(EntityRepository::class)) {
        /** Bare type stand-in: the scheduled task handler and rating service constructors need it. */
        class EntityRepository
        {
            public function search(Search\Criteria $criteria, \Shopware\Core\Framework\Context $context)
            {
                return new Search\EntitySearchResult();
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    if (!class_exists(Criteria::class)) {
        class Criteria
        {
            /** @var list<mixed> */
            public array $filters = [];

            /** @var list<string> */
            public array $associations = [];

            public ?int $limit = null;

            public int $offset = 0;

            /** @param list<string> $ids */
            public function __construct(public readonly array $ids = [])
            {
            }

            /** @return list<string> */
            public function getIds(): array
            {
                return $this->ids;
            }

            public function addFilter(\Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\FilterInterface $filter): static
            {
                $this->filters[] = $filter;

                return $this;
            }

            public function addAssociation(string $association): static
            {
                $this->associations[] = $association;

                return $this;
            }

            public function addSorting(\Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting $sorting): static
            {
                return $this;
            }

            public function setOffset(int $offset): static
            {
                $this->offset = $offset;

                return $this;
            }

            public function setLimit(int $limit): static
            {
                $this->limit = $limit;

                return $this;
            }
        }
    }

    if (!class_exists(EntitySearchResult::class)) {
        class EntitySearchResult
        {
            /** @param list<object> $entities */
            public function __construct(private readonly array $entities = [])
            {
            }

            /** @return list<object> */
            public function getEntities(): array
            {
                return $this->entities;
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    if (!class_exists(FieldSorting::class)) {
        class FieldSorting
        {
            public function __construct(public readonly string $field)
            {
            }
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    if (!interface_exists(FilterInterface::class)) {
        interface FilterInterface
        {
        }
    }

    if (!class_exists(EqualsFilter::class)) {
        class EqualsFilter implements FilterInterface
        {
            public function __construct(public readonly string $field, public readonly mixed $value)
            {
            }
        }
    }

    if (!class_exists(ContainsFilter::class)) {
        class ContainsFilter implements FilterInterface
        {
            public function __construct(public readonly string $field, public readonly string $value)
            {
            }
        }
    }

    if (!class_exists(MultiFilter::class)) {
        class MultiFilter implements FilterInterface
        {
            public const CONNECTION_OR = 'OR';
            public const CONNECTION_AND = 'AND';

            public function __construct(public readonly string $operator, public readonly array $queries)
            {
            }
        }
    }

    if (!class_exists(PrefixFilter::class)) {
        class PrefixFilter implements FilterInterface
        {
            public function __construct(public readonly string $field, public readonly string $value)
            {
            }
        }
    }

    if (!class_exists(RangeFilter::class)) {
        class RangeFilter implements FilterInterface
        {
            public const GT = 'gt';

            /** @param array<string, mixed> $parameters */
            public function __construct(public readonly string $field, public readonly array $parameters)
            {
            }
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    if (!class_exists(ProductAvailableFilter::class)) {
        class ProductAvailableFilter implements \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\FilterInterface
        {
            public function __construct(public readonly string $salesChannelId)
            {
            }
        }
    }
}

namespace Shopware\Core\System\SalesChannel\Entity {
    if (!class_exists(SalesChannelRepository::class)) {
        class SalesChannelRepository
        {
        }
    }
}

namespace Shopware\Core\Content\Product {
    if (!class_exists(ProductEntity::class)) {
        class ProductEntity
        {
            public function __construct(
                private readonly ?string $id = null,
                private readonly ?string $name = null,
                private readonly ?object $cover = null,
            ) {
            }

            public function getTranslated(): array
            {
                return ['name' => $this->name];
            }

            public function getId(): string
            {
                return (string) $this->id;
            }

            public function getName(): ?string
            {
                return $this->name;
            }

            public function getCover(): ?object
            {
                return $this->cover;
            }

            /** @return iterable<object>|null */
        }
    }

    if (!class_exists(ProductMediaEntity::class)) {
        class ProductMediaEntity
        {
            public function __construct(private readonly ?object $media = null)
            {
            }

            public function getMedia(): ?object
            {
                return $this->media;
            }
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    if (!class_exists(SalesChannelProductEntity::class)) {
        class SalesChannelProductEntity extends \Shopware\Core\Content\Product\ProductEntity
        {
        }
    }
}

namespace Shopware\Core\Content\Media {
    if (!class_exists(MediaEntity::class)) {
        class MediaEntity
        {
            public function __construct(private readonly ?string $url = null)
            {
            }

            public function getUrl(): ?string
            {
                return $this->url;
            }
        }
    }
}

namespace Shopware\Core\Framework\Migration {
    if (!class_exists(MigrationStep::class)) {
        abstract class MigrationStep
        {
            abstract public function getCreationTimestamp(): int;

            abstract public function update(\Doctrine\DBAL\Connection $connection): void;

            abstract public function updateDestructive(\Doctrine\DBAL\Connection $connection): void;
        }
    }
}

namespace Shopware\Core\Framework\Uuid {
    if (!class_exists(Uuid::class)) {
        final class Uuid
        {
            public static function fromHexToBytes(string $hex): string
            {
                return hex2bin($hex) ?: str_repeat("\0", 16);
            }

            public static function randomHex(): string
            {
                return bin2hex(random_bytes(16));
            }

            public static function fromBytesToHex(string $bytes): string
            {
                return bin2hex($bytes);
            }
        }
    }
}

namespace Shopware\Core\Checkout\Promotion\Util {
    if (!class_exists(PromotionCodeService::class)) {
        /** Code factory stand-in: deterministic codes, no pattern engine. */
        class PromotionCodeService
        {
            /** @return list<string> */
            public function generateIndividualCodes(string $pattern, int $amount, array $codeBlacklist = []): array
            {
                $codes = [];
                for ($i = 1; $i <= $amount; $i++) {
                    $codes[] = 'STUBCODE' . str_pad((string) $i, 6, '0', STR_PAD_LEFT);
                }

                return $codes;
            }

            /** @return list<string> */
            public function splitPattern(string $pattern): array
            {
                return [$pattern];
            }
        }
    }
}

namespace Symfony\Component\Mailer {
    if (!interface_exists(MailerInterface::class) && !class_exists(MailerInterface::class)) {
        interface MailerInterface
        {
            public function send(object $message, ?object $envelope = null): void;
        }
    }
}

namespace Symfony\Component\Mime {
    if (!class_exists(Email::class)) {
        class Email
        {
            private string $from = '';
            private string $to = '';
            private string $subject = '';
            private string $text = '';

            public function from(string $address): static
            {
                $this->from = $address;

                return $this;
            }

            public function to(string $address): static
            {
                $this->to = $address;

                return $this;
            }

            public function subject(string $subject): static
            {
                $this->subject = $subject;

                return $this;
            }

            public function text(string $body): static
            {
                $this->text = $body;

                return $this;
            }

            public function getFrom(): string
            {
                return $this->from;
            }

            public function getTo(): string
            {
                return $this->to;
            }

            public function getSubject(): string
            {
                return $this->subject;
            }

            public function getText(): string
            {
                return $this->text;
            }
        }
    }
}

namespace Shopware\Core\System\SystemConfig {
    if (!class_exists(SystemConfigService::class)) {
        /** Map per sales channel with the "global" fallback; unknown keys read false. */
        class SystemConfigService
        {
            public function __construct(private readonly array $channels = [])
            {
            }

            public function get(string $key, ?string $salesChannelId = null): mixed
            {
                return $this->channels[$salesChannelId][$key] ?? $this->channels['global'][$key] ?? null;
            }

            public function getBool(string $key, ?string $salesChannelId): bool
            {
                return (bool) ($this->value($key, $salesChannelId) ?? false);
            }

            public function getInt(string $key, ?string $salesChannelId): int
            {
                return (int) ($this->value($key, $salesChannelId) ?? 0);
            }

            public function getString(string $key, ?string $salesChannelId): string
            {
                return (string) ($this->value($key, $salesChannelId) ?? '');
            }

            private function value(string $key, ?string $salesChannelId): mixed
            {
                return $this->channels[$salesChannelId][$key]
                    ?? $this->channels['global'][$key]
                    ?? null;
            }
        }
    }
}

namespace Shopware\Core\System\SalesChannel\Context {
    if (!class_exists(LanguageInfo::class)) {
        readonly class LanguageInfo
        {
            public function __construct(
                public string $name = 'English',
                public string $localeCode = 'en-GB',
            ) {
            }
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    if (!class_exists(SalesChannelContext::class)) {
        class SalesChannelContext
        {
            private ?Context\LanguageInfo $languageInfo = null;

            public function __construct(private readonly string $channel, private readonly ?object $customer = null)
            {
            }

            public function getSalesChannelId(): string
            {
                return $this->channel;
            }

            public function getCustomer(): ?object
            {
                return $this->customer;
            }

            public function getLanguageInfo(): Context\LanguageInfo
            {
                return $this->languageInfo ??= new Context\LanguageInfo();
            }
        }
    }
}

namespace Shopware\Core\System\SalesChannel\Context {
    if (!class_exists(LanguageInfo::class)) {
        /** The public language facts of the sales channel context. */
        class LanguageInfo
        {
            public function __construct(
                public readonly string $name = 'English',
                public readonly string $localeCode = 'en-GB',
            ) {
            }
        }
    }
}

namespace Symfony\Contracts\Cache {
    if (!interface_exists(CacheInterface::class)) {
        interface CacheInterface
        {
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed;
            public function delete(string $key): bool;
        }
    }
}

namespace Symfony\Contracts\Translation {
    if (!interface_exists(TranslatorInterface::class)) {
        interface TranslatorInterface
        {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null);
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (!class_exists(Request::class)) {
        class Request
        {
        }
    }

    if (!class_exists(Response::class)) {
        class Response
        {
            public readonly object $headers;

            public function __construct(public readonly string $body = '', public readonly int $status = 200)
            {
                $this->headers = new class {
                    private array $values = [];
                    public function set(string $name, string $value): void { $this->values[$name] = $value; }
                    public function get(string $name): ?string { return $this->values[$name] ?? null; }
                };
            }

            public function getContent(): string { return $this->body; }
            public function getStatusCode(): int { return $this->status; }
        }
    }
}

namespace Symfony\Component\Console\Command {
    if (!class_exists(Command::class)) {
        abstract class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            public const INVALID = 2;

            public function __construct()
            {
            }

            protected function configure(): void
            {
            }

            protected function addOption(string $name, ?string $shortcut = null, ?int $mode = null, string $description = '', mixed $default = null): static
            {
                return $this;
            }

            public function run(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
            {
                $this->configure();

                return $this->execute($input, $output);
            }

            abstract protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int;
        }
    }
}

namespace Symfony\Component\Console\Attribute {
    if (!class_exists(AsCommand::class)) {
        #[\Attribute]
        class AsCommand
        {
            public function __construct(
                public string $name = '',
                public string $description = '',
            ) {
            }
        }
    }
}

namespace Symfony\Component\Console\Input {
    if (!class_exists(InputOption::class)) {
        class InputOption
        {
            public const VALUE_NONE = 1;
            public const VALUE_REQUIRED = 2;
        }
    }

    if (!interface_exists(InputInterface::class) && !class_exists(InputInterface::class)) {
        interface InputInterface
        {
            public function getOption(string $name): mixed;
        }
    }
}

namespace Symfony\Component\Console\Output {
    if (!interface_exists(OutputInterface::class) && !class_exists(OutputInterface::class)) {
        interface OutputInterface
        {
            public function write(string|iterable $messages): void;

            public function writeln(string|iterable $messages): void;
        }
    }
}

namespace Symfony\Component\HttpKernel\Exception {
    if (!class_exists(NotFoundHttpException::class)) {
        final class NotFoundHttpException extends \RuntimeException
        {
        }
    }
}

namespace Symfony\Component\Routing\Attribute {
    if (!class_exists(Route::class)) {
        #[\Attribute]
        class Route
        {
            public function __construct(
                public string $path = '',
                public string $name = '',
                public array $methods = [],
                public array $defaults = [],
                public array $requirements = [],
            ) {
            }
        }
    }
}

namespace Shopware\Storefront\Framework\Routing {
    if (!class_exists(StorefrontRouteScope::class)) {
        class StorefrontRouteScope
        {
            public const ID = 'storefront';
        }
    }
}

namespace Shopware\Storefront\Page {
    if (!class_exists(MetaInformation::class)) {
        class MetaInformation
        {
            public string $robots = '';

            public function setRobots(string $robots): void
            {
                $this->robots = $robots;
            }
        }
    }

    if (!class_exists(GenericPage::class)) {
        class GenericPage
        {
            public ?MetaInformation $metaInformation = null;

            public function getMetaInformation(): ?MetaInformation
            {
                return $this->metaInformation;
            }
        }
    }

    if (!class_exists(GenericPageLoader::class)) {
        class GenericPageLoader
        {
            public GenericPage $page;

            public function __construct(?GenericPage $page = null)
            {
                $this->page = $page ?? new GenericPage();
            }

            public function load(object $request, object $context): GenericPage
            {
                return $this->page;
            }
        }
    }
}

namespace Shopware\Storefront\Controller {
    if (!class_exists(StorefrontController::class)) {
        class StorefrontController
        {
            /** @var list<array{template: string, parameters: array<string,mixed>}> */
            public array $rendered = [];

            protected function generateUrl(string $route, array $parameters = []): string
            {
                return $route === 'frontend.detail.page' ? '/detail/' . $parameters['productId'] : '/' . $route;
            }

            protected function renderStorefront(string $template, array $parameters = []): \Symfony\Component\HttpFoundation\Response
            {
                $this->rendered[] = ['template' => $template, 'parameters' => $parameters];

                return new \Symfony\Component\HttpFoundation\Response('club page');
            }
        }
    }
}

namespace Twig\Extension {
    if (!interface_exists(ExtensionInterface::class)) {
        interface ExtensionInterface
        {
        }
    }
    if (!class_exists(AbstractExtension::class)) {
        abstract class AbstractExtension implements ExtensionInterface
        {
        }
    }
}

namespace Twig {
    if (!class_exists(TwigFunction::class)) {
        class TwigFunction
        {
            public function __construct(public readonly string $name, public readonly \Closure $callable)
            {
            }
        }
    }
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderCustomer {
    if (!class_exists(OrderCustomerEntity::class)) {
        /** Holds the customer id of the order snapshot; null when it was deleted. */
        class OrderCustomerEntity
        {
            public function __construct(private readonly ?string $customerId = null)
            {
            }

            public function getCustomerId(): ?string
            {
                return $this->customerId;
            }
        }
    }
}

namespace Shopware\Core\Checkout\Order {
    if (!class_exists(OrderEntity::class)) {
        /** Order snapshot stand-in: the order customer and the sales channel id. */
        class OrderEntity
        {
            public function __construct(
                private readonly ?\Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity $orderCustomer = null,
                private readonly string $salesChannelId = '',
            ) {
            }

            public function getOrderCustomer(): ?\Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity
            {
                return $this->orderCustomer;
            }

            public function getSalesChannelId(): string
            {
                return $this->salesChannelId;
            }
        }
    }
}

namespace Shopware\Core\Checkout\Order\Event {
    if (!class_exists(OrderStateMachineStateChangeEvent::class)) {
        /** Paid transition event stand-in carrying the order snapshot. */
        class OrderStateMachineStateChangeEvent
        {
            public function __construct(private readonly \Shopware\Core\Checkout\Order\OrderEntity $order)
            {
            }

            public function getOrder(): \Shopware\Core\Checkout\Order\OrderEntity
            {
                return $this->order;
            }
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel\Review\Event {
    if (!class_exists(ReviewFormEvent::class)) {
        /** Review form event stand-in. The core dispatches this one by the string name. */
        class ReviewFormEvent
        {
            public const EVENT_NAME = 'review_form.send';

            public function __construct(
                private readonly string $customerId = '',
                private readonly string $salesChannelId = '',
            ) {
            }

            public function getCustomerId(): string
            {
                return $this->customerId;
            }

            public function getSalesChannelId(): string
            {
                return $this->salesChannelId;
            }

            public function getContext(): \Shopware\Core\Framework\Context
            {
                return new \Shopware\Core\Framework\Context();
            }
        }
    }
}

namespace Shopware\Core\Content\Newsletter\SalesChannel {
    if (!class_exists(NewsletterSubscribeRoute::class)) {
        /** The subscription states of the core route; the values are the core's. */
        class NewsletterSubscribeRoute
        {
            public const STATUS_NOT_SET = 'notSet';
            public const STATUS_OPT_IN = 'optIn';
            public const STATUS_OPT_OUT = 'optOut';
            public const STATUS_DIRECT = 'direct';
        }
    }
}

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask {
    if (!class_exists(ScheduledTask::class)) {
        abstract class ScheduledTask
        {
            abstract public static function getTaskName(): string;

            abstract public static function getDefaultInterval(): int;

            public static function shouldRescheduleOnFailure(): bool
            {
                return false;
            }
        }
    }

    if (!class_exists(ScheduledTaskHandler::class)) {
        /** Core contract, simplified: statuses in memory, the failure path follows
         * shouldRescheduleOnFailure() of the task message (fact 6). */
        abstract class ScheduledTaskHandler
        {
            /** @var array<string, string> task name => running, done, rescheduled or failed */
            public array $statuses = [];

            public function __construct(
                private readonly \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository $scheduledTaskRepository,
                private readonly \Psr\Log\LoggerInterface $exceptionLogger,
            ) {
            }

            public function __invoke(\Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask $task): void
            {
                $name = $task::getTaskName();
                $this->statuses[$name] = 'running';
                try {
                    $this->run();
                } catch (\Throwable $error) {
                    if ($task::shouldRescheduleOnFailure()) {
                        $this->exceptionLogger->error('scheduled task failed, run rescheduled', ['task' => $name, 'error' => $error->getMessage()]);
                        $this->statuses[$name] = 'rescheduled';

                        return;
                    }
                    $this->statuses[$name] = 'failed';
                    throw $error;
                }
                $this->statuses[$name] = 'done';
            }

            abstract public function run(): void;
        }
    }
}

namespace Symfony\Component\EventDispatcher {
    if (!interface_exists(EventSubscriberInterface::class)) {
        interface EventSubscriberInterface
        {
            public static function getSubscribedEvents();
        }
    }
}
