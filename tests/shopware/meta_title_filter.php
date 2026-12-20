<?php declare(strict_types=1);

// Calls the real MetaTitleTwigExtension::title() for Jinja test stands: STDIN is a JSON list of title() arguments.
require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/MetaTitleTwigExtension.php';
$args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
echo (new Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension())->title(...$args);
