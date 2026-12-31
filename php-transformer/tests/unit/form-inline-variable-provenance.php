<?php
declare(strict_types=1);

/**
 * A class rule can read a custom property that only the control's own `style`
 * attribute sets. The provenance then names the attribute beside the rule, so
 * a consumer does not take the class alone to carry the value.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$submit = static function (string $style): array {
    $document = new DOMDocument();
    $document->loadHTML('<form method="post"><button type="submit" class="send" style="' . $style . '">Send</button></form>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $graph = (new FormPresentationGraphBuilder())->build(
        $document->getElementsByTagName('form')->item(0),
        array(),
        ':root { --shape: 24px; --fill: #000000; } .send { background-color: var(--fill); border-radius: var(--shape); }'
    );
    FormPresentationGraphBuilder::assertValid($graph);
    return $graph['controls'][0]['control'];
};
$owners = static fn (array $role, string $property): array => array_column(
    array_filter($role['provenance'], static fn (array $fact): bool => in_array($property, $fact['properties'], true)),
    'selector'
);
$inline = $submit('--fill: #ad6127');
$plain = $submit('padding: 4px');

$checks = array(
    'the fill takes the value the attribute sets' => '#ad6127' === $inline['styles']['background_color'],
    'the attribute is named beside the rule that reads it' => array( '.send', '[style]' ) === $owners($inline, 'background-color'),
    'a variable the stylesheet sets stays with the rule' => array( '.send' ) === $owners($inline, 'border-radius'),
    'a style attribute without the variable owns nothing more' => array( '.send' ) === $owners($plain, 'background-color'),
);
$failures = array_keys(array_filter($checks, static fn (bool $ok): bool => ! $ok));
foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
echo count($checks) . ' checks, ' . count($failures) . " failures\n";
exit(array() === $failures ? 0 : 1);
