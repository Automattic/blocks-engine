<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;

// A colour variable in a hero's background hides neither the position nor the
// size that stand beside it.
$blocks = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
    '<!doctype html><html><head><style>:root{--wall:#dde7ec}.hero{min-height:600px;background:var(--wall) url(wall.jpg) center bottom/cover}</style></head><body><main><div class="hero"><h1>Room</h1><p>Join us</p></div></main></body></html>',
)))->toArray()['serialized_blocks'];
if (!str_contains($blocks, '"focalPoint":{"x":0.5,"y":1}')) throw new RuntimeException('The cover must keep its picture at the bottom: ' . $blocks);

// A variable that could be a part of them still does.
foreach (array(
    'url(a.jpg) center/cover no-repeat var(--w)' => array('background-position' => 'center', 'background-size' => 'cover'),
    'var(--w) url(a.jpg) center/cover'           => array('background-position' => 'center', 'background-size' => 'cover'),
    'url(a.jpg) var(--w) center/cover'           => array(),
    'url(a.jpg) center/50px var(--w)'            => array(),
    'url(a.jpg) var(--w)'                        => array(),
    'url(a.jpg) calc(var(--w) * 2) 0'            => array(),
) as $value => $expected) {
    if ($expected !== CssBackgroundShorthand::geometry($value)) throw new RuntimeException($value . ': ' . json_encode(CssBackgroundShorthand::geometry($value)));
}
echo "cover position beside variable: passed\n";
