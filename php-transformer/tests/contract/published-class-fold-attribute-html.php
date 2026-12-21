<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

// Publishing folds engine hooks that exactly the same elements carry into one
// name. A navigation link keeps its rich label as HTML inside a block
// attribute, so the elements in that HTML are carriers too. Here the centred,
// relatively positioned paragraph image carries its semantic marker, the semantic role class and
// the inline-figure class together, but the background-painting thumbnail in
// the link label carries the role class without the inline-figure class.
// Folding them would give the thumbnail the inline figure's
// `display:contents` and erase its painted 110x110 box. The image is
// positioned because a static paragraph image keeps the paragraph box
// (`blocks-engine-paragraph-line-box-image`) instead of the inline figure.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$css = '.recent{list-style:none;margin:0;padding:0}.thumb{float:left;width:110px;height:110px;margin-right:16px;background-image:url(thumb.png);background-size:cover}.title{margin:0}'
    . '.lead{color:#333}.lead img{position:relative;top:2px;border:1px solid #000}';
$html = '<!doctype html><html><head><title>Post</title><link rel="stylesheet" href="site.css"></head><body><main>'
    . '<p class="lead" style="text-align:center"><img src="avatar.png" alt="A"></p>'
    . '<aside><nav><ul class="recent"><li><a href="post.html"><div><div role="img" class="thumb"></div></div><p class="title">Post title</p><p class="date">9 Feb 2025</p></a></li></ul></nav></aside>'
    . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'class_namespace' => 'acme',
    'files' => array('site.css' => $css, 'index.html' => $html, 'post.html' => $html, 'thumb.png' => $png, 'avatar.png' => $png),
))->toWordPressSitePlanView()['wordpress_site_plan'];
$map = $plan[ClassPublisher::MAP_KEY] ?? array();
// The centred image's synthetic figure is published as the inline figure
// or the plain synthetic figure, depending on how its paragraph unwraps.
$inline = isset($map['blocks-engine-synthetic-image-figure-inline']) ? 'blocks-engine-synthetic-image-figure-inline' : 'blocks-engine-synthetic-image-figure';
$assert(isset($map[$inline], $map['blocks-engine-role-semantic']), 'The fixture publishes a synthetic image figure and the semantic role class.');

$label = null;
foreach ($plan['menus'] as $menu) {
    if (preg_match('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', (string) $menu['block_markup'], $match)) {
        $label = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['label'] ?? null;
    }
}
$assert(is_string($label) && preg_match('/<span role="img" class="([^"]*)"/', $label, $thumb) === 1, 'The link label keeps the thumbnail element.');
$assert(!in_array($map[$inline], preg_split('/\s+/', $thumb[1]) ?: array(), true), 'The label thumbnail does not inherit the inline figure name: ' . $thumb[1]);
$assert($map[$inline] !== $map['blocks-engine-role-semantic'], 'Hooks carried by different label elements do not fold.');

echo "published-class-fold-attribute-html contract passed\n";
