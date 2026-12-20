<?php declare(strict_types=1);

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$plugin = $root . '/shopware/custom/plugins/HollywoolPerf/src';
$extension = $plugin . '/Storefront/Twig/MetaTitleTwigExtension.php';
$env = new Twig\Environment(new HwPdpRender\HwLoader(
    $plugin . '/Resources/views', __DIR__ . '/pdp_v2_render/core_views'
), ['autoescape' => 'html']);
$env->addExtension(new HwPdpRender\HwExtensions(new HwPdpRender\HwTranslations([]), []));
HwPdpRender\HwExtensions::$environment = $env;
if (is_file($extension)) {
    require_once $extension;
    $env->addExtension(new Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension());
}
$rows = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$results = [];
foreach ($rows as $row) {
    $view = ($row['productView'] ?? false) ? 'page/product-detail/meta.html.twig' : 'layout/meta.html.twig';
    $template = $env->createTemplate('{% extends "@HwPlugin/storefront/' . $view . '" %}
        {% block layout_head_inner %}<title>{% block layout_head_title_inner %}{{ parent() }}{% endblock %}</title>{% endblock %}');
    $results[] = trim($template->render([
        'page' => $row['page'] ?? [], 'metaTitle' => $row['title'],
        'app' => ['request' => ['pathInfo' => $row['requestPath'] ?? '', 'attributes' => new class($row) {
            public function __construct(private array $row) {}
            public function get(string $key): mixed { return $key === '_route_params' ? ($this->row['routeParams'] ?? []) : null; }
        }]],
    ]));
}
echo json_encode($results, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
