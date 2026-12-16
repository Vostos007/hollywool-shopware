<?php declare(strict_types=1);

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelNavigableUrl.php';

    $url = $argv[1] ?? '';
    echo json_encode([
        'accepted' => \Hollywool\Perf\Storefront\ContentPanel\ContentPanelNavigableUrl::accept($url),
    ], JSON_THROW_ON_ERROR);
}