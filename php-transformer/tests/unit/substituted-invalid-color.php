<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;

// `rgba(var(--ink),.75)` is only a colour when --ink holds bare channels. When
// it holds a whole colour the substituted `rgba(rgb(33,33,33),.75)` is invalid
// at computed-value time: the source renders the inherited colour. The block
// must not own that text as a colour nobody paints and no control can show.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$html = '<!doctype html><html><head><style>
body{color:#222;background:#fff;font-family:Arial,sans-serif}
.panel{--ink:rgb(33,33,33);--ink-channels:33,33,33;--hex:#212121}
.card .broken{color:rgba(var(--ink),.75)}
.card .broken-hex{color:rgba(var(--hex),.75)}
.card .valid{color:rgba(var(--ink-channels),.75)}
.card .boxed{background-color:rgba(var(--ink),.5);border:2px solid rgba(var(--ink),.5)}
</style></head><body><main><section class="panel"><h2>Title</h2><div class="card">
<p class="broken">Broken note</p><p class="broken-hex">Broken hex note</p><p class="valid">Valid note</p><p class="boxed">Boxed note</p>
<p style="color:rgba(var(--ink),.75)">Inline note</p>
</div></section></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$assert(1 !== preg_match('/rgba\((?:rgb\(|#)/', $markup), 'No block carries a colour nested in a colour function: ' . $markup);
foreach (array('Broken note', 'Broken hex note') as $text) {
    $assert(1 === preg_match('/<p\b([^>]*)>' . $text . '<\/p>/', $markup, $match), $text . ' stays a native paragraph.');
    $assert(!str_contains($match[1], 'has-text-color'), $text . ' does not claim a colour of its own: ' . $match[1]);
}
$assert(1 === preg_match('/<p\b([^>]*)>Valid note<\/p>/', $markup, $match) && str_contains($match[1], 'has-text-color'), 'Substituted channels stay a native colour: ' . $markup);

// The gate itself: everything CSS accepts inside a colour function survives.
$mapper = new StyleAttributeMapper();
$mapped = static fn(string $value): string => (string) ($mapper->map(array('color' => $value))['style']['color']['text'] ?? '');
foreach (array('rgba(rgb(1,2,3),.5)', 'rgb(#123456)', 'hsla(hsl(1,2%,3%),.5)', 'rgb( color-mix(in srgb, red 50%, blue) / 50%)', 'rgba(RGBA(1,2,3,1), .5)') as $value) {
    $assert('' === $mapped($value), 'Not a colour: ' . $value);
}
foreach (array('rgba(1,2,3,.5)', 'rgb(calc(1 + 2) max(3, 4) 5 / 50%)', 'rgba(var(--channels),.5)', 'rgba(var(--channels, 1,2,3),.5)', 'rgb(from #123456 r g b / 50%)', 'rgb(FROM rgb(1 2 3) r g b)', 'color-mix(in srgb, rgb(1,2,3) 50%, transparent)', 'oklch(0.5 0.1 none)') as $value) {
    $assert($value === $mapped($value), 'Still a colour: ' . $value . ' became ' . $mapped($value));
}
echo "Substituted invalid colour passed.\n";
