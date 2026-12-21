<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A classed paragraph whose class recipe reads a colour token each instance's
// context sets (`.case{--ink:…}` around `.label{color:var(--ink)}`) paints a
// different colour per instance. Class-list observations disagree, so the site
// plan cannot bind the class: each block owns its own static colour, or the
// paragraph's colour control shows nothing and a colour set on its group never
// explains the text that keeps the token's colour. A class colour that reads a
// root token keeps its class binding, and a token a breakpoint redefines stays
// with the stylesheet.
$html = '<!doctype html><html><head><style>
:root{--muted:#6b6478}
body{color:#f0e9fa;background:#0f0a1c;font-family:Arial,sans-serif}
.label{font-size:13px;text-transform:uppercase;color:var(--ink)}
.note{color:var(--muted)}
.tide .wave{color:var(--sea)}
@media(max-width:600px){.tide{--sea:#123456}}
</style></head><body><main>
<article class="case" style="--ink:#4b3a97"><p class="label">First label</p><p>First body copy.</p></article>
<article class="case" style="--ink:#0a1045"><p class="label">Second label</p><p>Second body copy.</p></article>
<section><p class="note">Root token note</p></section>
<section class="tide" style="--sea:#2a6f97"><p class="wave">Responsive token copy</p></section>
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
$paragraph = static function (string $text) use ($markup): array {
    if (!preg_match('/<!-- wp:paragraph (\{[^<]*\}) --><p\b([^>]*)>' . preg_quote($text, '/') . '<\//', $markup, $match)) throw new RuntimeException('Paragraph stays native: ' . $text . "\n" . $markup);
    return array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};
foreach (array('First label' => '#4b3a97', 'Second label' => '#0a1045') as $text => $expected) {
    [$attrs, $tag] = $paragraph($text);
    $value = $palette[$attrs['textColor'] ?? ''] ?? $attrs['style']['color']['text'] ?? '';
    if ($expected !== strtolower((string) $value)) throw new RuntimeException('A paragraph painted by its context\'s colour token must own that colour natively: ' . $text . ' got ' . json_encode($attrs));
    if (!str_contains($tag, 'has-text-color')) throw new RuntimeException('The saved paragraph must expose its native colour ownership: ' . $text);
}
[$attrs, $tag] = $paragraph('Responsive token copy');
if (isset($attrs['textColor']) || isset($attrs['style']['color']['text']) || str_contains($tag, 'has-text-color')) throw new RuntimeException('A token a breakpoint redefines stays with the stylesheet.');
[$attrs] = $paragraph('Root token note');
if (isset($attrs['style']['color']['text'])) throw new RuntimeException('A class colour reading a root token keeps its class binding: ' . json_encode($attrs));
echo "Classed text instance custom property colour passed.\n";
