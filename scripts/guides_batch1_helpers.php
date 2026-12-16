<?php declare(strict_types=1);

function guidesBatch1RequirePayload(?string $payloadArg, string $scriptDir): string
{
    if ($payloadArg === null || $payloadArg === '') {
        throw new RuntimeException('--payload=<path> is required for plan/apply');
    }

    $path = str_starts_with($payloadArg, '/') ? $payloadArg : $scriptDir . '/' . $payloadArg;
    if (!is_file($path)) {
        throw new RuntimeException("payload not found: $path");
    }

    return $path;
}

/** @return array{0: int, 1: int} */
function guidesBatch1BlockPositions(array $blocks, string $rowBlockId, string $tailBlockId): array
{
    $maxUnmanaged = 0;
    $rowPosition = null;
    $tailPosition = null;
    foreach ($blocks as $block) {
        $position = (int) $block['position'];
        if ($block['id'] === $rowBlockId) {
            $rowPosition = $position;
        } elseif ($block['id'] === $tailBlockId) {
            $tailPosition = $position;
        } else {
            $maxUnmanaged = max($maxUnmanaged, $position);
        }
    }

    $rowPosition ??= $tailPosition !== null ? max(0, $tailPosition - 1) : $maxUnmanaged + 1;
    $tailPosition ??= max($maxUnmanaged + 1, $rowPosition + 1);

    return [$rowPosition, $tailPosition];
}

function guidesBatch1MissingTranslations(
    array $translations,
    string $slotId,
    array $languageIds,
): array {
    $existing = [];
    foreach ($translations as $translation) {
        if ($translation['cms_slot_id'] === $slotId) {
            $existing[$translation['language_id']] = true;
        }
    }

    $missing = [];
    foreach ($languageIds as $languageId) {
        if (!isset($existing[$languageId])) {
            $missing[] = ['slotId' => $slotId, 'languageId' => $languageId];
        }
    }

    return $missing;
}

function guidesBatch1WriteReceipt(string $path, string $contents): void
{
    $temporary = $path . '.tmp';
    $bytes = file_put_contents($temporary, $contents, LOCK_EX);
    if ($bytes === false || $bytes === 0 || !rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException("receipt write failed: $path");
    }
}
