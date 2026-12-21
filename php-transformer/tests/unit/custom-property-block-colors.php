<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Block colour attributes resolve source custom properties in the element's
// cascade when the `var()` sits inside functional notation (the
// `rgb(var(--channels))` channel-triple idiom, nested fallback chains), as they
// already do for a bare `var()`. The concrete colour can then bind a palette
// preset. A reference that does not resolve is not written as a block colour.
$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/custom-property-block-colors.html');
$result = (new HtmlTransformer())->transform($html)->toArray();
$styles = array();
$walk = static function (array $blocks) use (&$walk, &$styles): void {
    foreach ($blocks as $block) {
        $styles[] = array('block' => $block['blockName'], 'style' => $block['attrs']['style'] ?? array());
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($result['blocks']);

$failures = array();
$find = static fn (callable $match): array => array_values(array_filter($styles, $match))[0]['style'] ?? array();
$panel = $find(static fn (array $entry): bool => '16px' === ($entry['style']['typography']['fontSize'] ?? null));
if ('rgba(19,30,48)' !== ($panel['color']['text'] ?? null)) {
    $failures[] = 'channel-triple text colour resolves on its declaring scope: ' . json_encode($panel);
}
$link = $find(static fn (array $entry): bool => 'underline' === ($entry['style']['typography']['textDecoration'] ?? null));
if ('rgb(19,30,48)' !== ($link['color']['text'] ?? null)) {
    $failures[] = 'nested fallback chains resolve to the declared ancestor value: ' . json_encode($link);
}
$note = $find(static fn (array $entry): bool => '1.5' === ($entry['style']['typography']['lineHeight'] ?? null));
if (isset($note['color'])) {
    $failures[] = 'an unresolvable reference stays with author CSS: ' . json_encode($note);
}
foreach ($styles as $entry) {
    if (str_contains(json_encode($entry['style']['color'] ?? array()), 'var(')) {
        $failures[] = 'no block colour carries a source var(): ' . json_encode($entry);
    }
}

// The resolved colour binds the palette preset, so the page restyles.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$metrics = $plan['theme']['design_system']['metrics'] ?? array();
if (0 !== ($metrics['literal_value_count'] ?? null) || 1.0 !== (float) ($metrics['preset_share'] ?? 0)) {
    $failures[] = 'resolved values bind presets: ' . json_encode(array_intersect_key($metrics, array_flip(array('preset_share', 'preset_value_count', 'literal_value_count', 'refused_value_count'))));
}

if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "PASS: custom property block colours resolve or stay with author CSS\n";
