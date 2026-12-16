<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Stand only. The live shop has the Tinect OAuth plugin, and HollywoolPerf's login and register
 * templates call its tinect_oauth_clients() function. The stand does not install that plugin,
 * so without this stub /account/login answers 500 and no logged-in page can be checked.
 * No clients: the login form renders without the social buttons.
 */
final class TinectOauthStubExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('tinect_oauth_clients', static fn (): array => [])];
    }
}
