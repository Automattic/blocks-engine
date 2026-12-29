<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Component rules restate the root typeface through a `font` shorthand
// (`.lead{font:900 clamp(...) Georgia,serif}`) only to set size, weight and
// line height. Their elements inherit that typeface from body anyway, so the
// family yields to Global Styles exactly as a restating `font-family`
// longhand does: the shorthand expands into its longhands and drops the
// family, and a Global Styles typography change reaches the lead paragraph,
// the heading and the buttons. Size, weight and line height keep rendering
// as authored.
//
// Nothing else on the page can put another typeface between those elements
// and body: `.badge` names the same typeface with other fallbacks, and the
// `font: inherit` on an inline format inside the lead passes its parent's
// font on, so neither blocks the yield nor keeps the family on headings.
// Global Styles' button element inherits the root font, so core's button
// elements yield too; only other `<button>` elements keep the family.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('root-font-shorthand-yields-family: ' . $message);
};
$css = 'body{margin:0;font-family:Georgia,serif;color:#222}'
    . '.lead{font:900 clamp(12px,1.4vw,18px) Georgia,serif;letter-spacing:.1em}'
    . '.lead .accent{position:relative;font:inherit;color:#a60808}'
    . '.title{font:900 clamp(2rem,6vw,5rem)/.82 Georgia,serif}'
    . '.badge{padding:4px 8px;font:800 10px Georgia;letter-spacing:.2em}'
    . '.actions{display:flex;gap:12px}'
    . '.cta{display:inline-block;border:0;padding:16px 24px;font:900 clamp(17px,1.7vw,23px)/1.08 Georgia,serif;color:#fff;cursor:pointer}'
    . '.red{background:#a60808}.blue{background:#030ba6}'
    . '@media(min-width:800px){.lead{font:900 21px/1.7 Georgia,serif}}';
$body = '<main><section><h2 class="title">Make room</h2><p class="lead">A short <span class="accent">lead</span> line.</p><p>Body text.</p>'
    . '<div class="badge"><p>Badge copy</p></div>'
    . '<div class="actions"><button class="cta red" type="button">One</button><button class="cta blue" type="button">Two</button></div></section></main>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body>' . $body . '</body></html>'),
))->toArray();
$theme = null;
$stylesheet = '';
foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
    $data = $write['payload']['data'] ?? null;
    if (!is_string($data)) continue;
    if ('theme.json' === $write['target_path']) $theme = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    elseif (str_ends_with($write['target_path'], '.css')) $stylesheet .= $data . "\n";
}
$assert('var:preset|font-family|body' === ($theme['styles']['typography']['fontFamily'] ?? null), 'Global Styles owns the root typeface: ' . json_encode($theme['styles']['typography'] ?? null));
$assert('inherit' === ($theme['styles']['elements']['button']['typography']['fontFamily'] ?? null), 'the button element inherits the root typeface: ' . json_encode($theme['styles']['elements']['button'] ?? null));

foreach (array(
    '\.lead' => array('clamp(12px,1.4vw,18px)', 'normal'),
    '\.title' => array('clamp(2rem,6vw,5rem)', '.82'),
    '[^{}]*>:where\(\.wp-block-button__link\)(?::not\([^()]*\))*' => array('clamp(17px,1.7vw,23px)', '1.08'),
) as $selector => [$size, $lineHeight]) {
    $assert(1 === preg_match('/(?:^|[}\n])' . $selector . '\{([^{}]*font[^{}]*)\}/', $stylesheet, $match), 'rule ' . $selector . ' sets a font: ' . $stylesheet);
    $declarations = $match[1];
    $assert(!str_contains($declarations, 'font-family') && 1 !== preg_match('/(?:^|;)font:/', $declarations), $selector . ' yields the root family to Global Styles: ' . $declarations);
    $assert(str_contains($declarations, 'font-weight:900') && str_contains($declarations, 'font-size:' . $size) && str_contains($declarations, 'line-height:' . $lineHeight), $selector . ' keeps its authored weight, size and line height: ' . $declarations);
}
// Set again at a breakpoint, the shorthand yields there too: the class would
// otherwise keep the family over a Global Styles edit on wide screens (#10339).
$assert(1 === preg_match('/@media\s*\(min-width:800px\)\s*\{\s*\.lead\{([^{}]*)\}/', $stylesheet, $match), 'the breakpoint rule stays: ' . $stylesheet);
$assert(!str_contains($match[1], 'Georgia') && !str_contains($match[1], 'font-family') && str_contains($match[1], '21px') && str_contains($match[1], 'line-height:1.7'), 'the breakpoint rule yields only the family: ' . $match[1]);
// The family stays only on elements that would render another font
// without it, never on headings (their element font is the root font) or
// on core's buttons.
preg_match_all('/(?:^|[}\n])(\.lead|\.title|[^{}]*>:where\(\.wp-block-button__link\))[^{}]*:where\(([^{}]*?)\)(?::not\([^()]*\))*\{font-family:/', $stylesheet, $keepers, PREG_SET_ORDER);
foreach ($keepers as [, $selector, $targets]) {
    $assert(1 !== preg_match('/(?:^|,)h[1-6](?:,|$)/', $targets), $selector . ' keeps no family on headings: ' . $targets);
    $assert(1 !== preg_match('/(?:^|,)button(?:,|$)/', $targets), $selector . ' keeps no family on core buttons: ' . $targets);
}
echo "root font shorthand yields family ok\n";
