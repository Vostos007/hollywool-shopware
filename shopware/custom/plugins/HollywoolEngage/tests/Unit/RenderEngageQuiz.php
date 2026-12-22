<?php declare(strict_types=1);

require dirname(__DIR__, 6) . '/tests/shopware/pdp_v2_render/autoload_twig.php';

$resources = dirname(__DIR__, 2) . '/src/Resources';
$locale = $argv[1];
$template = file_get_contents($resources . '/views/storefront/page/account/club/games/quiz.html.twig');
$loader = new \Twig\Loader\ArrayLoader([
    'quiz' => str_replace('sw_extends', 'extends', $template),
    '@Storefront/storefront/base.html.twig' => '<!doctype html><html lang="' . htmlspecialchars($locale, ENT_QUOTES) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>{% block base_content %}{% endblock %}</body></html>',
]);
$twig = new \Twig\Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
$labels = json_decode(file_get_contents($resources . "/snippet/storefront.$locale.json"), true, 512, JSON_THROW_ON_ERROR);
$twig->addFilter(new \Twig\TwigFilter('trans', static function (string $key, array $parameters = []) use ($labels): string {
    $label = $labels;
    foreach (explode('.', $key) as $segment) {
        $label = $label[$segment] ?? throw new \RuntimeException("Missing snippet $key");
    }

    return strtr($label, $parameters);
}));
$twig->addFilter(new \Twig\TwigFilter('sw_sanitize', static fn (string $label): string => strip_tags($label)));
$twig->addFunction(new \Twig\TwigFunction('path', static fn (string $route): string => $route === 'frontend.hollywool.engage.club' ? '/account/club' : '/api/' . substr($route, strrpos($route, '.') + 1)));
$origin = $argv[3] ?? '';
$twig->addFunction(new \Twig\TwigFunction('asset', static fn (string $path): string =>
    $origin === '' ? '/' . (str_ends_with($path, '.webp') ? $path : basename($path)) : "$origin/$path?1790251415"));

echo $twig->render('quiz', [
    'app' => ['request' => ['locale' => $locale]],
    'quizPreview' => ['questionMs' => 12000, 'minAnswerMs' => (int) ($argv[2] ?? 2500), 'points' => 17, 'coins' => 4],
]);
