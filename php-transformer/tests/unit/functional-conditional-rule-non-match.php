<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A media rule with a functional selector for another component's `.label`
// does not apply to this label, so it cannot strip the label's resting colour
// from its RichText mark. Without the colour, the mark would be painted only
// by the class rule, and its paragraph's colour control could not reach it.
$html = '<!doctype html><html><head><style>.cta .label{color:#694f23;display:block}@media(max-width:600px){:where(.menu) .toggle .label{color:red}}</style></head><body><main><a class="cta" href="/about/"><span class="label">Read More</span></a><nav class="menu"><button class="toggle"><span class="label">Menu</span></button></nav></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
if (1 !== preg_match('/<mark\b([^>]*)>Read More<\/mark>/', $markup, $match)) throw new RuntimeException('The label lowers to a RichText mark.');
if (!str_contains($match[1], 'has-inline-color') && 1 !== preg_match('/style="(?:[^"]*;)?\s*color\s*:/', $match[1])) throw new RuntimeException('A non-matching functional media rule must not strip the mark colour: ' . $match[1]);

echo "Functional conditional rule non-match passed.\n";
