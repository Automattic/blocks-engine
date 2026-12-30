<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A paragraph or heading with its own author class, painted by a context rule
// (`.story-header .intro`). Class-list observations see only the class
// recipe, so the context colour needs the block's native colour support, or
// it stays in the stylesheet where no block control reaches it. A colour that
// changes with a breakpoint or a state stays with the stylesheet, but a minimum
// width every viewport meets (`.deck`) is no breakpoint, and an `!important`
// state colour (`.summary`) still applies over the block's own. A classed
// paragraph's contextual font is owned the same way, as a font preset.
$html = '<!doctype html><html><head><style>
body{color:#131310;background:#f8f4ea;font-family:Arial,sans-serif}
.story-header .intro{font-size:1.125rem;color:#534d42}
.story-header .kicker{color:#534d42}
@media(min-width:1px){.base .deck{color:#534d42}}
.responsive .lede{color:#534d42}
@media(max-width:600px){.responsive .lede{color:#ab2911}}
.stateful .note{color:#534d42}.stateful .note:hover{color:#ab2911}
.card .summary{color:#534d42}.card:hover .summary{color:#ab2911!important}
.serif-copy .byline{font-family:Georgia,serif}
</style></head><body><main>
<header class="story-header"><div><h3 class="kicker">Kicker copy</h3><p class="intro">Intro copy</p></div></header>
<div class="base"><p class="deck">Base copy</p></div>
<div class="responsive"><p class="lede">Responsive copy</p></div>
<div class="stateful"><p class="note">Stateful copy</p></div>
<div class="card"><p class="summary">Card copy</p></div>
<div class="serif-copy"><p class="byline">Byline copy</p></div>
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
$block = static function (string $type, string $text) use ($markup): array {
    $tag = 'paragraph' === $type ? 'p' : 'h[1-6]';
    if (!preg_match('/<!-- wp:' . $type . ' (\{[^<]*\}) --><' . $tag . '\b([^>]*)>' . $text . '<\//', $markup, $match)) throw new RuntimeException('Block stays native: ' . $text);
    return array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};
foreach (array(array('paragraph', 'Intro copy'), array('paragraph', 'Base copy'), array('paragraph', 'Card copy'), array('heading', 'Kicker copy')) as [$type, $text]) {
    [$attrs, $tag] = $block($type, $text);
    $color = $attrs['style']['color']['text'] ?? '';
    $value = $palette[$attrs['textColor'] ?? str_replace('var:preset|color|', '', $color)] ?? $color;
    if ('#534d42' !== strtolower((string) $value)) throw new RuntimeException('A classed ' . $type . ' painted by a context rule must own that colour natively: ' . $text);
    if (!str_contains($tag, 'has-text-color')) throw new RuntimeException('The saved ' . $type . ' must expose its native colour ownership: ' . $text);
}
foreach (array('Responsive copy', 'Stateful copy') as $text) {
    [$attrs, $tag] = $block('paragraph', $text);
    if (isset($attrs['textColor']) || isset($attrs['style']['color']['text']) || str_contains($tag, 'has-text-color')) throw new RuntimeException('A colour a breakpoint or state varies stays with the stylesheet: ' . $text);
}
[$attrs, $tag] = $block('paragraph', 'Byline copy');
if (!isset($attrs['fontFamily']) || !str_contains($tag, 'has-' . $attrs['fontFamily'] . '-font-family')) throw new RuntimeException('A classed paragraph must own its contextual font as a preset.');
echo "Classed text context colour ownership passed.\n";
