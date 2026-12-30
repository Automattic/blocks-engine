<?php
declare(strict_types=1);

/**
 * Sheets restate the same selector for other declarations and conditions. The
 * surface of each control it names is derived once, not once per rule. The
 * selector scans are counted by standing in for the function that does them.
 */

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class ScanCount
{
    public static int $scans = 0;
}

function strcspn(string $string, string $characters, int $offset = 0): int
{
    ++ScanCount::$scans;
    return \strcspn($string, $characters, $offset);
}

$markers = array();
for ( $index = 0; $index < 12; ++$index ) {
    $markers[] = 'blocks-engine-control-' . substr(hash('sha256', (string) $index), 0, 12) . '-' . $index;
}
// Alternatives of different weight stay in one arm that names every control.
$selector = '.row>:is(.' . implode(',.card .', $markers) . ')';
$run = static function (int $rules) use ($selector): array {
    $css = '';
    for ( $rule = 0; $rule < $rules; ++$rule ) {
        $css .= '@media(min-width:' . (400 + $rule) . 'px){' . $selector . '{order:' . $rule . '}}';
    }
    $before = ScanCount::$scans;
    $replacements = (new DeclarationAddressedClasses())->replacements(array(array('content' => $css)));
    return array(ScanCount::$scans - $before, $replacements);
};
list($once, $first) = $run(1);
list($restated, $all) = $run(20);
if ( 0 === $once || $once !== $restated ) {
    throw new \RuntimeException('A restated selector is scanned again (1 rule: ' . $once . ' scans, 20 rules: ' . $restated . ').');
}
if ( $markers !== array_keys($first) || $markers !== array_keys($all) || array() !== array_intersect($first, $all) ) {
    throw new \RuntimeException('Every rule still enters the address of every control.');
}
echo "declaration-addressed-classes-work unit passed\n";
