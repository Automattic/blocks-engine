<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetBinding;

$system = DesignSystem::fromUsage(array('index.html' => array(
    'schema' => DesignSystem::USAGE_SCHEMA,
    'backgrounds' => array(
        array('role' => 'root', 'color' => '#000000', 'count' => 1, 'weight' => 100),
        array('role' => 'section', 'color' => '#000002', 'count' => 1, 'weight' => 1),
    ),
)));
if (null === $system) throw new RuntimeException('Expected a design system for the fixture.');
$source = '.bg-photo{background:#000002 url(a.jpg) no-repeat fixed top center;background-attachment:scroll;background-size:cover}';
$css = (new PresetBinding($system, array()))->bindStylesheet($source);
if (!str_contains($css, 'rgb(from var(--wp--preset--color--base)')) {
    throw new RuntimeException('Expected a near-shade derivation from base: ' . $css);
}

$chrome = HeadlessChrome::find(true);
$page = <<<'HTML'
<div class="bg-photo"></div>
<script>
const style = getComputedStyle(document.querySelector('.bg-photo'));
// Relative colours serialize as color(srgb ...); read their computed RGB channels.
const context = document.createElement('canvas').getContext('2d');
context.fillStyle = style.backgroundColor;
context.fillRect(0, 0, 1, 1);
const [r, g, b, a] = context.getImageData(0, 0, 1, 1).data;
document.body.dataset.background = CSS.supports('color', 'rgb(from red r g b)') && a === 255
    ? `${style.backgroundSize}; ${style.backgroundAttachment}; rgb(${r}, ${g}, ${b})`
    : 'Expected opaque paint with relative colour support';
</script>
HTML;
$html = '<!doctype html><style>:root{--wp--preset--color--base:#000000}' . $css . '</style>' . $page;
$output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('data:text/html,' . rawurlencode($html)) . ' 2>/dev/null');
if (!str_contains($output, 'data-background="cover; scroll; rgb(0, 0, 2)"')) {
    throw new RuntimeException('Unexpected computed background: ' . $output);
}

echo "Near-shade background shorthand contract passed.\n";
