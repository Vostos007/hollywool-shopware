<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\Constraints\Regex;

class AddressHouseNumberValidationSubscriber implements EventSubscriberInterface
{
    private const STREET_HOUSE_NUMBER_PATTERN = '/(?:^\s*\d+[a-zA-Z]?(?:[-\/]\d+[a-zA-Z]?)?\s+\S)|(?:(?<!Floor)(?<!Etage)(?<!Apt)(?<!Apartment)(?<!Wohnung)\s+\d+[a-zA-Z]?(?:[-\/]\d+[a-zA-Z]?)?(?:\s+(?:bus|box|boîte|bte)\s+[a-zA-Z0-9-]+)?\s*$)/iu';

    public function __construct(private readonly \Symfony\Component\HttpFoundation\RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'framework.validation.contact_form.create' => 'allowShortContactFields',
            'framework.validation.address.create' => 'addStreetHouseNumberConstraint',
            'framework.validation.address.update' => 'addStreetHouseNumberConstraint',
        ];
    }

    public function allowShortContactFields(BuildValidationEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();
        if ($event->getName() !== 'framework.validation.contact_form.create'
            || $request?->attributes->get('_route') !== 'frontend.form.contact.send'
            || !$request->isMethod('POST')
            || $request->request->get('slotId') !== '019d8c8dbec67048a1bb671eea0fe235'
            || $request->request->get('navigationId') !== '019d8c8db6e8720e9588d955ac330a15') {
            return;
        }

        $definition = $event->getDefinition();
        foreach (['lastName', 'phone'] as $field) {
            $definition->set($field, ...array_filter(
                $definition->getProperty($field),
                static fn ($constraint) => !($constraint instanceof \Symfony\Component\Validator\Constraints\NotBlank),
            ));
        }
    }

    public function addStreetHouseNumberConstraint(BuildValidationEvent $event): void
    {
        // Google sign-up stores '-' placeholders; PlaceholderAddressCartValidator blocks the order until a real address exists.
        if ($event->getName() === 'framework.validation.address.create'
            && $this->requestStack->getMainRequest()?->attributes->get('_route') === 'tinect.oauth.callback') {
            $event->getDefinition()->set('zipcode');

            return;
        }

        $event->getDefinition()->add(
            'street',
            new Regex(
                pattern: self::STREET_HOUSE_NUMBER_PATTERN,
                message: 'VIOLATION::STREET_HOUSE_NUMBER_MISSING',
            ),
        );
    }
}
