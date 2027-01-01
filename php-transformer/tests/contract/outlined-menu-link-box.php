<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An outlined link among plain menu links replaces their padding with its own.
// On the menu item Core adds, its box would hold both.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
    '<!doctype html><html><head><style>nav{display:flex;align-items:center;gap:2rem}.top nav a{text-decoration:none;padding:.6rem 0}.top nav .join{border:2px solid #17283f;padding:.5rem 1rem}.top nav .line{border:0;padding:.25rem 1rem}</style></head><body><header class="top"><nav aria-label="Main"><a href="#a">Work</a><a class="line" href="#b">Round</a><a class="join" href="#c">Join</a></nav></header><main><h1>Hello</h1><p id="a">A</p><p id="b">B</p><p id="c">C</p></main></body></html>',
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$text = json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$item = static function (string $label) use ($text): array {
    if (1 !== preg_match('/<!-- wp:navigation-link ((?:(?! \/-->).)*\\\\"label\\\\":\\\\"' . $label . '\\\\"(?:(?! \/-->).)*) \/-->/', $text, $link)) throw new RuntimeException("No menu link $label: $text");

    return json_decode(stripslashes($link[1]), true, 512, JSON_THROW_ON_ERROR);
};
$join = $item('Join');
if ('join' !== ($join['metadata']['blocksEngineNavigationAnchor']['className'] ?? null) || in_array('join', explode(' ', $join['className'] ?? ''), true)) {
    throw new RuntimeException('The outlined link must keep its class, and its item must not: ' . json_encode($join));
}
$marker = preg_quote(explode(' ', $join['className'])[0], '/');
if (1 !== preg_match('/\.' . $marker . ' \.wp-block-navigation-item__content[^{}]*\{[^{}]*padding:\s*\.5rem 1rem/', $text)) throw new RuntimeException('The padding must be on the link: ' . $text);
if (isset($item('Round')['metadata']['blocksEngineNavigationAnchor'])) throw new RuntimeException('A link without a box of its own stays as it was.');
echo "outlined menu link box: passed\n";
