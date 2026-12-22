<?php declare(strict_types=1);

namespace Hollywool\Engage\Storefront\Controller;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\QuizRules;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\QuizProductSuggester;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Quiz only endpoints of the club: the 50/50 hint and the per question reveal
 * run over the stored session deal through the shared game session service, the
 * product block reads the round topics and answers with real shop products.
 * The three routes carry _loginRequired like the shared game routes, answer JSON
 * only and check the shop host in the Origin header before anything is read or
 * written. The 50/50 coins are spent inside the session service atomically.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class QuizController extends StorefrontController
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly GameSessionService $games,
        private readonly OriginGuard $origins,
        private readonly ?QuizProductSuggester $suggester = null,
    ) {
    }

    #[Route(path: '/account/club/games/quiz/hint', name: 'frontend.hollywool.engage.quiz.hint', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function hint(Request $request, SalesChannelContext $context): JsonResponse
    {
        $answer = $this->guardedQuizCall($request, $context);
        if ($answer !== null) {
            return $answer;
        }
        $question = ($request->request->all()['question'] ?? null);
        if (!\is_string($question) || preg_match('/^[0-9]{1,3}$/', $question) !== 1) {
            return new JsonResponse(['ok' => false, 'reason' => 'badRequest']);
        }

        return new JsonResponse($this->games->hint(
            $context->getCustomer()->getId(),
            'quiz',
            (string) ($request->request->all()['token'] ?? null),
            (int) $question,
            $context->getSalesChannelId(),
            new \DateTimeImmutable('now'),
        ));
    }

    #[Route(path: '/account/club/games/quiz/reveal', name: 'frontend.hollywool.engage.quiz.reveal', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function reveal(Request $request, SalesChannelContext $context): JsonResponse
    {
        $answer = $this->guardedQuizCall($request, $context);
        if ($answer !== null) {
            return $answer;
        }
        $params = $request->request->all();
        $question = $params['question'] ?? null;
        $answerIndex = $params['answer'] ?? null;
        $answerMs = $params['answerMs'] ?? null;
        $open = ($params['phase'] ?? null) === 'open';
        if (!\is_string($question) || preg_match('/^[0-9]{1,3}$/', $question) !== 1
            || (!$open && (!\is_string($answerIndex) || preg_match('/^-?[0-9]{1,3}$/', $answerIndex) !== 1))
            || ($answerMs !== null && (!\is_string($answerMs) || preg_match('/^[0-9]{1,9}$/', $answerMs) !== 1))) {
            return new JsonResponse(['ok' => false, 'reason' => 'badRequest']);
        }

        return new JsonResponse($this->games->reveal(
            $context->getCustomer()->getId(),
            'quiz',
            (string) ($request->request->all()['token'] ?? null),
            (int) $question,
            $open ? -1 : (int) $answerIndex,
            $context->getSalesChannelId(),
            new \DateTimeImmutable('now'),
            $answerMs === null ? null : (int) $answerMs,
            $open,
        ));
    }

    #[Route(path: '/account/club/games/quiz/products', name: 'frontend.hollywool.engage.quiz.products', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]
    public function products(Request $request, SalesChannelContext $context): JsonResponse
    {
        if (!$this->config->games($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        if ($this->suggester === null) {
            return new JsonResponse(['ok' => true, 'products' => []]);
        }
        $raw = ($request->request->all()['topics'] ?? null);
        $topics = [];
        if (\is_string($raw) && \strlen($raw) <= 64) {
            foreach (explode(',', $raw) as $part) {
                $topic = strtolower(trim($part));
                if (\in_array($topic, QuizRules::TOPICS, true) && !\in_array($topic, $topics, true)) {
                    $topics[] = $topic;
                }
            }
        }

        $products = [];
        foreach ($this->suggester->suggest($context, $topics) as $product) {
            $products[] = [
                'name' => $product['name'],
                'url' => $this->generateUrl('frontend.detail.page', ['productId' => $product['id']]),
                'cover' => $product['cover'],
                'price' => $product['price'],
            ];
        }

        return new JsonResponse([
            'ok' => true,
            'products' => $products,
            'currency' => $context->getCurrency()->getIsoCode(),
        ]);
    }

    /**
     * The shared guard of the two session routes: 404 while the games flag is
     * off or the caller is a guest, 403 on a foreign Origin, 400 on a token or
     * a question that cannot be valid at all.
     */
    private function guardedQuizCall(Request $request, SalesChannelContext $context): ?JsonResponse
    {
        if (!$this->config->games($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            throw new NotFoundHttpException();
        }
        if (!$this->origins->allows($request)) {
            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);
        }
        $token = ($request->request->all()['token'] ?? null);
        if (!\is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return new JsonResponse(['ok' => false, 'reason' => 'badRequest']);
        }

        return null;
    }
}
