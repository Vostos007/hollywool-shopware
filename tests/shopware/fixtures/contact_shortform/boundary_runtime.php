<?php declare(strict_types=1);

// Boundary harness for the scoped contact short-form listener. The two native
// snapshots below are the exact installed Shopware 6.7 classes (SHA-pinned);
// dependency doubles are explicit, so this proves the listener's contract
// against real event/definition APIs but NOT a full Symfony DataValidator run.
namespace Symfony\Component\Validator {
    class Constraint {}
}
namespace Symfony\Component\Validator\Constraints {
    class NotBlank extends \Symfony\Component\Validator\Constraint {}
    class Regex extends \Symfony\Component\Validator\Constraint {
        public function __construct(public string $pattern = '', public bool $match = true, public string $message = '') {}
    }
    class Email extends \Symfony\Component\Validator\Constraint {}
    class RetainedControl extends \Symfony\Component\Validator\Constraint {}
}
namespace Symfony\Contracts\EventDispatcher { class Event {} }
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Shopware\Core\Framework { class Context {} }
namespace Shopware\Core\Framework\Event { interface ShopwareEvent {} interface GenericEvent {} }
namespace Shopware\Core\Framework\Validation\DataBag { class DataBag {} }
namespace Symfony\Component\HttpFoundation {
    class ParameterBag {
        public function __construct(private array $values) {}
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
    }
    class Request {
        public ParameterBag $attributes;
        public ParameterBag $request;
        public function __construct(string $route, array $data, private string $method = 'POST') {
            $this->attributes = new ParameterBag(['_route' => $route]);
            $this->request = new ParameterBag($data);
        }
        public function isMethod(string $method): bool { return $this->method === $method; }
    }
    class RequestStack {
        public function __construct(private ?Request $request) {}
        public function getMainRequest(): ?Request { return $this->request; }
    }
}
namespace {
    use Shopware\Core\Framework\Validation\BuildValidationEvent;
    use Shopware\Core\Framework\Validation\DataValidationDefinition;
    use Symfony\Component\Validator\Constraints\NotBlank;
    use Symfony\Component\Validator\Constraints\Regex;
    use Symfony\Component\Validator\Constraints\RetainedControl;

    function check(bool $condition, string $label): void {
        if (!$condition) { throw new \RuntimeException($label); }
    }
    $snapshots = [
        'BuildValidationEvent.php' => '9bb4470e366ae3cbbcc2f28c4cb8f27587baa465b34d8d9d58f0d99be7a3b557',
        'DataValidationDefinition.php' => '9b78f2649ec75bda66e98495a14bec1354638513cbbbc2214668a83ff64b2991',
    ];
    foreach ($snapshots as $file => $sha) {
        check(hash_file('sha256', __DIR__ . '/' . $file) === $sha, 'native snapshot drift ' . $file);
        require __DIR__ . '/' . $file;
    }
    require $argv[1];
    $class = \Hollywool\Perf\Storefront\Subscriber\AddressHouseNumberValidationSubscriber::class;
    $registered = $class::getSubscribedEvents();
    check(($registered['framework.validation.contact_form.create'] ?? null) === 'allowShortContactFields', 'contact event not registered');
    check(($registered['framework.validation.address.create'] ?? null) === 'addStreetHouseNumberConstraint', 'address create registration changed');
    check(($registered['framework.validation.address.update'] ?? null) === 'addStreetHouseNumberConstraint', 'address update registration changed');
    $slot = '019d8c8dbec67048a1bb671eea0fe235';
    $navigation = '019d8c8db6e8720e9588d955ac330a15';
    $cases = [
        ['target', 'contact_form.create', 'frontend.form.contact.send', $slot, $navigation, 'POST', true, true],
        ['foreign-slot', 'contact_form.create', 'frontend.form.contact.send', 'foreign', $navigation, 'POST', true, false],
        ['foreign-navigation', 'contact_form.create', 'frontend.form.contact.send', $slot, 'foreign', 'POST', true, false],
        ['missing-slot', 'contact_form.create', 'frontend.form.contact.send', null, $navigation, 'POST', true, false],
        ['missing-navigation', 'contact_form.create', 'frontend.form.contact.send', $slot, null, 'POST', true, false],
        ['wrong-route', 'contact_form.create', 'frontend.form.newsletter.register.handle', $slot, $navigation, 'POST', true, false],
        ['store-api-route', 'contact_form.create', 'store-api.contact.form', $slot, $navigation, 'POST', true, false],
        ['wrong-method', 'contact_form.create', 'frontend.form.contact.send', $slot, $navigation, 'GET', true, false],
        ['null-main-request', 'contact_form.create', 'frontend.form.contact.send', $slot, $navigation, 'POST', false, false],
        ['contact-update', 'contact_form.update', 'frontend.form.contact.send', $slot, $navigation, 'POST', true, false],
        ['revocation', 'revocation_request.create', 'frontend.form.contact.send', $slot, $navigation, 'POST', true, false],
        ['address', 'address.create', 'frontend.form.contact.send', $slot, $navigation, 'POST', true, false],
    ];
    $outcomes = [];
    foreach ($cases as [$label, $eventName, $route, $slotValue, $navigationValue, $method, $hasRequest, $shouldChange]) {
        $definition = new DataValidationDefinition($eventName);
        foreach (['firstName', 'email', 'comment', 'subject', 'salutationId'] as $field) {
            $definition->add($field, new NotBlank(), new RetainedControl());
        }
        $definition->add('lastName', new NotBlank(), new Regex(pattern: '/((https?:\/))/', match: false), new RetainedControl());
        $definition->add('phone', new NotBlank(), new RetainedControl());
        $before = $definition->getProperties();
        $request = $hasRequest ? new \Symfony\Component\HttpFoundation\Request($route, ['slotId' => $slotValue, 'navigationId' => $navigationValue], $method) : null;
        $subscriber = new $class(new \Symfony\Component\HttpFoundation\RequestStack($request));
        $event = new BuildValidationEvent($definition, new \Shopware\Core\Framework\Validation\DataBag\DataBag(), new \Shopware\Core\Framework\Context());
        $subscriber->allowShortContactFields($event);
        foreach ($before as $field => $constraints) {
            $expected = $shouldChange && in_array($field, ['lastName', 'phone'], true)
                ? array_values(array_filter($constraints, static fn ($constraint) => !($constraint instanceof NotBlank)))
                : $constraints;
            check($definition->getProperty($field) === $expected, $label . ': exact constraint preservation ' . $field);
        }
        check(count($definition->getProperties()) === count($before), $label . ': foreign field added or removed');
        $outcomes[] = ['case' => $label, 'changed' => $shouldChange, 'result' => 'PASS'];
    }
    $address = new DataValidationDefinition('address.create');
    $subscriber->addStreetHouseNumberConstraint(new BuildValidationEvent($address, new \Shopware\Core\Framework\Validation\DataBag\DataBag(), new \Shopware\Core\Framework\Context()));
    check(count($address->getProperty('street')) === 1 && $address->getProperty('street')[0] instanceof Regex, 'existing address constraint missing');
    check($address->getProperty('street')[0]->message === 'VIOLATION::STREET_HOUSE_NUMBER_MISSING', 'existing address message changed');
    echo json_encode(['cases' => $outcomes, 'existingAddressMethod' => 'PASS', 'actualNativeEventAndDefinition' => true, 'symfonyValidatorExecution' => false, 'explicitDependencyDoubles' => ['Constraint marker classes', 'Request/RequestStack/ParameterBag', 'Context/DataBag/event interfaces']], JSON_PRETTY_PRINT), PHP_EOL;
}
