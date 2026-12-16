<?php declare(strict_types=1);

namespace Hollywool\Projects\Storefront\Controller;

use Hollywool\Projects\Service\PhotoStore;
use Hollywool\Projects\Service\ProjectsConfig;
use Hollywool\Projects\Service\ProjectSnapshot;
use Hollywool\Projects\Service\ProjectStore;
use Hollywool\Projects\Service\ProjectText;
use Hollywool\Projects\Service\ProjectViewBuilder;
use Hollywool\Projects\Service\WorksCacheInvalidator;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Storefront\Page\GenericPageLoader;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The author's side: list, diary, materials, preview, send for review, withdraw.
 * Each route needs a logged-in customer and the private-projects flag; every project id is
 * checked against the customer, a foreign id answers 404.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID], '_loginRequired' => true, PlatformRequest::ATTRIBUTE_NO_STORE => true])]
class AccountProjectsController extends StorefrontController
{
    private const MAX_PHOTOS_PER_ENTRY = 4;

    public function __construct(
        private readonly GenericPageLoader $pageLoader,
        private readonly ProjectsConfig $config,
        private readonly ProjectStore $store,
        private readonly ProjectViewBuilder $views,
        private readonly PhotoStore $photos,
        private readonly WorksCacheInvalidator $cache,
    ) {
    }

    #[Route(path: '/account/projects', name: 'frontend.hollywool.projects.list', methods: ['GET'])]
    public function list(Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $page = $this->pageLoader->load($request, $context);
        $page->getMetaInformation()?->setRobots('noindex,nofollow');

        $patternId = $request->query->getString('pattern') ?: null;
        $labels = $patternId ? $this->store->productLabels([$patternId], $context->getLanguageId(), $context->getSalesChannelId()) : [];

        return $this->renderStorefront('@HollywoolProjects/storefront/page/account/projects/list.html.twig', [
            'page' => $page,
            'projects' => $this->store->listOwned($customerId, $context->getSalesChannelId()),
            'pseudonym' => $this->store->pseudonym($customerId),
            'startPattern' => $patternId && isset($labels[$patternId]) ? ['id' => $patternId, 'name' => $labels[$patternId]['name']] : null,
            'publicGallery' => $this->config->publicGallery($context->getSalesChannelId()),
        ]);
    }

    #[Route(path: '/account/projects', name: 'frontend.hollywool.projects.create', methods: ['POST'])]
    public function create(Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $title = ProjectText::line($request->request->get('title'), 160);
        $pseudonym = ProjectText::line($request->request->get('pseudonym'), 40);
        if ($title === '') {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.titleNeeded'));

            return $this->redirectToRoute('frontend.hollywool.projects.list', [], Response::HTTP_SEE_OTHER);
        }
        if ($pseudonym !== '') {
            $this->store->savePseudonym($customerId, $pseudonym);
        }
        $pattern = $request->request->getString('patternProductId') ?: null;
        $id = $this->store->create($customerId, $context->getSalesChannelId(), $context->getLanguageId(), $title, $pattern);
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.created'));

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}', name: 'frontend.hollywool.projects.show', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['GET'])]
    public function show(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $project = $this->owned($projectId, $customerId);
        $page = $this->pageLoader->load($request, $context);
        $page->getMetaInformation()?->setRobots('noindex,nofollow');

        $materials = $this->store->materials($projectId);
        $ids = array_values(array_filter(array_column($materials, 'product_id')));
        if ($project['pattern_product_id']) {
            $ids[] = $project['pattern_product_id'];
        }
        $updates = $this->store->updates($projectId);
        $photos = $this->store->photos($projectId);
        $photosByUpdate = [];
        foreach ($photos as $photo) {
            $photosByUpdate[$photo['update_id'] ?? 'project'][] = $photo;
        }

        return $this->renderStorefront('@HollywoolProjects/storefront/page/account/projects/show.html.twig', [
            'page' => $page,
            'project' => $project,
            'updates' => $updates,
            'materials' => $materials,
            'photosByUpdate' => $photosByUpdate,
            'labels' => $this->store->productLabels($ids, $context->getLanguageId(), $context->getSalesChannelId()),
            'pseudonym' => $this->store->pseudonym($customerId),
            'isPublished' => $project['published_revision'] !== null && $project['hidden_at'] === null,
            'publicGallery' => $this->config->publicGallery($context->getSalesChannelId()),
            'readiness' => ProjectSnapshot::readiness($this->snapshot($project, $customerId)),
        ]);
    }

