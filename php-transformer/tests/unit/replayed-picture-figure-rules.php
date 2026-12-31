<?php
declare(strict_types=1);

// `.photo img,img.photo{…}`: core/image's figure takes the photo's class, so the
// first arm then reaches the image in it as well. The image is left out of the
// rule its figure has, also when the theme puts a <picture> back around it.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><title>Bakery</title><style>.box{width:90px;height:90px}.photo{width:100%;height:100%}.photo img,img.photo{mask-image:radial-gradient(#000,transparent)}</style></head><body><main><h1>Bakery</h1><div class="box"><picture style="display:contents" data-blocks-engine-capture-device-sources=""><source media="(max-width:320px)" srcset="cake.png 1x"><img class="photo" src="cake.png" srcset="cake.png 1x" alt="Cake"></picture></div></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'cake.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))))->toWordPressSitePlanView()['wordpress_site_plan'];
$css = implode("\n", array_map(static fn (array $write): string => (string) ($write['payload']['data'] ?? ''), $plan['writes']));
$rules = implode("\n", preg_grep('~mask-image~', preg_split('~(?<=\})~', $css)));
if (1 !== preg_match('~\.photo img[^{]*:not\(:where\([^{]*\.photo\.wp-block-image > :where\(picture\) > img~', $rules)) throw new RuntimeException("The image in the picture is masked twice.\n" . $rules);
echo "Replayed picture: its image is left out of the rules its figure has.\n";
