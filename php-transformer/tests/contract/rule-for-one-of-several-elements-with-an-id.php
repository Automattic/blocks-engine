<?php
declare(strict_types=1);

/**
 * Two lists on a page can give their cards the same ids. A captured width rule
 * for a card of one list must not reach its namesake in the other.
 */
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$rule = static fn (string $segment, string $width): string => ':where([data-blocks-engine-capture-device-document="desktop"]) :is(#data-blocks-engine-capture-fluid-specificity, [data-blocks-engine-capture-fluid-segment="' . $segment . '"]){width:' . $width . ' !important}';
$html = '<html><head><style>.card{height:40px}</style><style>@media (min-width:900px){' . $rule('desktop-1', 'calc(30vw - 10px)') . $rule('desktop-2', 'calc(20vw - 5px)') . '}</style></head>'
    . '<body><div data-blocks-engine-capture-device-document="desktop"><main><h1>Notes</h1>'
    . '<section><div class="card" id="card-1"><p>Featured</p></div></section>'
    . '<section><div class="card" id="card-1" data-blocks-engine-capture-fluid-segment="desktop-1"><p>In the grid</p></div>'
    . '<div class="card" id="card-2" data-blocks-engine-capture-fluid-segment="desktop-2"><p>Beside it</p></div></section>'
    . '</main></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
$css = implode("\n", array_filter(array_column($plan['assets'], 'content'), 'is_string'));
$subject = static fn (string $width): string => preg_match('/:where\(([.#][\w-]+)\)(?::not\([^)]*\))*\{width:' . preg_quote($width, '/') . '/', $css, $match) ? $match[1] : '';

$grid = $subject('calc(30vw - 10px)');
$markup = $plan['pages'][0]['canonical_block_markup'];
$document = new DOMDocument();
@$document->loadHTML($markup);
$carriers = array();
foreach ((new DOMXPath($document))->query('//*[contains(concat(" ",@class," ")," ' . substr($grid, 1) . ' ")]') as $element) $carriers[] = trim($element->textContent);
if (!str_starts_with($grid, '.') || array('In the grid') !== $carriers) throw new RuntimeException('The rule must reach only the card it matched, by a class: ' . $grid . ' ' . json_encode($carriers) . "\n" . $markup);
if ('#card-2' !== $subject('calc(20vw - 5px)')) throw new RuntimeException('An id no other element repeats stays the subject of its rule.');

echo "rule-for-one-of-several-elements-with-an-id: passed\n";
