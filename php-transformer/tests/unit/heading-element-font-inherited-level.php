<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// `h1,h2,h3` share a heading face and `h4` inherits the body face. The shared
// face belongs on the `heading` element, where the Global Styles heading font
// control edits it, with `h4` stating its own difference. A level that renders
// more than one face cannot state it, so the shared default stays off.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('heading-element-font-inherited-level: ' . $message);
};
$elements = static function (string $body): array {
    $css = 'body{font:17px Arial,sans-serif}h1,h2,h3{font-family:Georgia,serif}.plain{font-family:inherit}';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>',
    )))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) return json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['styles']['elements'] ?? array();
    }
    return array();
};
$family = static fn(array $elements, string $element): ?string => $elements[$element]['typography']['fontFamily'] ?? null;

$shared = $elements('<h1>One</h1><p>Text</p><h2>Two</h2><h3>Three</h3><h4>Four</h4><p>Text</p>');
$assert('var:preset|font-family|heading' === $family($shared, 'heading'), 'the shared face is the heading element face: ' . json_encode($shared));
foreach (array('h1', 'h2', 'h3') as $level) $assert(null === $family($shared, $level), $level . ' follows the heading element: ' . json_encode($shared));
$assert('var:preset|font-family|body' === $family($shared, 'h4'), 'h4 keeps the inherited body face: ' . json_encode($shared));

$mixed = $elements('<h1>One</h1><p>Text</p><h2>Two</h2><h2>Again</h2><h2 class="plain">Plain</h2><h3>Three</h3><p>Text</p>');
$assert('var:preset|font-family|heading' !== $family($mixed, 'heading'), 'a level that renders two faces has no element style to protect the inherited one: ' . json_encode($mixed));
echo "Heading element font inherited level passed\n";
