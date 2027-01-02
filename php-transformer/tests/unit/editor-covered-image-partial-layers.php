<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

// A photo card fills its box with an image, tints it with a full inset layer,
// and positions a device frame and a corner badge over it. Only the tint is
// marked as a full covering layer; hit testing must not reposition any of them.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
};

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/editor-covered-image-layers/page.html');
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)));
$blocks = $result->toArray()['serialized_blocks'];
$plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];

$classesOf = static function (string $sourceClass) use ($blocks): array {
    preg_match_all('/class="([^"]*)"/', $blocks, $matches);
    foreach ($matches[1] as $value) {
        $classes = preg_split('/\s+/', trim($value)) ?: array();
        if (in_array($sourceClass, $classes, true)) return $classes;
    }
    return array();
};
$assert(in_array('blocks-engine-covered-fill-image', $classesOf('visual-img'), true), 'The fill image under the tint is marked as covered.');
$assert(in_array('blocks-engine-image-covering-layer', $classesOf('visual-tint'), true), 'The full inset tint is marked as the layer covering the image.');
foreach (array('device', 'badge') as $partial) {
    $assert(array() !== $classesOf($partial), "The $partial layer converts to a block.");
    $assert(!in_array('blocks-engine-image-covering-layer', $classesOf($partial), true), "The $partial layer covers only part of the image and is not a covering layer.");
}

$assets = array_column($plan['assets'], null, 'target_path');
$editor = '';
$frontend = '';
foreach (ThemeBootstrap::documentStylesheets($plan, 'index.html') as $row) {
    $content = (string) ($assets[$row['target_path']]['content'] ?? '');
    if ('frontend' !== $row['stylesheet_target']) $editor .= $content;
    if ('editor' !== $row['stylesheet_target']) $frontend .= $content;
}
preg_match_all('/([^{}]*figure\.blocks-engine-covered-fill-image[^{}]*)\{([^}]*)\}/', $editor, $rules, PREG_SET_ORDER);
$assert(array() !== $rules, 'The editor stylesheet handles hit testing for the covering layer.');
foreach ($rules as [, $selectors, $body]) {
    $assert(in_array($body, array('pointer-events:none', 'pointer-events:auto'), true), 'The covering rule does not change layout.');
    $assert(!str_contains($selectors, '~.device') && !str_contains($selectors, '~.badge'), 'Other positioned siblings are not targeted.');
}
$assert(!str_contains($frontend, 'blocks-engine-covered-fill-image'), 'The front end keeps every layer over the image.');
