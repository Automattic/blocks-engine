<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A flex item that is an inline element (`<span>`) beside a control becomes a
// synthetic paragraph holding that span verbatim. A format tag a descendant
// rule paints inside it (`.line b`) must own that colour with the inline
// colour mark paragraph RichText uses; otherwise the class rule outranks the
// colour control of the block around it, and an owner recolouring that block
// sees the glyph keep its stylesheet colour. A run no rule paints, or one a
// breakpoint varies, keeps no mark.
$html = '<!doctype html><html><head><style>
body{margin:0;color:#131310}
.line{display:flex;justify-content:space-between;gap:20px;font-size:10px}
.line b{color:#d98282;font-size:17px;margin-left:8px}
.line i{font-style:normal}
.adaptive em{color:#534d42}@media(max-width:600px){.adaptive em{color:#ab2911}}
</style></head><body><main><section><h1>Town</h1><p>Intro text.</p></section>
<div class="line"><span>Studio name</span><button type="button">Play</button><span>A way of making town <b>Arrow</b></span></div>
<div class="line"><span>Second name</span><button type="button">Go</button><span>Unpainted <i>Plain run</i></span></div>
<div class="line adaptive"><span>Third name</span><button type="button">Join</button><span>Varied <em>Varied run</em></span></div>
</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
}
$markColor = static function (string $mark) use ($palette): string {
    if (preg_match('/style="[^"]*(?<![-\w])color:\s*([^;"]+)/', $mark, $match)) return strtolower(trim($match[1]));
    preg_match_all('/\bhas-([a-z0-9-]+)-color\b/', $mark, $matches);
    foreach ($matches[1] as $slug) if (isset($palette[$slug])) return strtolower($palette[$slug]);
    return '';
};
if (!preg_match('#<b>(<mark\b[^>]*>)Arrow</mark></b>#', $markup, $match)) throw new RuntimeException("A rule-painted run in a blockified flex item must own its colour with an inline colour mark.\n" . $markup);
if ('#d98282' !== $markColor($match[1])) throw new RuntimeException('The colour mark must keep the source colour.');
if (!str_contains($match[1], 'role="none"')) throw new RuntimeException('The colour mark must not announce itself as highlighted text.');
if (!str_contains($markup, '<i>Plain run</i>')) throw new RuntimeException('A run no rule paints keeps no colour mark.');
if (!str_contains($markup, '<em>Varied run</em>')) throw new RuntimeException('A run whose colour a breakpoint varies keeps it in the stylesheet.');
// Keeping a list item's source binding must not lose the blockification
// marker. In normal flow the same element stays inline instead.
foreach (array('grid' => true, 'block' => false) as $display => $blockified) {
    $list = '<style>.entry{display:' . $display . '}.entry time{font:700 2rem/1 serif;color:purple;white-space:nowrap}</style>'
        . '<ol><li class="entry"><time datetime="2030-09-01">Opening day</time><div><h2>Exhibit</h2><p>Guided visit.</p></div></li></ol>';
    $transformed = (new ArtifactCompiler())->compile(array('files' => array('index.html' => $list)))->toArray();
    $markup = $transformed['serialized_blocks'];
    $hasMarker = 1 === preg_match('/<p\b[^>]*blocks-engine-synthetic-blockified-item[^>]*><time\b/', $markup);
    if ($blockified !== $hasMarker) throw new RuntimeException('A retained inline item must get the blockification marker only when its parent blockifies it.');
}

echo "Blockified item tests passed.\n";
