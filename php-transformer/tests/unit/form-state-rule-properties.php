<?php
declare(strict_types=1);

/**
 * `unsupported_selector:.action:hover` does not say what the rule sets, so an
 * importer cannot tell a hover that recolours a submit's text from one that
 * only changes its background. `unsupported_rules` states the properties
 * beside the diagnostics, which keep their exact entries.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$graph = static fn (string $css): array => (new HtmlTransformer())->transform(
    '<form action="/send" method="post"><input type="email" name="email"><button class="action" type="submit">Send</button></form>',
    array('static_css' => '.action{background:#742b47;color:#fcf7ef;border:1px solid #742b47}' . $css)
)->toArray()['fallbacks'][0]['presentation_graph'];

$hover = 'unsupported_selector:.action:hover';
$row = static fn (string $selector, string ...$properties): array => array('selector' => $selector, 'properties' => $properties);
$many = implode('', array_map(static fn (int $index): string => "--step-{$index}:0;", range(1, 64)));
// Name => CSS, exact diagnostics, expected rows (null: the field is absent).
$cases = array(
    'hover that leaves the text colour alone' => array('.action:hover{background:#512032;border-color:#512032}', array($hover), array($row('.action:hover', 'background', 'border-color'))),
    'hover that changes the text colour' => array('.action:hover{color:#fff;background:#512032}', array($hover), array($row('.action:hover', 'background', 'color'))),
    'rules and conditions of one selector are merged' => array('.action:hover{background:#512032}@media(min-width:600px){.action:hover{COLOR:#fff!important}}', array($hover), array($row('.action:hover', 'background', 'color'))),
    'properties outside the graph vocabulary are stated' => array('.action:hover{background:#512032;all:unset}.action:hover{--ink:#fff}', array($hover), array($row('.action:hover', '--ink', 'all', 'background'))),
    'each selector has its own row' => array('.action:hover,.action:focus{background:#512032}.action:focus{color:#fff}', array($hover, 'unsupported_selector:.action:focus'), array($row('.action:hover', 'background'), $row('.action:focus', 'background', 'color'))),
    'an over-long property list is not stated in part' => array('.action:hover{color:#fff;' . $many . '}', array($hover), null),
    'no state rule' => array('', array(), null),
    'supported selector' => array('form .action{color:#fff}', array(), null),
    'state rule with no reported property stays unreported' => array('.action:hover{cursor:pointer}', array(), null),
);
$failures = 0;
$styles = static fn (array $graph): array => array_map(static fn (array $row): array => $row['control']['styles'], $graph['controls']);
$resting = $styles($graph(''));
foreach ($cases as $name => [$css, $diagnostics, $rows]) {
    $actual = $graph($css);
    $problems = array();
    if ($diagnostics !== $actual['diagnostics']) $problems['diagnostics'] = $actual['diagnostics'];
    if ($rows !== ($actual['unsupported_rules'] ?? null)) $problems['unsupported_rules'] = $actual['unsupported_rules'] ?? null;
    if (array() !== $diagnostics && $resting !== $styles($actual)) $problems['styles'] = $styles($actual);
    if ('generic/computed-form-presentation/v1' !== $actual['schema']) $problems['schema'] = $actual['schema'];
    if (array() === $problems) continue;
    ++$failures;
    fwrite(STDERR, "FAIL {$name}: " . json_encode($problems) . PHP_EOL);
}

// The validator accepts a graph without the field and rejects a row no diagnostic names.
$valid = $graph('.action:hover{color:#fff}');
$without = $valid;
unset($without['unsupported_rules']);
FormPresentationGraphBuilder::assertValid($without);
$unnamed = $valid;
$unnamed['unsupported_rules'] = array($row('.other:hover', 'color'));
try {
    FormPresentationGraphBuilder::assertValid($unnamed);
    ++$failures;
    fwrite(STDERR, "FAIL a row without its diagnostic is accepted\n");
} catch (InvalidArgumentException) {
}

if ($failures) exit(1);
echo "Unsupported state rules state their properties.\n";