    /** The preview shows exactly the page a guest would get: same template, built from the same snapshot. */
    #[Route(path: '/account/projects/{projectId}/preview', name: 'frontend.hollywool.projects.preview', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['GET'])]
    public function preview(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $project = $this->owned($projectId, $customerId);
        $snapshot = $this->snapshot($project, $customerId);
        $page = $this->pageLoader->load($request, $context);
        $page->getMetaInformation()?->setRobots('noindex,nofollow');

        return $this->renderStorefront('@HollywoolProjects/storefront/page/projects/detail.html.twig', [
            'page' => $page,
            'work' => ['id' => $projectId, 'slug' => '', 'reactions' => 0, 'languageId' => $context->getLanguageId(), 'publishedAt' => null, 'snapshot' => $snapshot],
            'view' => $this->views->detail($snapshot, $context->getLanguageId(), $context->getSalesChannelId()),
            'preview' => true,
            'previewProjectId' => $projectId,
            'readiness' => ProjectSnapshot::readiness($snapshot),
            'sameLanguage' => true,
            'commentsOn' => false,
            'comments' => [],
            'reacted' => false,
            'loggedIn' => true,
            'canWrite' => true,
        ]);
    }

    #[Route(path: '/account/projects/{projectId}/entry', name: 'frontend.hollywool.projects.entry', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function entry(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $body = ProjectText::clean($request->request->get('body'), 2000);
        $stage = ProjectText::stage($request->request->get('stage'));
        $public = $request->request->getBoolean('public');

        $uploads = array_slice(array_filter((array) $request->files->get('photos'), static fn ($f) => $f instanceof UploadedFile && $f->getError() !== \UPLOAD_ERR_NO_FILE), 0, self::MAX_PHOTOS_PER_ENTRY);
        $stored = [];
        foreach ($uploads as $upload) {
            $result = $this->photos->store($upload);
            if ($result === null) {
                $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.photoRejected'));
                continue;
            }
            $stored[] = $result;
        }
        if ($body === '' && $stored === []) {
            if ($uploads === []) {
                $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.entryEmpty'));
            }

            return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
        }

        $updateId = $this->store->addUpdate($projectId, $stage, $body, $public);
        $alt = ProjectText::line($request->request->get('alt'), 160);
        foreach ($stored as $file) {
            // A photo is public only if the author says so; it is still shown only with a public entry.
            $this->store->addPhoto($projectId, $updateId, $file['file'], $file['width'], $file['height'], $alt, $public);
        }
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.entrySaved'));

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/cover', name: 'frontend.hollywool.projects.cover', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function cover(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $alt = ProjectText::line($request->request->get('alt'), 160);
        $upload = $request->files->get('photo');
        if (!$upload instanceof UploadedFile || $upload->getError() === \UPLOAD_ERR_NO_FILE) {
            $upload = $request->files->get('camera');
        }
        if ($upload instanceof UploadedFile && $upload->getError() !== \UPLOAD_ERR_NO_FILE) {
            $result = $this->photos->store($upload);
            if ($result === null) {
                $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.photoRejected'));
            } else {
                $this->store->addPhoto($projectId, null, $result['file'], $result['width'], $result['height'], $alt, // An unticked box is not sent at all: a missing field means private, never public.
                    $request->request->getBoolean('public'));
                $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.entrySaved'));
            }
        }

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/progress', name: 'frontend.hollywool.projects.progress', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function progress(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $state = ProjectText::progress($request->request->get('state'));
        if ($state !== null) {
            $this->store->setProgress($projectId, $customerId, $state);
        }

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/material', name: 'frontend.hollywool.projects.material', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function material(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $number = ProjectText::line($request->request->get('productNumber'), 64);
        $label = ProjectText::line($request->request->get('label'), 160);
        $quantity = $request->request->getInt('quantity') > 0 ? min(9999, $request->request->getInt('quantity')) : null;
        $unit = ProjectText::line($request->request->get('unit'), 16) ?: null;
        $productId = $number !== '' ? $this->views->productIdByNumber($number, $context->getSalesChannelId()) : null;

