<?php
declare(strict_types=1);

/**
 * A published device document carries its device gate into the output
 * wrapper (`data-be-d`), so a gated rule keeps selecting its subjects live.
 * The gate alone is then no ancestor state: subjects get no per-rule
 * attribute marker, and the projected rule keeps the gate and the authored
 * classes. A bare device root, which does not survive lowering, keeps the
 * marker (device-scoped-inline-run.php).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$body = '<main><nav class="nav" style="display:flex"><div class="crumbs"><a href="/" class="crumb">Home</a><span class="sep"> / </span><a class="crumb" aria-disabled="true">Product</a></div></nav></main>';
$gate = ':where([data-blocks-engine-capture-device-document="desktop"]) ';
$document = static fn (string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">' . $body . '</div>';
$html = '<!doctype html><html><head><style data-blocks-engine-capture-device-style="desktop">'
    . $gate . '.nav .crumb,' . $gate . '.nav .sep{color:rgba(var(--c));font:var(--f)}'
    . ':where([data-blocks-engine-capture-device-document="desktop"],[data-blocks-engine-capture-device-document="mobile"]) .nav{gap:7px}</style></head><body>'
    . $document('desktop') . $document('mobile') . '</body></html>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = (string) ($plan['pages'][0]['canonical_block_markup'] ?? '');
$css = '';
foreach ($plan['writes'] as $write) {
    if (str_ends_with((string) $write['target_path'], '.css')) $css .= (string) ($write['payload']['data'] ?? '');
}

$rendered = DeviceGateRender::markup($markup);
$assert(1 === substr_count($rendered, 'data-be-d="desktop"') && 1 === substr_count($rendered, 'data-be-d="mobile"'), 'Both device documents keep their gate. Got: ' . $markup);
$assert(2 === preg_match_all('/<p class="sep blocks-engine-synthetic-paragraph"> \/ <\/p>/', $markup), 'Separators carry no gate-only attribute marker. Got: ' . $markup);
$assert(! str_contains($markup, 'blocks-engine-attribute-'), 'No subject carries a gate-only attribute marker. Got: ' . $markup);
$assert(1 === preg_match('/:where\(\[data-be-d="desktop"\]\) \.nav [^{]*\.sep[^{]*\{color:rgba\(var\(--c\)\)/', $css), 'The projected rule keeps the live gate and the authored classes. Got: ' . $css);
// A gate that lists several documents takes the short attribute for each of
// them: the long name for every device after the first weighed more than the
// rules it scoped (Automattic/blocks-engine#8416, theme_css_weight).
$assert(1 === preg_match('/:where\(\[data-be-d="desktop"\],\s*\[data-be-d="mobile"\]\) [^{}]*\{gap:7px/', $css), 'Every listed document is gated by its short attribute. Got: ' . $css);

echo "published device document gate markers: ok\n";
