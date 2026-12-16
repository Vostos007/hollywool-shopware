<?php declare(strict_types=1);

/**
 * Self-test: Wave 1 ships without any PDF language label.
 * PatternFileLanguagesSubscriber always marks digital products checked with an empty label
 * (so PDP renders generic digital PDF copy); PdfReviewCommand and hollywool_kit_pdf_review
 * migration are removed; SyncCustomFieldRecipesCommand does not require PDF language review.
 */

$root = dirname(__DIR__, 3);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$subSrc = file_get_contents($root . '/src/Storefront/Subscriber/PatternFileLanguagesSubscriber.php');
$syncSrc = file_get_contents($root . '/src/Command/SyncCustomFieldRecipesCommand.php');
$mapperSrc = file_get_contents($root . '/src/Kit/KitCustomFieldRecipeMapper.php');

assertTrue(
    \is_string($subSrc)
        && str_contains($subSrc, "'checked' => true, 'codes' => [], 'label' => ''")
        && !str_contains($subSrc, 'hollywool_kit_pdf_review')
        && !str_contains($subSrc, 'publicUrl'),
    'PatternFileLanguagesSubscriber always emits empty label (generic PDF copy) without DB or public URLs',
);

assertTrue(
    \is_string($syncSrc)
        && !str_contains($syncSrc, 'hollywool_kit_pdf_review')
        && !str_contains($syncSrc, 'verified_pdf_languages'),
    'SyncCustomFieldRecipesCommand does not require PDF language review',
);

assertTrue(
    \is_string($mapperSrc)
        && !str_contains($mapperSrc, 'missing_verified_pdf_languages'),
    'KitCustomFieldRecipeMapper dropped missing_verified_pdf_languages',
);

assertTrue(
    !file_exists($root . '/src/Command/PdfReviewCommand.php')
        && !file_exists($root . '/src/Migration/Migration1782050000KitPdfReview.php')
        && !file_exists($root . '/src/Kit/PatternFileLanguages.php'),
    'PdfReviewCommand, Migration1782050000KitPdfReview, and PatternFileLanguages removed',
);

echo "PatternFileLanguagesSelfTest: OK\n";
