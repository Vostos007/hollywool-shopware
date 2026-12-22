<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Game endpoints of the club: the same three routes serve every registered game,
 * the type comes from the {game} placeholder and an unknown type answers 404.
 * Form bodies, JSON answers, no caching. Every route carries _loginRequired: on the
 * JSON POST routes a guest or unauthenticated visitor receives HTTP 403
 * ("Customer is not logged in.") from the core before the controller runs (and the
 * GET page redirects without a session); the flag and guest checks below stay as a
 * second line (404) for direct callers. Both POST routes must carry the shop host
 * in the Origin header before anything is read or written, and the page answers
 * 404 while the game has no page or no template file.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class GameController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly GameSessionService $games,
        private readonly OriginGuard $origins,
        // Nullable with a default so the self-test doubles of the three routes
        // can build the controller without the registry, the page loader or the
        // twig engine.
        private readonly ?GameRulesRegistry $gameRules = null,
        private readonly ?GenericPageLoader $pageLoader = null,
        private readonly ?ProfileStore $profiles = null,
        private readonly ?Environment $twig = null,
    ) {
    }

    #[Route(path: '/account/club/games/{game}/start', name: 'frontend.hollywool.engage.games.start', methods: ['POST'], requirements: ['game' => '[a-z0-9_]{1,32}'], defaults: ['XmlHttpRequest' => true])]
    public function start(Request $request, SalesChannelContext $context, string $game): JsonResponse
    {
        if (!$this->config->games($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        $this->assertKnownGame($game);
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }

        return new JsonResponse($this->games->start(
            $customer->getId(),
            $context->getSalesChannelId(),
            $game,
            new \DateTimeImmutable('now'),
            $context->getLanguageInfo()->localeCode,
            self::extractLevelOptions($request),
        ));
    }

    /**
     * @return array<string, int>
     */
    private static function extractLevelOptions(Request $request): array
    {
        $rawLevel = $request->request->get('level');
        if (\is_int($rawLevel) || (\is_string($rawLevel) && preg_match('/^[0-9]+$/', $rawLevel) === 1)) {
            return ['level' => (int) $rawLevel];
        }

        return [];
    }

    #[Route(path: '/account/club/games/{game}/finish', name: 'frontend.hollywool.engage.games.finish', methods: ['POST'], requirements: ['game' => '[a-z0-9_]{1,32}'], defaults: ['XmlHttpRequest' => true])]
    public function finish(Request $request, SalesChannelContext $context, string $game): JsonResponse
    {
        if (!$this->config->games($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        $this->assertKnownGame($game);
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $body = $request->request->all();
        $token = \is_string($body['token'] ?? null) ? $body['token'] : null;
        $moves = \is_string($body['moves'] ?? null) ? $body['moves'] : null;
        if ($token === null || $moves === null || preg_match('/^[0-9a-f]{64}$/', $token) !== 1 || \strlen($moves) > 60000) {
            return new JsonResponse(['ok' => false, 'reason' => 'badRequest']);
        }

        return new JsonResponse($this->games->finish(
            $customer->getId(),
            $game,
            $token,
            $moves,
            $context->getSalesChannelId(),
            $context->getContext(),
            new \DateTimeImmutable('now'),
            $context->getLanguageInfo()->localeCode,
        ));
    }

    #[Route(path: '/account/club/games/{game}', name: 'frontend.hollywool.engage.games.page', methods: ['GET'], requirements: ['game' => '[a-z0-9_]{1,32}'])]
    public function page(Request $request, SalesChannelContext $context, string $game): Response
    {
        if (!$this->config->games($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        try {
            $rules = $this->gameRules->get($game);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }
        if (!$this->gameRules->isReady($rules, $context->getLanguageInfo()->localeCode)) {
            throw new NotFoundHttpException();
        }
        $gamePage = $rules->page();
        if ($gamePage === null) {
            throw new NotFoundHttpException();
        }
        $template = '@HollywoolEngage/storefront/page/account/club/games/' . $gamePage . '.html.twig';
        if (!$this->twig->getLoader()->exists($template)) {
            throw new NotFoundHttpException();
        }

        $page = $this->pageLoader?->load($request, $context);
        if ($page === null) {
            throw new NotFoundHttpException();
        }
        $page->getMetaInformation()?->setRobots('noindex,nofollow');
        $this->profiles->ensureProfile($customer->getId(), $context->getSalesChannelId());

        $parameters = ['page' => $page];
        if ($game === 'quiz') {
            $channelId = $context->getSalesChannelId();
            $numbers = $rules->numbers($this->config, $channelId);
            $parameters['quizPreview'] = [
                'questionMs' => $numbers['questionMs'],
                'minAnswerMs' => $numbers['minAnswerMs'],
                'points' => $this->config->awarding($channelId) ? $numbers['pointsBest'] : 0,
                'coins' => $this->config->gamesCoinsBest($channelId),
            ];
        }

        return $this->renderStorefront($template, $parameters);
    }

    private function assertKnownGame(string $game): void
    {
        if ($this->gameRules === null) {
            return;
        }
        try {
            $this->gameRules->get($game);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }
    }
}
