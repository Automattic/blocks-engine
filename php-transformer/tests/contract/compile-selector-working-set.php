<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The ancestor names all occur in the document, so these rules survive
// source pruning. The samples share a rightmost subject but have different
// IDs, producing wide candidate lists during conversion.
$css = '';
$body = '';
for ($i = 0; $i < 420; ++$i) {
    $css .= '.catalog .variant-' . $i . ' .sample{padding:' . ($i % 19 + 1) . 'px;color:#234567}';
    $body .= '<p class="variant-' . $i . '">Other</p>';
}
$css .= '.catalog .sample{color:#345678}';
for ($i = 0; $i < 480; ++$i) {
    $body .= '<section id="entry-' . $i . '"><p id="text-' . $i . '" class="sample">Sample ' . $i . '</p></section>';
}
$html = '<style>' . $css . '</style><main class="catalog">' . $body . '</main>';

gc_collect_cycles();
$before = memory_get_usage();
memory_reset_peak_usage();
$result = (new HtmlTransformer())->transform($html)->toArray();
$peak = memory_get_peak_usage() - $before;

if (!str_contains($result['serialized_blocks'], 'Sample 479') || !str_contains($result['serialized_blocks'], '#345678')
    || ($result['metrics']['style_rule_candidate_cache_peak_rule_references'] ?? 0) < 200000) {
    throw new RuntimeException('Expected the rendered samples, winning color, and wide conversion candidate lists.');
}
if ($peak > 151 * 1024 * 1024) {
    throw new RuntimeException(sprintf('Compile retained too much memory across conversion and validation (%.1f MiB).', $peak / 1048576));
}
echo sprintf("Compile selector working-set contract passed (%.1f MiB).\n", $peak / 1048576);
