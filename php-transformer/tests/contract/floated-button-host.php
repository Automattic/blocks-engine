<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Issue #8560, with paint to make the wrapper a button surface.
$html = <<<'HTML'
<style>
.flat-button{display:inline-block;margin-top:-8px;padding:8px;background:#ddd}
.PopularPosts .jump-link{float:right;margin-top:16px;margin-bottom:4px}
</style>
<div class="PopularPosts"><article class="post">
  <h3>Title</h3><p>Snippet</p>
  <div class="jump-link flat-button"><a href="/p">Read more</a></div>
</article></div>
HTML;

$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = $result['serialized_blocks'];
$css = implode("\n", array_column($result['assets'], 'content'));
if (1 !== preg_match('~<!-- wp:buttons\b.*?--><div class="(wp-block-buttons[^"]*)" style="([^"]*)">\s*<!-- wp:button\b.*?href="/p">Read more</a>.*?<!-- /wp:button -->~s', $markup, $match)) {
    throw new RuntimeException('The source link must remain a native button inside a Buttons block.');
}
if (!str_contains($match[2], 'margin-top:16px') || !str_contains($match[2], 'margin-bottom:4px')) {
    throw new RuntimeException('The box carrying the button must keep the source vertical margins.');
}
$classes = explode(' ', $match[1]);
preg_match_all('/(?:^|})\s*((?:\.[\w-]+)+)\{float:right\}/', $css, $rules);
foreach ($rules[1] as $selector) {
    if (array() === array_diff(explode('.', ltrim($selector, '.')), $classes)) {
        return;
    }
}
throw new RuntimeException('The emitted CSS must float the rendered Buttons box to the right.');
