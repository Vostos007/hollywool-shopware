<?php declare(strict_types=1);

require_once __DIR__ . '/../../scripts/guides_batch1_helpers.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$blocks = [
    ['id' => 'base', 'position' => 0],
    ['id' => 'row', 'position' => 1],
    ['id' => 'tail', 'position' => 2],
    ['id' => 'editor', 'position' => 3],
];
check(
    guidesBatch1BlockPositions($blocks, 'row', 'tail') === [1, 2],
    'repeat apply must preserve managed block positions',
);
check(
    guidesBatch1BlockPositions([['id' => 'base', 'position' => 4]], 'row', 'tail') === [5, 6],
    'first apply must append both managed blocks',
);

$missing = guidesBatch1MissingTranslations(
    [['cms_slot_id' => 'slot', 'language_id' => 'en']],
    'slot',
    ['en', 'fr'],
);
check(
    $missing === [['slotId' => 'slot', 'languageId' => 'fr']],
    'rollback metadata must identify translations created by apply',
);

$tmp = tempnam(sys_get_temp_dir(), 'guides-receipt-');
check($tmp !== false, 'temporary receipt path must be created');
guidesBatch1WriteReceipt($tmp, '{"ok":true}');
check(file_get_contents($tmp) === '{"ok":true}', 'receipt must be readable after atomic write');
unlink($tmp);

$payload = tempnam(sys_get_temp_dir(), 'guides-payload-');
check($payload !== false, 'temporary payload path must be created');
check(guidesBatch1RequirePayload($payload, __DIR__) === $payload, 'explicit payload must resolve');
unlink($payload);

$missingPayloadRejected = false;
try {
    guidesBatch1RequirePayload(null, __DIR__);
} catch (RuntimeException) {
    $missingPayloadRejected = true;
}
check($missingPayloadRejected, 'plan/apply must reject an omitted payload');

$script = file_get_contents(__DIR__ . '/../../scripts/guides_batch1_apply.php');
check($script !== false, 'apply script must be readable');
check(
    strpos($script, 'if ($rollback !== null)') < strpos($script, 'guidesBatch1RequirePayload'),
    'rollback dispatch must happen before payload validation',
);
check(
    strpos($script, 'guidesBatch1WriteReceipt') < strpos($script, '// ---- section css class ----'),
    'receipt metadata must be persisted before the first CMS mutation',
);
check(
    str_contains($script, 'if ($failures > 0)'),
    'partial apply and dry-run failures must return nonzero',
);
check(
    str_contains($script, "\$slotTranslationRepository->delete"),
    'rollback must delete translations created by apply',
);

echo "guides batch1 helpers: OK\n";