        if ($number !== '' && $productId === null) {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.productUnknown'));
        } elseif ($productId === null && $label === '') {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.materialEmpty'));
        } else {
            $this->store->addMaterial($projectId, $productId, $productId === null ? $label : null, $quantity, $unit);
            $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.materialSaved'));
        }

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/material/{materialId}/remove', name: 'frontend.hollywool.projects.material.remove', requirements: ['projectId' => '[0-9a-f]{32}', 'materialId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function removeMaterial(string $projectId, string $materialId, SalesChannelContext $context): Response
    {
        $this->owned($projectId, $this->member($context));
        $this->store->removeMaterial($projectId, $materialId);

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/visibility', name: 'frontend.hollywool.projects.visibility', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function visibility(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $this->owned($projectId, $this->member($context));
        $kind = $request->request->getString('kind');
        $target = $request->request->getString('target');
        $public = $request->request->getBoolean('public');
        if (preg_match('/^[0-9a-f]{32}$/', $target) && \in_array($kind, ['update', 'photo'], true)) {
            // Making something private can change the published copy: read the product-page tags
            // before, flush them after, like a withdrawal.
            $tags = $public ? [] : $this->cache->tagsFor($projectId);
            if ($kind === 'update') {
                $this->store->setUpdatePublic($projectId, $target, $public);
            } else {
                $this->store->setPhotoPublic($projectId, $target, $public);
            }
            $this->cache->flush($tags);
        }

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/submit', name: 'frontend.hollywool.projects.submit', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function submit(string $projectId, Request $request, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        if (!$this->config->publicGallery($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $project = $this->owned($projectId, $customerId);
        $snapshot = $this->snapshot($project, $customerId);
        $missing = ProjectSnapshot::readiness($snapshot);
        if ($missing !== null) {
            $this->addFlash(self::DANGER, $this->trans('hollywool.projects.flash.notReady.' . $missing));
        } elseif (!$this->store->submit($projectId, $customerId, $snapshot)) {
            $this->addFlash(self::DANGER, $this->trans('error.message-default'));
        } else {
            $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.submitted'));
        }

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/withdraw', name: 'frontend.hollywool.projects.withdraw', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function withdraw(string $projectId, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $tags = $this->cache->tagsFor($projectId);
        $this->store->withdraw($projectId, $customerId);
        $this->cache->flush($tags);
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.withdrawn'));

        return $this->redirectToRoute('frontend.hollywool.projects.show', ['projectId' => $projectId], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/account/projects/{projectId}/delete', name: 'frontend.hollywool.projects.delete', requirements: ['projectId' => '[0-9a-f]{32}'], methods: ['POST'])]
    public function delete(string $projectId, SalesChannelContext $context): Response
    {
        $customerId = $this->member($context);
        $this->owned($projectId, $customerId);
        $tags = $this->cache->tagsFor($projectId);
        $files = $this->store->delete($projectId, $customerId) ?? [];
        $this->cache->flush($tags);
        foreach ($files as $file) {
            $this->photos->remove($file);
        }
        $this->addFlash(self::SUCCESS, $this->trans('hollywool.projects.flash.deleted'));

        return $this->redirectToRoute('frontend.hollywool.projects.list', [], Response::HTTP_SEE_OTHER);
    }

    private function member(SalesChannelContext $context): string
    {
        if (!$this->config->privateProjects($context->getSalesChannelId())) {
            throw new NotFoundHttpException();
        }
        $customerId = ProjectViewBuilder::customerId($context);
        if ($customerId === null) {
            // Guests and accounts with an unfinished double opt-in have no projects.
            throw new NotFoundHttpException();
        }

        return $customerId;
    }

    /** @return array<string,mixed> */
    private function owned(string $projectId, string $customerId): array
    {
        return $this->store->findOwned($projectId, $customerId) ?? throw new NotFoundHttpException();
    }

    /** @param array<string,mixed> $project @return array<string,mixed> */
    private function snapshot(array $project, string $customerId): array
    {
        // A pattern that has since become inactive or hidden in this channel does not travel into the copy.
        $project['pattern_product_id'] = $this->store->visibleProductId($project['pattern_product_id'] ?? null, $project['sales_channel_id']);
        return ProjectSnapshot::build(
            $project,
            (string) $this->store->pseudonym($customerId),
            $this->store->updates($project['id']),
            $this->store->photos($project['id']),
            $this->store->materials($project['id']),
        );
    }
}
