<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Many repeated subjects match the same authored rules while inheriting a
// device-specific property. Keep the subjects distinct to exercise the replay
// of each element, not a single cached element.
$css = '.note{font-size:var(--reading-size,23px)}.steady{font-size:23px}';
for ($i = 0; $i < 260; ++$i) {
    $css .= '.note{--token-' . $i . ':' . ($i % 20) . 'px}';
}
// The unmatched arm must not contribute its ID specificity to the cascade.
$css .= '.note,.unused#heading{color:#224466}.notes .note{color:#663322}';
$mobile = htmlspecialchars(json_encode(array('mobile' => '--reading-size:17px'), JSON_THROW_ON_ERROR), ENT_QUOTES);
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main class="notes" style="--reading-size:23px" '
    . CaptureEvidence::DEVICE_INLINE . '="' . $mobile . '">';
for ($i = 0; $i < 250; ++$i) {
    $html .= '<p class="note" id="note-' . $i . '">Sample ' . $i . '</p>';
}
$html .= '<p class="steady">Label</p></main></body></html>';

$transformer = new HtmlTransformer();
gc_collect_cycles();
$baseline = memory_get_usage();
memory_reset_peak_usage();
$result = $transformer->transform($html);
$peak = (memory_get_peak_usage() - $baseline) / 1048576;
$markup = $result->serializedBlocks;
if (250 !== substr_count($markup, '"blocksEngineDeviceDependentProperties":"font-size"')
    || ! str_contains($markup, '<p id="note-249" class="has-text-color note" style="color:#663322">Sample 249</p>')
    || ! str_contains($markup, '<!-- wp:paragraph {"className":"steady"} --><p class="steady">Label</p>')) {
    throw new RuntimeException('Device-dependent size, winning color, and unaffected label must retain their block markup.');
}
if ($peak > 120) {
    throw new RuntimeException(sprintf('Device replay retained too much memory for fully matching rules (%.1f MiB).', $peak));
}
echo sprintf("Device overlay working-set contract passed (%.1f MiB).\n", $peak);
