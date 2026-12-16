<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// One author class paints a layered gradient on many buttons. Each button
// carries it as a block gradient, so the theme declares it once as a gradient
// preset and every block references the preset instead of repeating the
// literal; the reference renders the same gradient in the same cascade slot.
$gradient = 'linear-gradient(145deg,rgba(255,255,255,.22),transparent 34%,rgba(0,0,45,.22)), repeating-linear-gradient(90deg,transparent 0 42px,rgba(0,0,65,.18) 42px 44px), linear-gradient(155deg,#343bd0 0%,#030ba6 52%,#02076f 100%)';
$tiles = str_repeat('<button class="tile" type="button">Tile</button>', 6);
$html = '<!doctype html><html><head><style>
body{color:#1d1d1f;background:#f4efe6;font-family:Arial,sans-serif}
.wall{display:flex;gap:5px}
.tile{flex:1;border:0;border-radius:2px;color:#fff;cursor:pointer;background:' . $gradient . '}
.tile:hover{filter:brightness(1.16)}
</style></head><body><main><h1>Wall</h1><div class="wall">' . $tiles . '</div></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$theme = null;
foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = json_decode((string) $write['payload']['data'], true);
$presets = array_column($theme['settings']['color']['gradients'] ?? array(), 'gradient', 'slug');
$slug = array_search($gradient, $presets, true);
preg_match_all('/<!-- wp:button (\{.*?\}) -->(.*?)<!-- \/wp:button -->/s', $markup, $buttons, PREG_SET_ORDER);
$failed = array();
if (!is_string($slug)) $failed[] = 'the repeated gradient is one theme.json gradient preset';
if (6 !== count($buttons)) $failed[] = 'every tile is a native button';
foreach ($buttons as [, $json, $html]) {
    $attributes = json_decode($json, true);
    if (('var:preset|gradient|' . $slug) !== ($attributes['style']['color']['gradient'] ?? null)) $failed[] = 'the button gradient references the preset';
    if (!str_contains($html, 'background:var(--wp--preset--gradient--' . $slug . ')')) $failed[] = 'the saved link paints the preset variable';
    if (str_contains($html, 'repeating-linear-gradient')) $failed[] = 'the saved link no longer repeats the literal';
}
if (array() !== $failed) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', array_unique($failed)) . PHP_EOL . json_encode(array('gradients' => $presets, 'button' => $buttons[0][0] ?? null)) . PHP_EOL);
    exit(1);
}
echo "Repeated gradient preset binding passed.\n";
