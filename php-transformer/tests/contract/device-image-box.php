<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// One image serves a desktop and a phone, each with a box of its own. The
// evidence is the image's: the block's root is the figure, or the host element
// folded into it.
$evidence = htmlspecialchars('{"mobile":"object-fit: cover;width: 240px;height: 238px"}', ENT_QUOTES);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
foreach (array('.host{display:inline-block}', '.host{height:100%;object-fit:cover;display:block}.host img{max-width:100%}') as $css) {
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Bakery</title><link rel="stylesheet" href="site.css"></head><body><main><div class="frame"><photo-host class="host"><img src="cake.png" alt="Cake" style="object-fit: cover;width: 498px;height: 495px" data-blocks-engine-capture-device-inline="' . $evidence . '"></photo-host></div><p>Cake</p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css, 'cake.png' => $png)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
    $assert(1 === preg_match('/<!-- wp:image (\{.*?\}) -->/', $markup, $image), 'One native image: ' . $markup);
    $selection = json_decode($image[1], true, 512, JSON_THROW_ON_ERROR)['metadata']['blocksEngineImageSelection'] ?? array();
    $assert('{"mobile":"object-fit:cover;width:240px;height:238px"}' === ($selection['deviceInline'] ?? null), 'The image keeps the phone box: ' . $image[1]);
    $bootstrap = '';
    foreach ($plan['writes'] as $write) if ('functions.php' === ($write['target_path'] ?? '')) $bootstrap = (string) ($write['payload']['data'] ?? '');
    $assert(str_contains($bootstrap, "\$tag->set_attribute( 'data-blocks-engine-capture-device-inline', \$devices )"), 'The theme restores it on the img.');
}
echo "Device image box: the phone box stays with the shared image.\n";
