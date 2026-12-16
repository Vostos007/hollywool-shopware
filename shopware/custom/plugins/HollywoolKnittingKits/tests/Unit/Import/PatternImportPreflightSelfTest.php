<?php declare(strict_types=1);

use Hollywool\KnittingKits\Import\PatternImportPreflight;

require __DIR__ . '/../../../src/Import/PatternImportPreflight.php';

$checkCount = 0;

function expect(mixed $actual, mixed $expected): void
{
    ++$GLOBALS['checkCount'];
    if ($actual !== $expected) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fixture(string $data)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $data);
    rewind($stream);
    return $stream;
}

function rejected(PatternImportPreflight $gate, mixed $stream, string $reason): void
{
    try {
        inspectFixture($gate, $stream);
    } catch (DomainException $e) {
        expect($e->getMessage(), $reason);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $reason);
}

$gate = new PatternImportPreflight(32);
$nativePrivate = ['kind' => 'pattern', 'type' => 'digital', 'parent' => true];
$nativePublic = ['id' => 'download-pub', 'mime' => 'application/pdf', 'private' => false];
$nativePdf = ['id' => 'download-en', 'mime' => 'application/pdf', 'private' => true];
$nativeRu = ['id' => 'download-ru', 'mime' => 'application/pdf', 'private' => true];

expect($gate->select(['kind' => 'ordinary', 'type' => 'digital', 'parent' => true], [$nativePdf], 'download-en'), 'not_a_pattern_parent');
expect($gate->select(['kind' => 'kit', 'type' => 'physical', 'parent' => true], [$nativePdf], 'download-en'), 'not_a_pattern_parent');
expect($gate->select(['kind' => 'pattern', 'type' => 'digital', 'parent' => false], [$nativePdf], 'download-en'), 'not_a_pattern_parent');
expect($gate->select(['kind' => 'pattern', 'type' => 'physical', 'parent' => true], [$nativePdf], 'download-en'), 'not_a_pattern_parent');
expect($gate->select($nativePrivate, [$nativePdf, $nativeRu], null), 'selection_required');
expect($gate->select($nativePrivate, [$nativePdf, $nativeRu], 'unknown'), 'download_not_bound');
expect($gate->select($nativePrivate, [$nativePdf, $nativePdf], 'download-en'), 'download_not_bound');
expect($gate->select($nativePrivate, [$nativePublic], 'download-pub'), 'not_private_pdf');
expect($gate->select($nativePrivate, [['id' => 'download-en', 'mime' => 'application/zip', 'private' => true]], 'download-en'), 'not_private_pdf');
expect($gate->select($nativePrivate, [$nativePdf, $nativeRu], 'download-ru'), 'ready');

function inspectFixture(PatternImportPreflight $gate, mixed $stream): array
{
    $result = $gate->inspect(
        ['kind' => 'pattern', 'type' => 'digital', 'parent' => true],
        [['id' => 'selected', 'mime' => 'application/pdf', 'private' => true]],
        'selected',
        static function (string $id) use ($stream) {
            expect($id, 'selected');
            return $stream;
        }
    );
    return $result;
}

$mustNotOpen = static fn () => throw new RuntimeException('Unapproved read');
expect($gate->inspect($nativePrivate, [$nativePublic], 'download-pub', $mustNotOpen), ['status' => 'not_private_pdf']);
expect($gate->inspect($nativePrivate, [$nativePdf], 'missing', $mustNotOpen), ['status' => 'download_not_bound']);

$bytes = "%PDF-1.7\nsynthetic";
$stream = fixture($bytes);
expect(inspectFixture($gate, $stream), ['status' => 'fingerprinted', 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
expect(is_resource($stream), false);
$mutated = fixture("%PDF-1.7\nchanged");
expect(inspectFixture($gate, $mutated)['sha256'] === hash('sha256', $bytes), false);
expect(is_resource($mutated), false);
foreach ([
    ['unrelated-content', 'invalid_pdf_header'],
    ['%PDF-9.9 seen in name only', 'invalid_pdf_header'],
    ["%PDF-1.7<script>", 'invalid_pdf_header'],
    ["%PDF-2.0\n" . str_repeat('a', 23), null],
    ["%PDF-2.0\n" . str_repeat('a', 24), 'pdf_size_limit'],
    ['', 'invalid_pdf_header'],
] as [$content, $reason]) {
    $stream = fixture($content);
    if ($reason === null) {
        expect(inspectFixture($gate, $stream)['size'], 32);
    } else {
        rejected($gate, $stream, $reason);
    }
    expect(is_resource($stream), false);
}
rejected($gate, null, 'invalid_stream');
rejected($gate, $stream, 'invalid_stream');

$large = "%PDF-1.7\n" . str_repeat('a', 150000);
expect(inspectFixture(new PatternImportPreflight(), fixture($large))['sha256'], hash('sha256', $large));
echo "PatternImportPreflight: {$checkCount} assertions passed (incl. stream closure)\n";
