<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Captcha\CaptchaException;
use Shopware\Storefront\Framework\Captcha\HoneypotCaptcha;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class CheckoutHoneypotCaptchaSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly HoneypotCaptcha $honeypotCaptcha)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => [
                ['replaceVisibleCaptcha', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_PRE],
            ],
        ];
    }

    public function replaceVisibleCaptcha(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $isCheckoutRegistration = $route === 'frontend.account.register.save'
            && $request->request->getString('errorRoute') === 'frontend.checkout.register.page';
        $isNewsletterRegistration = $route === 'frontend.form.newsletter.register.handle'
            && $request->request->getString('hwFooterNewsletter') === '1';

        if (!$isCheckoutRegistration && !$isNewsletterRegistration) {
            return;
        }

        if (!$this->honeypotCaptcha->isValid($request, ['isActive' => true])) {
            throw CaptchaException::invalid($this->honeypotCaptcha);
        }

        $request->attributes->set(PlatformRequest::ATTRIBUTE_CAPTCHA, false);
    }
}
