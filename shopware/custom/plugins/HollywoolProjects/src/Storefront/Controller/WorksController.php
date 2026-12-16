<?php declare(strict_types=1);

namespace Hollywool\Projects\Storefront\Controller;

use Hollywool\Projects\Service\PhotoStore;
use Hollywool\Projects\Service\ProjectsConfig;
use Hollywool\Projects\Service\ProjectStore;
use Hollywool\Projects\Service\ProjectText;
use Hollywool\Projects\Service\ProjectViewBuilder;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public side: the gallery, one work, its photos, and the member actions on a work
 * (support, comment, report, "I want to knit this"). Reading needs no login; every write
 * needs a confirmed account and its own flag.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class WorksController extends StorefrontController
{
    private const STATES = ['done', 'in_progress'];

    public function __construct(
        private readonly GenericPageLoader $pageLoader,
        private readonly ProjectsConfig $config,
        private readonly ProjectStore $store,
        private readonly ProjectViewBuilder $views,
        private readonly PhotoStore $photos,
    ) {
    }

    #[Route(path: '/works', name: 'frontend.hollywool.works.gallery', defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true], methods: ['GET'])]
    public function gallery(Request $request, SalesChannelContext $context): Response
    {
        $this->requireGallery($context);

        $state = $request->query->getString('state');
        $state = \in_array($state, self::STATES, true) ? $state : null;
        $pattern = $request->query->getString('pattern') ?: null;
        $sort = $request->query->getString('sort') === 'new' ? 'new' : 'helpful';
        $pageNo = max(1, $request->query->getInt('page', 1));

        $result = $this->store->gallery($context->getSalesChannelId(), $state, $pattern, $sort, $pageNo);
        $page = $this->pageLoader->load($request, $context);
        // The list is a filtered, sorted, paged view of the same works: never indexed itself.
        $page->getMetaInformation()?->setRobots('noindex,follow');

        $labels = $this->labelsFor($result['items'], $context);
        $pages = max(1, (int) ceil($result['total'] / ProjectStore::PAGE_SIZE));

        return $this->renderStorefront('@HollywoolProjects/storefront/page/projects/gallery.html.twig', [
            'page' => $page,
            'works' => $result['items'],
            'labels' => $labels,
            'total' => $result['total'],
            'filter' => ['state' => $state, 'pattern' => $pattern, 'sort' => $sort, 'page' => min($pageNo, $pages)],
            'pages' => $pages,
            'currentLanguageId' => $context->getLanguageId(),
            'canWrite' => $this->config->privateProjects($context->getSalesChannelId()),
        ]);
    }

    #[Route(path: '/works/{slug}', name: 'frontend.hollywool.works.detail', defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true], requirements: ['slug' => '[a-z0-9-]+'], methods: ['GET'])]
    public function detail(string $slug, Request $request, SalesChannelContext $context): Response
    {
        $this->requireGallery($context);
        $work = $this->store->publicBySlug($context->getSalesChannelId(), $slug);
        if ($work === null) {
            // Removed or withdrawn: the normal 404, no redirect to the home page.
            throw new NotFoundHttpException();
        }

        $page = $this->pageLoader->load($request, $context);
        $sameLanguage = $work['languageId'] === $context->getLanguageId();
        $indexable = $work['indexable'] && $sameLanguage && $this->config->indexing($context->getSalesChannelId());
        $page->getMetaInformation()?->setRobots($indexable ? 'index,follow' : 'noindex,follow');
        $page->getMetaInformation()?->setMetaTitle((string) ($work['snapshot']['title'] ?? ''));

        $customerId = ProjectViewBuilder::customerId($context);
        $commentsOn = $this->config->comments($context->getSalesChannelId());

        return $this->renderStorefront('@HollywoolProjects/storefront/page/projects/detail.html.twig', [
            'page' => $page,
            'work' => $work,
            'view' => $this->views->detail($work['snapshot'], $context->getLanguageId(), $context->getSalesChannelId()),
            'preview' => false,
            'sameLanguage' => $sameLanguage,
            'commentsOn' => $commentsOn,
            'comments' => $commentsOn ? $this->store->comments($work['id']) : [],
            'reacted' => $this->store->hasReacted($work['id'], $customerId),
            'loggedIn' => $customerId !== null,
            'canWrite' => $this->config->privateProjects($context->getSalesChannelId()),
        ]);
    }

    #[Route(path: '/works/photo/{photoId}', name: 'frontend.hollywool.works.photo', defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true], requirements: ['photoId' => '[0-9a-f]{32}'], methods: ['GET'])]
    public function photo(string $photoId, Request $request, SalesChannelContext $context): Response
    {
        $found = $this->store->photoFile($photoId, ProjectViewBuilder::customerId($context), $context->getSalesChannelId(), $this->config->publicGallery($context->getSalesChannelId()));
        $path = $found === null ? null : $this->photos->path($found['file']);
        if ($path === null || !is_file($path)) {
            throw new NotFoundHttpException();
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'image/jpeg');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($found['public']) {
            // Revalidate on every use: a photo the author makes private must stop being served at
            // once, so no age-based caching. The file name never changes its bytes, so the tag is its hash.
            $response->headers->set('Cache-Control', 'public, no-cache');
            $response->setEtag(hash('sha256', $found['file']));
            $response->isNotModified($request);
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    #[Route(path: '/works/{slug}/support', name: 'frontend.hollywool.works.support', requirements: ['slug' => '[a-z0-9-]+'], methods: ['POST'])]
    public function support(string $slug, Request $request, SalesChannelContext $context): Response
    {
        [$work, $customerId] = $this->memberAction($slug, $request, $context, true);
        if ($customerId === null) {
            return $this->loginRedirect($slug, $request);
        }
        $this->store->toggleReaction($work['id'], $customerId);

        return $this->redirectToRoute('frontend.hollywool.works.detail', ['slug' => $slug]);
    }

    #[Route(path: '/works/{slug}/comment', name: 'frontend.hollywool.works.comment', requirements: ['slug' => '[a-z0-9-]+'], methods: ['POST'])]
    public function comment(string $slug, Request $request, SalesChannelContext $context): Response
    {
        [$work, $customerId] = $this->memberAction($slug, $request, $context, true);
        if ($customerId === null) {
            return $this->loginRedirect($slug, $request);
        }
        $body = ProjectText::clean($request->request->get('body'), 1000);
        $pseudonym = $this->store->pseudonym($customerId);
        if ($body === '') {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.commentEmpty'));
        } elseif ($pseudonym === null) {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.pseudonymNeeded'));

            return $this->redirectToRoute('frontend.hollywool.projects.list');
        } elseif ($this->store->addComment($work['id'], $request->request->getString('parent') ?: null, $customerId, $pseudonym, $body) === null) {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.commentRate'));
        } else {
            $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.commentSaved'));
        }

        return $this->redirectToRoute('frontend.hollywool.works.detail', ['slug' => $slug], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/works/{slug}/report', name: 'frontend.hollywool.works.report', requirements: ['slug' => '[a-z0-9-]+'], methods: ['POST'])]
    public function report(string $slug, Request $request, SalesChannelContext $context): Response
    {
        [$work, $customerId] = $this->memberAction($slug, $request, $context, false);
        if ($customerId === null) {
            return $this->loginRedirect($slug, $request);
        }
        $reason = ProjectText::line($request->request->get('reason'), 300);
        $comment = $request->request->getString('comment') ?: null;
        $this->store->report($work['id'], $comment, $customerId, $reason === '' ? '-' : $reason);
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.reported'));

        return $this->redirectToRoute('frontend.hollywool.works.detail', ['slug' => $slug], Response::HTTP_SEE_OTHER);
    }

    /** "I want to knit this": a private project with the same pattern and product links, no foreign photos or text. */
    #[Route(path: '/works/{slug}/want', name: 'frontend.hollywool.works.want', requirements: ['slug' => '[a-z0-9-]+'], methods: ['POST'])]
    public function want(string $slug, Request $request, SalesChannelContext $context): Response
    {
        $this->requireGallery($context);
        if (!$this->config->privateProjects($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customerId = ProjectViewBuilder::customerId($context);
        if ($customerId === null) {
            return $this->loginRedirect($slug, $request);
        }
        $work = $this->store->publicBySlug($context->getSalesChannelId(), $slug);
        if ($work === null) {
            throw new NotFoundHttpException();
        }
        $snapshot = $work['snapshot'];
        $patternId = $snapshot['patternProductId'] ?? null;
        $labels = $this->store->productLabels($patternId ? [$patternId] : [], $context->getLanguageId(), $context->getSalesChannelId());
        $name = $patternId && !empty($labels[$patternId]['name']) ? $labels[$patternId]['name'] : (string) $snapshot['title'];
        $id = $this->store->create($customerId, $context->getSalesChannelId(), $context->getLanguageId(), ProjectText::line($this->trans('hollywool.projects.account.wantTitle', ['%name%' => $name]), 160), $patternId);
        foreach ($snapshot['materials'] ?? [] as $material) {
            if (!empty($material['productId'])) {
                $this->store->addMaterial($id, $material['productId'], null, null, null);
            }
        }
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.wantCreated'));

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $id], Response::HTTP_SEE_OTHER);
    }

    private function requireGallery(SalesChannelContext $context): void
    {
        if (!$this->config->publicGallery($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
    }

    /** @return array{0:array<string,mixed>,1:?string} */
    private function memberAction(string $slug, Request $request, SalesChannelContext $context, bool $needsComments): array
    {
        $this->requireGallery($context);
        if ($needsComments && !$this->config->comments($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $work = $this->store->publicBySlug($context->getSalesChannelId(), $slug);
        if ($work === null) {
            throw new NotFoundHttpException();
        }

        return [$work, ProjectViewBuilder::customerId($context)];
    }

    private function loginRedirect(string $slug, Request $request): Response
    {
        $this->addFlash(self::INFO, $this->trans('hollywool.projects.flash.loginNeeded'));

        return $this->redirectToRoute('frontend.account.login.page', ['redirectTo' => 'frontend.hollywool.works.detail', 'redirectParameters' => json_encode(['slug' => $slug], \JSON_THROW_ON_ERROR)]);
    }

    /** @param list<array<string,mixed>> $items @return array<string,array<string,mixed>> */
    private function labelsFor(array $items, SalesChannelContext $context): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (!empty($item['snapshot']['patternProductId'])) {
                $ids[] = $item['snapshot']['patternProductId'];
            }
        }

        return $this->store->productLabels($ids, $context->getLanguageId(), $context->getSalesChannelId());
    }
}
