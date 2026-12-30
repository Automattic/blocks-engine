<?php
declare(strict_types=1);

// Text or background a block paints in a near shade the palette omits
// (#151515 beside `contrast` #111111, an inline off-white #fdfbf2 panel
// beside a white `base`) is owned by the block's native colour support: it
// names a derived token whose value restates the shade from its
// representative preset. Without it the text stays painted by imported CSS
// that neither the block's colour support nor Global Styles reaches (#7228),
// and an inline panel background stays a literal that ignores a palette
// edit. So does a card block that repeats its author class's background in
// its own style: that declaration masks the class rule's derivation. A
// background only an author class paints keeps its stylesheet derivation.
// The palette gains no independent colour, and the default render stays exact.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$copy = str_repeat('Body copy in the main text colour. ', 12);
$html = '<!doctype html><html><head><style>
body{margin:0;background:#fff;color:#111;font-family:sans-serif}
.note{color:#151515;font-style:italic}
.footer p{color:#151515}
.band{background:#151515;color:#fff;padding:24px}
:root{--surface:#fdfbf2}
.bg-surface{background-color:var(--surface)}
.p-6{padding:24px}
</style></head><body><main>
<p>' . $copy . '</p><p>' . $copy . '</p>
<p class="note">Class-painted note.</p>
<div class="footer"><p>Context-painted footer.</p></div>
<div class="band"><p>Band copy.</p></div>
<div class="panel" style="margin:0 auto;width:640px;background-color:#fdfbf2"><h2>Awards</h2><p>Panel copy.</p></div>
<div class="card bg-surface p-6"><h3>Card</h3><p>Card copy.</p></div>
</main><footer><p>' . $copy . '</p></footer></body></html>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $palette = array_column(json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['settings']['color']['palette'] ?? array(), 'color', 'slug');
}
$shade = 'contrast-shade-bfbfbf';
$derivation = 'rgb(from var(--wp--preset--color--contrast) calc(r + 4) calc(g + 4) calc(b + 4))';
$assert('#111111' === ($palette['contrast'] ?? null), 'The fixture paints contrast #111111 (' . json_encode($palette) . ').');
$assert($derivation === ($palette[$shade] ?? null), 'The near shade enters the palette only as a derivation of its representative (' . json_encode($palette) . ').');
$panelShade = 'base-shade-pnplpc';
$assert('rgb(from var(--wp--preset--color--base) calc(r - 2) calc(g - 4) calc(b - 13))' === ($palette[$panelShade] ?? null), 'The off-white panel enters the palette only as a derivation of base (' . json_encode($palette) . ').');
$assert(array() === array_diff(array_keys($palette), array('base', 'contrast', $shade, $panelShade)), 'The palette gains no independent colour (' . json_encode($palette) . ').');

$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
foreach (array('Class-painted note.', 'Context-painted footer.') as $text) {
    $assert(1 === preg_match('/<!-- wp:paragraph (\{(?:(?!-->).)*\}) --><p([^>]*)>' . preg_quote($text, '/') . '<\/p>/', $markup, $match), $text . ' stays a native paragraph.');
    $attributes = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $assert($shade === ($attributes['textColor'] ?? null) && !isset($attributes['style']['color']['text']), $text . ' names the derived near-shade token, not a literal (' . $match[1] . ').');
    $assert(str_contains($match[2], 'has-text-color') && str_contains($match[2], 'has-' . $shade . '-color') && !str_contains($match[2], 'color:'), $text . ' is owned by its preset class (' . $match[2] . ').');
}
// A class-painted background shade keeps its stylesheet derivation.
$assert(!str_contains($markup, 'shade-bfbfbf-background-color'), 'A class-painted near-shade background does not bind to the text token.');
// An inline background shade has no stylesheet rule to derive it: it names
// the derived token instead of keeping a literal.
$assert(1 === preg_match('/<!-- wp:group (\{(?:(?!-->).)*"className":"panel[ "](?:(?!-->).)*\}) --><div([^>]*)>/', $markup, $match), 'The panel stays a native group.');
$attributes = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$assert($panelShade === ($attributes['backgroundColor'] ?? null) && !isset($attributes['style']['color']['background']), 'The panel background names the derived near-shade token, not a literal (' . $match[1] . ').');
$assert(str_contains($match[2], 'has-' . $panelShade . '-background-color') && !str_contains($match[2], 'background-color:'), 'The panel background is owned by its preset class (' . $match[2] . ').');
// The card block carries its class's background itself, which would mask
// the class rule's derivation: it names the same derived token.
$assert(1 === preg_match('/<!-- wp:group (\{"className":"card bg-surface p-6"(?:(?!-->).)*\}) --><div([^>]*)>/', $markup, $match), 'The card stays a native group.');
$attributes = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$assert($panelShade === ($attributes['backgroundColor'] ?? null) && !isset($attributes['style']['color']['background']), 'The card background names the derived near-shade token, not a literal (' . $match[1] . ').');
$assert(!str_contains($markup, '#fdfbf2'), 'No block keeps the off-white literal.');
$assert(!str_contains($markup, 'rgb(from'), 'No block markup carries a relative colour.');

echo "Near shade block colour ownership passed.\n";
