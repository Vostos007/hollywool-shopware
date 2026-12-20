<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront;

use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\Locale\LocaleSurfacePolicy;
use Hollywool\Perf\Storefront\Subscriber\SitemapParentCanonicalSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

class SitemapParentCanonicalSubscriberTest extends TestCase
{
    public function test_rewrite_sitemap_drops_non_canonical_detail_paths_and_rewrites_slug(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [],
            [
                [
                    'alt_path' => 'Sandnes-Garn-stitch-holder-2-100-mm/HW-SG-schnuere-sandnes',
                    'canon_path' => 'Sandnes-Garn-stitch-holder/HW-SANDNESGARN-93002B-schnuere-sandnes',
                ],
            ]
        );
        $conn->method('fetchFirstColumn')->willReturn([
            'Sandnes-Garn-pattern-booklet-Tema-74-Marius-Jul-Christmas-Pattern/191-9047400-000001',
        ]);

        $policy = $this->createMock(LocaleSurfacePolicy::class);
        $subscriber = new SitemapParentCanonicalSubscriber(
            $conn,
            new NullLogger(),
            sys_get_temp_dir(),
            $policy
        );

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc>https://hollywool.eu/Sandnes-Garn-stitch-holder-2-100-mm/HW-SG-schnuere-sandnes</loc></url>
    <url><loc>https://hollywool.eu/Sandnes-Garn-pattern-booklet-Tema-74-Marius-Jul-Christmas-Pattern/191-9047400-000001</loc></url>
    <url><loc>https://hollywool.eu/Guides/Merino-Yarn/</loc></url>
</urlset>
XML;

        $file = tempnam(sys_get_temp_dir(), 'sitemap');
        self::assertNotFalse($file);
        file_put_contents($file, gzencode($xml));

        $method = new ReflectionMethod(SitemapParentCanonicalSubscriber::class, 'rewriteSitemapFile');
        $method->setAccessible(true);
        $method->invoke(
            $subscriber,
            $file,
            [
                'Sandnes-Garn-stitch-holder-2-100-mm/HW-SG-schnuere-sandnes' => 'Sandnes-Garn-stitch-holder/HW-SANDNESGARN-93002B-schnuere-sandnes',
            ],
            [
                'Sandnes-Garn-pattern-booklet-Tema-74-Marius-Jul-Christmas-Pattern/191-9047400-000001' => true,
            ],
            [],
            '',
            'sc',
            'lang'
        );

        $out = gzdecode((string) file_get_contents($file));
        self::assertIsString($out);
        self::assertStringContainsString('Sandnes-Garn-stitch-holder/HW-SANDNESGARN-93002B-schnuere-sandnes', $out);
        self::assertStringNotContainsString('Sandnes-Garn-stitch-holder-2-100-mm', $out);
        self::assertStringNotContainsString('191-9047400-000001', $out);
        self::assertStringContainsString('Guides/Merino-Yarn', $out);

        @unlink($file);
    }
}
